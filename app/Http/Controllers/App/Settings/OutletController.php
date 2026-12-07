<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Settings;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Outlet\ConfirmOutletCheckoutRequest;
use App\Http\Requests\App\Outlet\CreateOutletRequest;
use App\Http\Requests\App\Outlet\GetOutletRequest;
use App\Http\Requests\App\Outlet\UpdateOutletRequest;
use App\Models\Master\SubscriptionManualPaymentMethod;
use App\Models\Outlet;
use App\Models\SystemSetting;
use App\Services\App\Outlet\CreateOutletService;
use App\Services\App\Outlet\ManageOutletStatusService;
use App\Services\App\Outlet\OutletAdditionEligibilityService;
use App\Services\App\Outlet\UpdateOutletService;
use App\Services\App\Subscription\BillingEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ResponseFactory;

class OutletController extends Controller
{
    public const CHECKOUT_SESSION_KEY = 'outlet_addition_checkout';

    public function __construct(
        protected CreateOutletService $createOutletService,
        protected UpdateOutletService $updateOutletService,
        protected ManageOutletStatusService $manageStatusService,
        protected BillingEngine $billingEngine,
        protected OutletAdditionEligibilityService $eligibilityService
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(GetOutletRequest $req, ?Outlet $outlet = null): Response|ResponseFactory
    {
        $sort = $req->filled('sort') ? $req->get('sort') : 'created_at';
        $direction = $req->filled('direction') ? $req->get('direction') : 'asc';

        $outlets = fn () => Outlet::currentBusiness()
            ->when($req->get('search'), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->whereLike('name', "%{$search}%")
                        ->orWhereLike('address', "%{$search}%")
                        ->orWhereLike('phone', "%{$search}%");
                });
            })
            ->when($req->filled('is_active'), function ($q) use ($req) {
                $isActive = filter_var($req->get('is_active'), FILTER_VALIDATE_BOOLEAN);
                $q->where('is_active', $isActive);
            })
            ->sortable($sort, $direction)
            ->paginate($req->get('perpage', 20))
            ->appends($req->query());

        $business = $req->user()->business;
        $eligibility = $this->eligibilityService->evaluate($business);
        $subscription = $eligibility['subscription'];
        $proratedAmount = ($subscription && $eligibility['can_add'])
            ? $this->billingEngine->calculateProratedCost($subscription)
            : 0;

        $draftOutlet = $req->session()->get(self::CHECKOUT_SESSION_KEY);
        if (! is_array($draftOutlet) || ($draftOutlet['business_id'] ?? null) !== $business->id) {
            $draftOutlet = null;
        }

        return inertia('Settings/Outlet/Index', [
            'outlets' => $outlets,
            'params' => array_merge(['sort' => $sort, 'direction' => $direction], $req->all()),
            'outlet' => fn () => $outlet,
            'subscription' => $subscription,
            'proratedAmount' => $proratedAmount,
            'draftOutlet' => $draftOutlet,
            'outletAdditionEligibility' => [
                'can_add' => $eligibility['can_add'],
                'reason' => $eligibility['reason'],
                'message' => $eligibility['message'],
                'cta_url' => $eligibility['cta_url'],
                'cta_label' => $eligibility['cta_label'],
                'plan_code' => $eligibility['plan_code'],
                'plan_name' => $eligibility['plan_name'],
                'max_outlets' => $eligibility['max_outlets'],
                'active_outlets_count' => $eligibility['active_outlets_count'],
                'pending_outlets_count' => $eligibility['pending_outlets_count'],
                'pending_invoice' => $eligibility['pending_invoice'],
            ],
        ]);
    }

    /**
     * Step 1 -> Step 2: Validate new outlet form, store draft in session (without inserting into outlets), and redirect to checkout.
     */
    public function prepareCheckout(CreateOutletRequest $request): RedirectResponse
    {
        $business = $request->user()->business;
        $validated = $request->validated();

        $this->eligibilityService->assertEligible($business, (string) $validated['name']);

        $request->session()->put(self::CHECKOUT_SESSION_KEY, [
            'business_id' => $business->id,
            'name' => $validated['name'],
            'address' => $validated['address'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'timezone' => $validated['timezone'] ?? 'Asia/Jakarta',
            'currency_code' => $validated['currency_code'] ?? 'IDR',
        ]);

        return redirect()->route('settings.outlets.checkout');
    }

    /**
     * Step 2 & 3: Display dedicated checkout page with proration breakdown & payment options.
     * Outlet is NOT created yet at this stage.
     */
    public function checkout(Request $request): Response|RedirectResponse
    {
        $this->authorize(PermissionEnum::OUTLET_CREATE->value);

        $business = $request->user()->business;
        $draft = $request->session()->get(self::CHECKOUT_SESSION_KEY);

        if (! is_array($draft) || ($draft['business_id'] ?? null) !== $business->id || empty($draft['name'])) {
            return redirect()->route('settings.outlets.index')
                ->with(FlashDataVariable::WARNING->value, 'Silakan isi formulir penambahan outlet baru terlebih dahulu.');
        }

        $eligibility = $this->eligibilityService->evaluate($business);
        if (! $eligibility['can_add'] || ! $eligibility['subscription']) {
            $request->session()->forget(self::CHECKOUT_SESSION_KEY);

            return redirect()
                ->to($eligibility['cta_url'] ?? route('settings.outlets.index'))
                ->with(FlashDataVariable::WARNING->value, $eligibility['message'] ?? 'Tidak dapat melanjutkan checkout outlet.');
        }

        try {
            $this->eligibilityService->assertNameAvailable($business, (string) $draft['name']);
        } catch (ValidationException $e) {
            return redirect()->route('settings.outlets.index')
                ->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }

        $subscription = $eligibility['subscription'];
        $proration = $this->billingEngine->calculateOutletProrationDetails($subscription);

        $manualPaymentMethods = SubscriptionManualPaymentMethod::query()
            ->where('is_active', true)
            ->orderBy('bank_name')
            ->get(['id', 'bank_name', 'account_number', 'account_name']);

        return Inertia::render('Settings/Outlet/Checkout', [
            'draftOutlet' => [
                'name' => $draft['name'],
                'address' => $draft['address'] ?? null,
                'phone' => $draft['phone'] ?? null,
                'email' => $draft['email'] ?? null,
                'timezone' => $draft['timezone'] ?? 'Asia/Jakarta',
                'currency_code' => $draft['currency_code'] ?? 'IDR',
            ],
            'subscription' => $subscription,
            'plan' => $subscription->plan,
            'proration' => $proration,
            'manualPaymentMethods' => $manualPaymentMethods,
            'isMidtransEnabled' => SystemSetting::isMidtransEnabled(),
            'activeOutletsCount' => $eligibility['active_outlets_count'],
        ]);
    }

    /**
     * Step 4: Confirm checkout and generate prorated invoice (outlet still NOT created until paid).
     */
    public function store(ConfirmOutletCheckoutRequest $req): RedirectResponse
    {
        $paymentMethod = (string) $req->validated('payment_method');

        if ($paymentMethod === 'midtrans' && ! SystemSetting::isMidtransEnabled()) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Metode pembayaran otomatis (Midtrans) saat ini sedang dinonaktifkan.'
            );
        }

        $business = $req->user()->business;
        $draft = $req->session()->get(self::CHECKOUT_SESSION_KEY);

        if (! is_array($draft) || ($draft['business_id'] ?? null) !== $business->id || empty($draft['name'])) {
            return redirect()->route('settings.outlets.index')
                ->with(FlashDataVariable::WARNING->value, 'Sesi formulir outlet telah berakhir. Silakan isi kembali formulir penambahan outlet.');
        }

        $result = $this->createOutletService->createPendingCheckoutInvoice(
            $draft,
            $req->user(),
            $paymentMethod
        );

        $req->session()->forget(self::CHECKOUT_SESSION_KEY);

        if ($result['auto_completed']) {
            return redirect()
                ->route('settings.outlets.index')
                ->with(FlashDataVariable::SUCCESS->value, 'Outlet baru berhasil dibuat dan langsung aktif.');
        }

        return redirect()
            ->route('settings.billing.index', ['open_invoice' => $result['invoice']->invoice_number])
            ->with(FlashDataVariable::SUCCESS->value, 'Tagihan prorate penambahan outlet berhasil dibuat. Silakan selesaikan pembayaran untuk mengaktifkan outlet.');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateOutletRequest $request, Outlet $outlet): RedirectResponse
    {
        abort_if($outlet->business_id !== $request->user()->business_id, 403);

        $data = $request->safe()->except(['logo', 'remove_logo']);

        $this->updateOutletService->execute(
            $outlet,
            $data,
            $request->user(),
            $request->file('logo'),
            $request->boolean('remove_logo'),
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function disabled(Request $request, Outlet $outlet): RedirectResponse
    {
        $this->manageStatusService->toggleStatus($outlet, false, $request->user());

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function enabled(Request $request, Outlet $outlet): RedirectResponse
    {
        $this->manageStatusService->toggleStatus($outlet, true, $request->user());

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function destroy(Request $request, Outlet $outlet): RedirectResponse
    {
        $this->manageStatusService->delete($outlet, $request->user());

        return redirect()->route('settings.outlets.index')->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::DELETE_SUCCESS
        );
    }

    public function restore(Request $request, string $id): RedirectResponse
    {
        $this->manageStatusService->restore($id, $request->user());

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function setMain(Request $request, Outlet $outlet): RedirectResponse
    {
        $business = $request->user()->business;
        if ($outlet->business_id !== $business?->id) {
            abort(403);
        }

        $this->manageStatusService->setMainOutlet($outlet, $request->user());

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Outlet utama berhasil diubah.'
        );
    }
}
