<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Settings;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Settings\Subscription\SubscribePlanRequest;
use App\Models\Business;
use App\Models\SubscriptionPlan;
use App\Models\SystemSetting;
use App\Notifications\SubscriptionActivatedNotification;
use App\Services\App\Invoice\CompleteInvoiceService;
use App\Services\App\Notification\NotificationDispatcherService;
use App\Services\App\Subscription\BillingEngine;
use App\Services\App\Subscription\GenerateRenewalInvoiceService;
use App\Services\App\Subscription\SubscriptionService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

class SubscriptionController extends Controller
{
    public function __construct(
        protected SubscriptionService $subscriptionService,
        protected BillingEngine $billingEngine
    ) {}

    public function subscribe(SubscribePlanRequest $request): RedirectResponse
    {
        $useTrial = $request->boolean('use_trial');
        $paymentMethod = $request->validated('payment_method');

        if (! $useTrial && $paymentMethod === 'midtrans' && ! SystemSetting::isMidtransEnabled()) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Metode pembayaran otomatis (Midtrans) saat ini sedang dinonaktifkan.'
            );
        }

        /** @var Business $business */
        $business = $request->user()->business;
        $plan = SubscriptionPlan::findOrFail($request->validated('plan_id'));

        if ($error = $this->validatePlanAccess($business, $plan)) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $error);
        }

        $selectedOutletIds = $request->input('selected_outlet_ids');
        if ($outletError = $this->validateOutletQuota($business, $plan, $selectedOutletIds)) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $outletError);
        }

        if ($useTrial) {
            if (! $plan->has_trial) {
                return redirect()->back(fallback: route('settings.billing.plans'))->with(
                    FlashDataVariable::FAILED->value,
                    'Paket langganan ini tidak menyediakan masa uji coba gratis.'
                );
            }

            if ($business->has_used_trial) {
                return redirect()->back(fallback: route('settings.billing.plans'))->with(
                    FlashDataVariable::FAILED->value,
                    'Bisnis Anda sudah tidak dapat menggunakan masa uji coba gratis.'
                );
            }

            $subscription = $this->subscriptionService->activateTrial($business, $plan, $selectedOutletIds);

            try {
                $expiredAt = $subscription->expired_at
                    ? $subscription->expired_at->translatedFormat('d F Y')
                    : '-';

                app(NotificationDispatcherService::class)->sendToRootUser(
                    $business,
                    new SubscriptionActivatedNotification($business, $plan, $expiredAt)
                );
            } catch (Throwable $e) {
                Log::warning('Gagal mengirim notifikasi aktivasi uji coba: '.$e->getMessage());
            }

            return redirect()->route('overview')->with(
                FlashDataVariable::SUCCESS->value,
                ResourceMessage::TRIAL_ACTIVATED_SUCCESS
            );
        }

        $billingCycle = (string) ($request->validated('billing_cycle') ?? 'monthly');
        $subscription = $this->subscriptionService->subscribe($business, $plan, $billingCycle, $selectedOutletIds);

        // Generate the initial invoice for active outlets
        if ($business->outlets()->where('is_active', true)->exists()) {
            $invoice = $this->billingEngine->generateRecurringInvoice($business, $subscription);

            if ((float) $invoice->total_amount === 0.0) {
                app(CompleteInvoiceService::class)->execute($invoice);

                return redirect()->route('settings.billing.index')->with(
                    FlashDataVariable::SUCCESS->value,
                    ResourceMessage::SUBSCRIPTION_ACTIVATED_SUCCESS
                );
            }

            if ($paymentMethod === 'manual') {
                $invoice->payments()->create([
                    'amount' => $invoice->total_amount,
                    'payment_method' => 'manual',
                    'status' => 'pending',
                    'payment_reference' => "{$invoice->invoice_number}-MANUAL-".Str::upper(Str::random(4)),
                ]);
            }

            return redirect()->route('settings.billing.index', ['open_invoice' => $invoice->invoice_number])
                ->with(
                    FlashDataVariable::SUCCESS->value,
                    ResourceMessage::SUBSCRIPTION_PENDING_PAYMENT
                );
        }

        // Auto-activate since there are no active outlets
        $business->subscriptions()
            ->where('id', '!=', $subscription->id)
            ->where('status', 'active')
            ->update([
                'status' => 'canceled',
                'canceled_at' => Carbon::now(),
            ]);

        if (! $business->has_used_trial) {
            $business->update(['has_used_trial' => true]);
        }

        $subscription->update([
            'status' => 'active',
        ]);

        return redirect()->route('settings.billing.index')->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::SUBSCRIPTION_ACTIVATED_SUCCESS
        );
    }

    public function changePlan(Request $request): RedirectResponse
    {
        $request->validate([
            'plan_id' => 'required|exists:subscription_plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
            'payment_method' => 'required|in:midtrans,manual',
            'selected_outlet_ids' => 'nullable|array',
            'selected_outlet_ids.*' => 'exists:outlets,id',
        ]);

        if ($request->payment_method === 'midtrans' && ! SystemSetting::isMidtransEnabled()) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Metode pembayaran otomatis (Midtrans) saat ini sedang dinonaktifkan.'
            );
        }

        /** @var Business $business */
        $business = $request->user()->business;
        $plan = SubscriptionPlan::findOrFail($request->plan_id);

        if ($error = $this->validatePlanAccess($business, $plan)) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $error);
        }

        $selectedOutletIds = $request->input('selected_outlet_ids');
        if ($outletError = $this->validateOutletQuota($business, $plan, $selectedOutletIds)) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $outletError);
        }

        $subscription = $this->subscriptionService->subscribe($business, $plan, $request->billing_cycle, $selectedOutletIds);

        $invoice = $this->billingEngine->generateRecurringInvoice($business, $subscription);

        if ((float) $invoice->total_amount === 0.0) {
            app(CompleteInvoiceService::class)->execute($invoice);

            return redirect()->route('settings.billing.index')->with(
                FlashDataVariable::SUCCESS->value,
                'Paket berhasil diubah.'
            );
        }

        if ($request->payment_method === 'manual') {
            $invoice->payments()->create([
                'amount' => $invoice->total_amount,
                'payment_method' => 'manual',
                'status' => 'pending',
                'payment_reference' => "{$invoice->invoice_number}-MANUAL-".Str::upper(Str::random(4)),
            ]);
        }

        return redirect()->route('settings.billing.index', ['open_invoice' => $invoice->invoice_number])
            ->with(
                FlashDataVariable::SUCCESS->value,
                'Paket berhasil diubah. Silakan selesaikan pembayaran.'
            );
    }

    public function cancel(Request $request): RedirectResponse
    {
        $business = $request->user()->business;
        $subscription = $business->subscriptions()->where('status', 'active')->first();

        if ($subscription) {
            $this->subscriptionService->cancel($subscription);
        }

        return redirect()->route('settings.billing.index')->with(
            FlashDataVariable::SUCCESS->value,
            'Berlangganan berhasil dibatalkan.'
        );
    }

    public function renew(Request $request, GenerateRenewalInvoiceService $renewService): RedirectResponse
    {
        $request->validate([
            'plan_id' => 'required|exists:subscription_plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
            'payment_method' => 'required|in:midtrans,manual',
        ]);

        if ($request->payment_method === 'midtrans' && ! SystemSetting::isMidtransEnabled()) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Metode pembayaran otomatis (Midtrans) saat ini sedang dinonaktifkan.'
            );
        }

        /** @var Business $business */
        $business = $request->user()->business;
        $plan = SubscriptionPlan::findOrFail($request->plan_id);

        if ($error = $this->validatePlanAccess($business, $plan)) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $error);
        }

        try {
            $invoice = $renewService->execute($business, $plan, $request->billing_cycle);
        } catch (BadRequestHttpException $e) {
            return redirect()->route('settings.billing.index')->with(
                FlashDataVariable::FAILED->value,
                $e->getMessage()
            );
        }

        if ((float) $invoice->total_amount === 0.0) {
            app(CompleteInvoiceService::class)->execute($invoice);

            return redirect()->route('settings.billing.index')->with(
                FlashDataVariable::SUCCESS->value,
                'Perpanjangan paket berhasil.'
            );
        }

        if ($request->payment_method === 'manual') {
            $invoice->payments()->create([
                'amount' => $invoice->total_amount,
                'payment_method' => 'manual',
                'status' => 'pending',
                'payment_reference' => "{$invoice->invoice_number}-MANUAL-".Str::upper(Str::random(4)),
            ]);
        }

        return redirect()->route('settings.billing.index', ['open_invoice' => $invoice->invoice_number])
            ->with(
                FlashDataVariable::SUCCESS->value,
                'Invoice perpanjangan terbuat. Silakan selesaikan pembayaran.'
            );
    }

    protected function validatePlanAccess(Business $business, SubscriptionPlan $plan): ?string
    {
        if (! $plan->is_active) {
            return 'Paket langganan ini sudah tidak aktif.';
        }

        if ($plan->business_id !== null && $plan->business_id !== $business->id) {
            return 'Anda tidak memiliki akses ke paket langganan ini.';
        }

        $assignedCustomPlansCount = SubscriptionPlan::getAllCached()
            ->filter(fn ($p) => $p->is_active && $p->business_id === $business->id)
            ->count();

        $activePlanId = $business->getActiveSubscriptionWithPlan()?->plan_id;

        if ($assignedCustomPlansCount > 0 && $plan->business_id !== $business->id && $activePlanId !== $plan->id) {
            return 'Bisnis Anda terikat pada paket kustom khusus. Silakan pilih paket yang tersedia untuk akun Anda.';
        }

        return null;
    }

    protected function validateOutletQuota(Business $business, SubscriptionPlan $plan, mixed $selectedOutletIds): ?string
    {
        $activeCount = $business->outlets()->where('is_active', true)->count();

        if ($plan->max_outlets !== null && $activeCount > $plan->max_outlets) {
            if (empty($selectedOutletIds) || ! is_array($selectedOutletIds)) {
                return "Paket {$plan->name} dibatasi maksimal {$plan->max_outlets} cabang outlet. Silakan pilih {$plan->max_outlets} cabang yang ingin tetap aktif.";
            }

            if (count($selectedOutletIds) > $plan->max_outlets) {
                return "Jumlah cabang yang dipilih melebihi kuota paket {$plan->name} (Maksimal {$plan->max_outlets} cabang).";
            }

            $validCount = $business->outlets()->whereIn('id', $selectedOutletIds)->count();
            if ($validCount !== count($selectedOutletIds)) {
                return 'Terdapat cabang yang tidak valid atau bukan milik bisnis Anda.';
            }
        }

        return null;
    }
}
