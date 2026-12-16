<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Transactions;

use App\Constants\FlashDataVariable;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesReturnStatus;
use App\Enums\TransactionStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Transactions\SalesReturn\RejectSalesReturnRequest;
use App\Http\Requests\App\Transactions\SalesReturn\StoreSalesReturnRequest;
use App\Http\Requests\App\Transactions\SalesReturn\UpdateSalesReturnRequest;
use App\Http\Requests\App\Transactions\SalesReturn\VoidSalesReturnRequest;
use App\Models\Business;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Sales\SalesReturnService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class SalesReturnController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        protected SalesReturnService $service,
        protected InventorySodService $sodService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize(PermissionEnum::SALES_RETURN_VIEW->value);

        $user = Auth::user();
        $businessId = (string) $user->business_id;
        $business = Business::findCached($businessId);

        $sort = (string) $request->input('sort', 'created_at');
        $direction = (string) $request->input('direction', 'desc');

        $filterData = $request->only(['search', 'status', 'channel', 'refund_method', 'outlet_id', 'date_from', 'date_to']);
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filterData['outlet_id'] ?? null);

        $outletsQuery = $user->is_root_user
            ? Outlet::query()->where('business_id', $businessId)->active()
            : $user->outlets()->where('outlets.business_id', $businessId)->where('outlets.is_active', true);

        $outlets = $outletsQuery
            ->orderBy('outlets.name')
            ->get(['outlets.id', 'outlets.name', 'outlets.is_stock_frozen']);

        $accessibleOutletIds = $outlets->pluck('id')->all();

        $returns = SalesReturn::query()
            ->where('business_id', $businessId)
            ->where('status', '!=', SalesReturnStatus::Draft->value)
            ->when(! $user->is_root_user && empty($filterData['outlet_id']), fn ($q) => $q->whereIn('outlet_id', $accessibleOutletIds))
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'transaction_id',
                'customer_id',
                'return_number',
                'return_date',
                'channel',
                'status',
                'requires_approval',
                'refund_method',
                'post_to_cash_flow',
                'total_refund_amount',
                'ar_credit_applied',
                'cash_refund_amount',
                'total_scrap_loss',
                'reason',
                'created_by',
                'approved_by',
                'approved_at',
                'voided_at',
                'created_at',
            ])
            ->with([
                'outlet:id,name',
                'transaction:id,transaction_number,channel',
                'customer:id,name',
                'creator:id,name',
                'approver:id,name',
            ])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate(max(1, min(100, (int) $request->input('per_page', 20))))
            ->withQueryString();

        $paymentMethods = PaymentMethod::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'type']);

        $requiresSupervision = $business !== null
            && ! $this->sodService->canBypass($business, $user)
            && $this->sodService->isSupervisionEnabledFor($business, 'sales_return');

        return Inertia::render('Transactions/SalesReturns/Index', [
            'returns' => $returns,
            'outlets' => $outlets,
            'paymentMethods' => $paymentMethods,
            'filters' => [
                ...$filterData,
                'preset' => (string) $request->input('preset', 'this_month'),
                'sort' => $sort,
                'direction' => $direction,
            ],
            'requiresSupervision' => $requiresSupervision,
            'hasCashFlowFeature' => $business?->hasFeature(FeatureEnum::CASH_FLOW) ?? false,
            'preselectedTransactionId' => $request->input('transaction_id'),
        ]);
    }

    public function searchTransactions(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::SALES_RETURN_CREATE->value);

        $user = Auth::user();
        $search = trim((string) ($request->input('q') ?: $request->input('query') ?: $request->input('search', '')));
        $limit = max(1, min(50, (int) $request->input('limit', 20)));
        $requestedOutletId = $request->input('outlet_id');

        if (! empty($requestedOutletId) && ! $user->is_root_user && ! SelectedOutlet::make($user)->findAccessibleOutlet((string) $requestedOutletId)) {
            abort(403, 'Kamu tidak memiliki akses ke outlet ini.');
        }

        $outletId = SelectedOutlet::resolveEffectiveOutletId($user, $requestedOutletId ? (string) $requestedOutletId : null);
        $accessibleOutletIds = (! $user->is_root_user && ! $outletId)
            ? collect(SelectedOutlet::make($user)->getAccessibleOutletsList())->map(fn ($o) => is_array($o) ? (string) ($o['id'] ?? '') : (string) $o->id)->filter()->all()
            : null;

        $transactions = Transaction::query()
            ->where('business_id', $user->business_id)
            ->where('status', TransactionStatus::Completed->value)
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->when(is_array($accessibleOutletIds), fn ($q) => $q->whereIn('outlet_id', $accessibleOutletIds))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->whereLike('transaction_number', "%{$search}%")
                        ->orWhereHas('invoice', fn ($inv) => $inv->whereLike('invoice_number', "%{$search}%"))
                        ->orWhereHas('customer', fn ($cust) => $cust->whereLike('name', "%{$search}%"));
                });
            })
            ->with(['outlet:id,name', 'customer:id,name', 'invoice:id,transaction_id,invoice_number'])
            ->orderByDesc('transaction_date')
            ->limit($limit)
            ->get([
                'id',
                'outlet_id',
                'customer_id',
                'transaction_number',
                'transaction_date',
                'channel',
                'total',
                'balance_due',
                'payment_status',
            ])
            ->map(function (Transaction $tx): array {
                $docNumber = $tx->invoice?->invoice_number
                    ? "{$tx->invoice->invoice_number} ({$tx->transaction_number})"
                    : $tx->transaction_number;
                $customerName = $tx->customer?->name ?? 'Pelanggan Umum';

                return [
                    'id' => $tx->id,
                    'label' => $docNumber,
                    'description' => trim("{$customerName} • ".($tx->outlet?->name ?? '-')),
                    'transaction_number' => $tx->transaction_number,
                    'invoice_number' => $tx->invoice?->invoice_number,
                    'transaction_date' => $tx->transaction_date?->toDateTimeString(),
                    'channel' => $tx->channel?->value ?? (string) $tx->channel,
                    'outlet_id' => $tx->outlet_id,
                    'outlet_name' => $tx->outlet?->name,
                    'customer_name' => $customerName,
                    'total' => (float) $tx->total,
                    'balance_due' => (float) $tx->balance_due,
                    'payment_status' => $tx->payment_status?->value ?? (string) $tx->payment_status,
                ];
            });

        return response()->json(['data' => $transactions]);
    }

    public function transactionDetail(Request $request, string $transaction): JsonResponse
    {
        Gate::authorize(PermissionEnum::SALES_RETURN_CREATE->value);

        $user = Auth::user();
        $model = Transaction::query()
            ->where('business_id', $user->business_id)
            ->findOrFail($transaction);

        $this->assertOutletAccess($user, (string) $model->outlet_id);

        $preview = $this->service->getTransactionReturnPreview(
            transaction: $model,
            businessId: (string) $user->business_id,
            excludeReturnId: $request->input('exclude_return_id'),
        );

        return response()->json(['data' => $preview]);
    }

    public function store(StoreSalesReturnRequest $request): RedirectResponse
    {
        $fallback = route('transactions.sales-returns.index');

        try {
            $data = array_merge($request->validated(), ['is_draft' => false]);
            $salesReturn = $this->service->create($data, Auth::user());
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::SalesReturn);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Retur penjualan {$salesReturn->return_number} berhasil disimpan."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menyimpan retur penjualan. Silakan coba lagi.'
            );
        }
    }

    public function show(string $salesReturn): JsonResponse
    {
        Gate::authorize(PermissionEnum::SALES_RETURN_VIEW->value);

        $user = Auth::user();
        $model = SalesReturn::query()
            ->where('business_id', $user->business_id)
            ->with([
                'outlet:id,name',
                'transaction:id,transaction_number,transaction_date,channel,total,balance_due,payment_status',
                'transaction.invoice:id,transaction_id,invoice_number',
                'customer:id,name',
                'paymentMethod:id,name,type',
                'cashTransaction:id,reference_number,status,amount',
                'creator:id,name',
                'approver:id,name',
                'rejector:id,name',
                'voider:id,name',
                'items',
            ])
            ->findOrFail($salesReturn);

        $this->assertOutletAccess($user, (string) $model->outlet_id);

        return response()->json(['data' => $model]);
    }

    public function update(UpdateSalesReturnRequest $request, string $salesReturn): RedirectResponse
    {
        $fallback = route('transactions.sales-returns.index');

        try {
            $model = SalesReturn::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($salesReturn);

            $updated = $this->service->update($model, $request->validated(), Auth::user());

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Retur penjualan {$updated->return_number} berhasil diperbarui."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat memperbarui retur penjualan. Silakan coba lagi.'
            );
        }
    }

    public function destroy(string $salesReturn): RedirectResponse
    {
        Gate::authorize(PermissionEnum::SALES_RETURN_DELETE->value);
        $fallback = route('transactions.sales-returns.index');

        try {
            $model = SalesReturn::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($salesReturn);

            $this->service->delete($model, Auth::user());

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                'Draf retur penjualan berhasil dihapus.'
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menghapus retur penjualan. Silakan coba lagi.'
            );
        }
    }

    public function approve(string $salesReturn): RedirectResponse
    {
        Gate::authorize(PermissionEnum::SALES_RETURN_VALIDATE->value);
        $fallback = route('transactions.sales-returns.index');

        try {
            $model = SalesReturn::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($salesReturn);

            $approved = $this->service->approve($model, Auth::user());

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Retur penjualan {$approved->return_number} berhasil disetujui."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menyetujui retur penjualan. Silakan coba lagi.'
            );
        }
    }

    public function reject(RejectSalesReturnRequest $request, string $salesReturn): RedirectResponse
    {
        $fallback = route('transactions.sales-returns.index');

        try {
            $model = SalesReturn::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($salesReturn);

            $rejected = $this->service->reject($model, Auth::user(), (string) $request->validated('reason'));

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Retur penjualan {$rejected->return_number} telah ditolak."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menolak retur penjualan. Silakan coba lagi.'
            );
        }
    }

    public function void(VoidSalesReturnRequest $request, string $salesReturn): RedirectResponse
    {
        $fallback = route('transactions.sales-returns.index');

        try {
            $model = SalesReturn::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($salesReturn);

            $voided = $this->service->void($model, Auth::user(), (string) $request->validated('reason'));

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Retur penjualan {$voided->return_number} berhasil dibatalkan (Void)."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat membatalkan retur penjualan. Silakan coba lagi.'
            );
        }
    }

    public function exportPdf(string $salesReturn)
    {
        Gate::authorize(PermissionEnum::SALES_RETURN_VIEW->value);

        $user = Auth::user();
        $model = SalesReturn::query()
            ->where('business_id', $user->business_id)
            ->with([
                'business:id,name,address,phone',
                'outlet:id,name,address,phone',
                'transaction:id,transaction_number,transaction_date,channel',
                'customer:id,name',
                'creator:id,name',
                'approver:id,name',
                'items',
            ])
            ->findOrFail($salesReturn);

        $this->assertOutletAccess($user, (string) $model->outlet_id);

        $pdf = Pdf::loadView('pdf.transactions.sales-return', ['doc' => $model])
            ->setPaper('a4', 'portrait');

        return $pdf->stream("{$model->return_number}.pdf");
    }

    private function assertOutletAccess(mixed $user, string $outletId): void
    {
        if (! $user->is_root_user && ! SelectedOutlet::make($user)->findAccessibleOutlet($outletId)) {
            abort(403, 'Kamu tidak memiliki akses ke outlet ini.');
        }
    }
}
