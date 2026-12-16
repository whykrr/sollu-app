<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Transactions;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\DatePresetEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Transactions\Invoices\GetSalesInvoiceRequest;
use App\Http\Requests\App\Transactions\Invoices\IssueSalesInvoiceRequest;
use App\Http\Requests\App\Transactions\Invoices\RecordSalesInvoicePaymentRequest;
use App\Http\Requests\App\Transactions\Invoices\RejectSalesInvoiceRequest;
use App\Http\Requests\App\Transactions\Invoices\StoreSalesInvoiceRequest;
use App\Http\Requests\App\Transactions\Invoices\UpdateSalesInvoiceDueDateRequest;
use App\Http\Requests\App\Transactions\Invoices\UpdateSalesInvoiceRequest;
use App\Http\Requests\App\Transactions\Invoices\VoidSalesInvoiceRequest;
use App\Jobs\Transactions\ExportSalesInvoicesJob;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use App\Models\User;
use App\Services\App\SalesInvoice\ApproveRejectSalesInvoiceService;
use App\Services\App\SalesInvoice\CreateSalesInvoiceService;
use App\Services\App\SalesInvoice\IssueSalesInvoiceService;
use App\Services\App\SalesInvoice\RecordSalesInvoicePaymentService;
use App\Services\App\SalesInvoice\SalesInvoicePdfService;
use App\Services\App\SalesInvoice\SalesInvoiceSettingResolver;
use App\Services\App\SalesInvoice\UpdateSalesInvoiceService;
use App\Services\App\SalesInvoice\VoidSalesInvoiceService;
use App\Services\App\Settings\PaymentMethodService;
use BackedEnum;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class SalesInvoiceController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        private readonly CreateSalesInvoiceService $createService,
        private readonly UpdateSalesInvoiceService $updateService,
        private readonly IssueSalesInvoiceService $issueService,
        private readonly ApproveRejectSalesInvoiceService $approveRejectService,
        private readonly RecordSalesInvoicePaymentService $paymentService,
        private readonly VoidSalesInvoiceService $voidService,
        private readonly SalesInvoicePdfService $pdfService,
        private readonly SalesInvoiceSettingResolver $settingResolver,
        private readonly PaymentMethodService $paymentMethodService,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    public function formOptions(Request $request): JsonResponse
    {
        $user = $request->user();
        $outletId = $request->input('outlet_id');

        $outlet = $outletId
            ? Outlet::currentBusiness($user->business_id)
                ->select(['id', 'business_id', 'name'])
                ->where('id', $outletId)
                ->first()
            : null;

        $settings = $this->settingResolver->resolve($outlet);
        $paymentMethods = $this->paymentMethodService
            ->getForInternalApi($user->business_id, $outlet?->id ?? ($outletId ?: null))
            ->map(fn ($pm) => [
                'id' => $pm->id,
                'name' => $pm->name,
                'type' => $pm->type,
                'provider' => $pm->provider,
                'account_number' => $pm->account_number,
                'account_name' => $pm->account_name,
                'reference_policy' => $pm->reference_policy instanceof BackedEnum ? $pm->reference_policy->value : (string) ($pm->reference_policy ?? 'optional'),
                'open_cash_drawer' => (bool) $pm->open_cash_drawer,
                'instructions' => $pm->instructions,
                'qr_image_url' => $pm->qr_image_url,
                'is_system' => (bool) $pm->is_system,
                'is_active' => (bool) $pm->is_active,
                'is_enabled' => $pm->outletPaymentMethods->firstWhere('outlet_id', $outletId)?->is_enabled ?? true,
            ])
            ->values();

        return Response::json([
            'data' => [
                'settings' => $settings,
                'payment_methods' => $paymentMethods,
            ],
        ]);
    }

    public function index(GetSalesInvoiceRequest $request): InertiaResponse|JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $effectiveOutletId = SelectedOutlet::resolveEffectiveOutletId(
            $user,
            $validated['outlet_id'] ?? $validated['outlet'] ?? null
        );

        $dateRange = DatePresetEnum::resolveRange(
            $validated['preset'] ?? null,
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null
        );

        $filters = [
            ...$validated,
            'outlet' => $effectiveOutletId,
            'outlet_id' => $effectiveOutletId,
            'start_date' => $dateRange['start_date'],
            'end_date' => $dateRange['end_date'],
            'preset' => $dateRange['preset'],
        ];

        $sort = $validated['sort'] ?? 'created_at';
        $direction = $validated['direction'] ?? 'desc';
        $perPage = (int) ($validated['perpage'] ?? $validated['per_page'] ?? 15);

        $accessibleOutlets = SelectedOutlet::make($user)->getAccessibleOutletsList();
        $accessibleOutletIds = array_values(array_filter(array_map(
            fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item->id,
            $accessibleOutlets
        )));

        $targetOutletIds = $effectiveOutletId !== null ? [$effectiveOutletId] : $accessibleOutletIds;
        $scopeFilters = Arr::except($filters, ['channel', 'aging']);
        $aging = $filters['aging'] ?? null;

        $baseQuery = Transaction::query()
            ->where('business_id', $user->business_id)
            ->where('channel', SalesChannelEnum::Wholesale->value)
            ->where('status', '!=', TransactionStatus::Draft->value)
            ->when(
                ! empty($targetOutletIds),
                fn (Builder $q) => $q->whereIn('outlet_id', $targetOutletIds),
                fn (Builder $q) => $q->whereRaw('1 = 0')
            )
            ->filters($scopeFilters)
            ->when($aging === 'overdue', function (Builder $q) {
                $q->where('status', TransactionStatus::Completed->value)
                    ->where('balance_due', '>', 0)
                    ->whereHas('invoice', fn (Builder $inv) => $inv->where('due_date', '<', now()->toDateString()));
            })
            ->when($aging === 'due_soon', function (Builder $q) {
                $q->where('status', TransactionStatus::Completed->value)
                    ->where('balance_due', '>', 0)
                    ->whereHas('invoice', fn (Builder $inv) => $inv->whereBetween('due_date', [
                        now()->toDateString(),
                        now()->addDays(7)->toDateString(),
                    ]));
            });

        // 1. Single aggregate query for Aging Piutang KPI widgets
        $today = now()->toDateString();
        $summaryRow = DB::table('transactions')
            ->leftJoin('transaction_invoices', 'transaction_invoices.transaction_id', '=', 'transactions.id')
            ->where('transactions.business_id', $user->business_id)
            ->where('transactions.channel', SalesChannelEnum::Wholesale->value)
            ->when(
                ! empty($targetOutletIds),
                fn ($q) => $q->whereIn('transactions.outlet_id', $targetOutletIds),
                fn ($q) => $q->whereRaw('1 = 0')
            )
            ->when($filters['start_date'] ?? null, fn ($q, $s) => $q->where('transactions.transaction_date', '>=', Carbon::parse($s)->startOfDay()))
            ->when($filters['end_date'] ?? null, fn ($q, $e) => $q->where('transactions.transaction_date', '<=', Carbon::parse($e)->endOfDay()))
            ->selectRaw("
                COALESCE(SUM(CASE WHEN transactions.status = 'completed' THEN transactions.total ELSE 0 END), 0) as total_billed,
                COALESCE(SUM(CASE WHEN transactions.status = 'completed' THEN transactions.total_paid ELSE 0 END), 0) as total_paid,
                COALESCE(SUM(CASE WHEN transactions.status = 'completed' AND transactions.balance_due > 0 THEN transactions.balance_due ELSE 0 END), 0) as total_unpaid,
                COALESCE(SUM(CASE WHEN transactions.status = 'completed' AND transactions.balance_due > 0 AND transaction_invoices.due_date < ? THEN transactions.balance_due ELSE 0 END), 0) as total_overdue
            ", [$today])
            ->first();

        $summary = [
            'total_billed' => (float) ($summaryRow->total_billed ?? 0),
            'total_paid' => (float) ($summaryRow->total_paid ?? 0),
            'total_unpaid' => (float) ($summaryRow->total_unpaid ?? 0),
            'total_overdue' => (float) ($summaryRow->total_overdue ?? 0),
        ];

        // 2. Paginated list with explicit columns & bounded relations
        $transactions = (clone $baseQuery)
            ->select([
                'id',
                'outlet_id',
                'customer_id',
                'created_by',
                'channel',
                'type',
                'transaction_number',
                'transaction_date',
                'total',
                'total_paid',
                'balance_due',
                'status',
                'payment_status',
                'created_at',
            ])
            ->with([
                'customer:id,name,phone',
                'outlet:id,name',
                'creator:id,name',
                'invoice:id,transaction_id,invoice_number,invoice_date,due_date,payment_term,payment_term_code,customer_po_number,status,requires_approval',
            ])
            ->sortable($sort, $direction)
            ->paginate($perPage)
            ->withQueryString();

        if ($request->wantsJson()) {
            return Response::json([
                'summary' => $summary,
                'transactions' => $transactions,
            ]);
        }

        return Inertia::render('Transactions/Invoices/Index', [
            'transactions' => $transactions,
            'summary' => $summary,
            'filters' => $filters,
            'params' => $filters,
            'outlets' => $accessibleOutlets,
        ]);
    }

    public function show(Request $request, Transaction $transaction): JsonResponse
    {
        $user = $request->user();
        if ($transaction->business_id !== $user?->business_id && $transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $channel = $transaction->channel instanceof SalesChannelEnum
            ? $transaction->channel->value
            : (string) $transaction->channel;

        if ($channel === SalesChannelEnum::POS->value) {
            abort(404);
        }

        $transaction->load([
            'items:id,transaction_id,product_id,product_item_id,inventory_item_id,product_name,sku,uom_name,price,qty,discount_amount,subtotal,unit_cogs,notes,metadata',
            'payments:id,transaction_id,payment_method_id,amount,change_amount,payment_reference,payment_date,notes,created_by',
            'payments.paymentMethod:id,name,type',
            'invoice',
            'customer:id,name,phone,email,address',
            'outlet:id,name,address,phone',
        ]);

        // Batch all user relations (creator, invoice actors, payment creators) into 1 query
        $userIds = array_values(array_unique(array_filter([
            $transaction->created_by,
            $transaction->invoice?->issued_by,
            $transaction->invoice?->approved_by,
            $transaction->invoice?->rejected_by,
            $transaction->invoice?->voided_by,
            ...$transaction->payments->pluck('created_by')->all(),
        ])));

        $users = empty($userIds)
            ? collect()
            : User::query()->whereIn('id', $userIds)->select(['id', 'name'])->get()->keyBy('id');

        $transaction->setRelation('creator', $transaction->created_by ? $users->get($transaction->created_by) : null);
        if ($transaction->invoice) {
            $transaction->invoice->setRelation('issuer', $transaction->invoice->issued_by ? $users->get($transaction->invoice->issued_by) : null);
            $transaction->invoice->setRelation('approver', $transaction->invoice->approved_by ? $users->get($transaction->invoice->approved_by) : null);
            $transaction->invoice->setRelation('rejector', $transaction->invoice->rejected_by ? $users->get($transaction->invoice->rejected_by) : null);
            $transaction->invoice->setRelation('voider', $transaction->invoice->voided_by ? $users->get($transaction->invoice->voided_by) : null);
        }
        $transaction->payments->each(function ($payment) use ($users) {
            $payment->setRelation('creator', $payment->created_by ? $users->get($payment->created_by) : null);
        });

        if ($transaction->status === TransactionStatus::Draft) {
            $invItemIds = $transaction->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
            if (! empty($invItemIds)) {
                $stockMap = DB::table('inventory_balances')
                    ->where('outlet_id', $transaction->outlet_id)
                    ->whereIn('inventory_item_id', $invItemIds)
                    ->pluck('current_stock', 'inventory_item_id');

                $transaction->items->each(function ($item) use ($stockMap) {
                    $meta = is_array($item->metadata) ? $item->metadata : [];
                    $tracks = (bool) ($meta['track_inventory'] ?? false);
                    $item->setAttribute(
                        'available_stock',
                        $tracks && $item->inventory_item_id
                            ? (float) ($stockMap[$item->inventory_item_id] ?? 0.0)
                            : null
                    );
                });
            }
        }

        return Response::json([
            'data' => $transaction,
        ]);
    }

    public function store(StoreSalesInvoiceRequest $request): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        if (($data['action'] ?? 'issue') === 'draft') {
            $data['action'] = 'issue';
        }

        $transaction = $this->createService->execute(
            data: $data,
            actor: $request->user(),
            loadRelations: $request->wantsJson(),
        );
        $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::SalesInvoice);
        $message = match ($transaction->status) {
            TransactionStatus::Completed => 'Faktur penjualan berhasil diterbitkan.',
            TransactionStatus::PendingApproval => 'Faktur penjualan berhasil diajukan untuk persetujuan supervisor.',
            default => 'Draf faktur penjualan berhasil disimpan.',
        };

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction,
            ], 201);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function update(UpdateSalesInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $updated = $this->updateService->execute(
            transaction: $transaction,
            data: $request->validated(),
            actor: $request->user(),
            loadRelations: $request->wantsJson(),
        );
        $message = match ($updated->status) {
            TransactionStatus::Completed => 'Faktur penjualan berhasil diterbitkan.',
            TransactionStatus::PendingApproval => 'Faktur penjualan berhasil diajukan untuk persetujuan supervisor.',
            default => 'Draf faktur penjualan berhasil diperbarui.',
        };

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $updated,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function destroy(Request $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if (! $user?->can('sales_invoice.delete')) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        if ($transaction->business_id !== $user->business_id && $transaction->outlet?->business_id !== $user->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        if ($transaction->status !== TransactionStatus::Draft) {
            abort(422, 'Hanya faktur berstatus Draf yang dapat dihapus.');
        }

        DB::transaction(function () use ($transaction, $user) {
            $txNumber = $transaction->transaction_number;
            $outletId = $transaction->outlet_id;
            $transaction->items()->delete();
            $transaction->invoice()?->delete();
            $transaction->delete();

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'sales_invoice.draft_deleted',
                description: "Draf faktur {$txNumber} dihapus oleh {$user->name}.",
                subject: null,
                causer: $user,
                businessId: $user->business_id,
                outletId: $outletId,
            );
        });

        if ($request->wantsJson()) {
            return Response::json(['message' => ResourceMessage::DELETE_SUCCESS]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, ResourceMessage::DELETE_SUCCESS);
    }

    public function issue(IssueSalesInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->business_id !== $user?->business_id && $transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $issued = $this->issueService->execute(
            transaction: $transaction,
            actor: $user,
            initialPayment: $request->validated('payment'),
            loadRelations: $request->wantsJson(),
        );

        $message = 'Faktur penjualan resmi berhasil diterbitkan.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $issued,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function approve(Request $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $approved = $this->approveRejectService->approve(
            transaction: $transaction,
            approver: $request->user(),
            loadRelations: $request->wantsJson(),
        );
        $message = 'Faktur penjualan disetujui dan resmi diterbitkan.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $approved,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function reject(RejectSalesInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $rejected = $this->approveRejectService->reject(
            transaction: $transaction,
            approver: $request->user(),
            reason: (string) $request->validated('reason'),
            loadRelations: $request->wantsJson(),
        );
        $message = 'Pengajuan faktur penjualan telah ditolak.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $rejected,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function recordPayment(RecordSalesInvoicePaymentRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $updated = $this->paymentService->execute(
            transaction: $transaction,
            data: $request->validated(),
            actor: $request->user(),
            loadRelations: $request->wantsJson(),
        );
        $message = 'Pembayaran faktur berhasil dicatat.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $updated,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function updateDueDate(UpdateSalesInvoiceDueDateRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->business_id !== $user?->business_id && $transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        if (! $transaction->invoice) {
            abort(404, 'Data faktur tidak ditemukan.');
        }

        $newDueDate = Carbon::parse((string) $request->validated('due_date'))->toDateString();
        $oldDueDate = $transaction->invoice->due_date?->toDateString();

        $transaction->invoice->update([
            'due_date' => $newDueDate,
        ]);

        $this->auditLogger->log(
            module: AuditModuleEnum::POS->value,
            action: 'sales_invoice.due_date_updated',
            description: "Jatuh tempo faktur {$transaction->invoice->invoice_number} diubah dari {$oldDueDate} ke {$newDueDate}.",
            subject: $transaction,
            causer: $user,
            businessId: $user->business_id,
            outletId: $transaction->outlet_id,
            properties: [
                'old_due_date' => $oldDueDate,
                'new_due_date' => $newDueDate,
                'reason' => $request->validated('reason'),
            ]
        );

        $message = 'Tanggal jatuh tempo berhasil diperbarui.';
        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction->fresh(['invoice']),
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function void(VoidSalesInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $voided = $this->voidService->execute(
            transaction: $transaction,
            actor: $request->user(),
            reason: (string) $request->validated('reason'),
            loadRelations: $request->wantsJson(),
        );
        $message = 'Faktur penjualan berhasil dibatalkan (Void) dan stok telah dipulihkan.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $voided,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function downloadInvoicePdf(Request $request, Transaction $transaction): HttpResponse
    {
        $this->authorizeInvoiceAccess($request, $transaction);

        return $this->pdfService->generateInvoicePdf($transaction);
    }

    public function downloadDeliveryNotePdf(Request $request, Transaction $transaction): HttpResponse
    {
        $this->authorizeInvoiceAccess($request, $transaction);

        return $this->pdfService->generateDeliveryNotePdf($transaction);
    }

    public function downloadPaymentReceiptPdf(Request $request, Transaction $transaction, TransactionPayment $payment): HttpResponse
    {
        $this->authorizeInvoiceAccess($request, $transaction);

        if ($payment->transaction_id !== $transaction->id) {
            abort(404);
        }

        return $this->pdfService->generatePaymentReceiptPdf($transaction, $payment);
    }

    public function export(GetSalesInvoiceRequest $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $effectiveOutletId = SelectedOutlet::resolveEffectiveOutletId(
            $user,
            $validated['outlet_id'] ?? $validated['outlet'] ?? null
        );
        $dateRange = DatePresetEnum::resolveRange(
            $validated['preset'] ?? null,
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null
        );

        $filters = [
            ...$validated,
            'start_date' => $dateRange['start_date'],
            'end_date' => $dateRange['end_date'],
        ];

        $accessibleOutlets = SelectedOutlet::make($user)->getAccessibleOutletsList();
        $accessibleOutletIds = array_values(array_filter(array_map(
            fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item->id,
            $accessibleOutlets
        )));
        $targetOutletIds = $effectiveOutletId !== null ? [$effectiveOutletId] : $accessibleOutletIds;

        ExportSalesInvoicesJob::dispatch($user, $user->business_id, $targetOutletIds, $filters);

        $message = 'Ekspor data Faktur Penjualan sedang diproses. Anda akan menerima notifikasi saat berkas siap diunduh.';
        if ($request->wantsJson()) {
            return Response::json(['message' => $message]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    private function authorizeInvoiceAccess(Request $request, Transaction $transaction): void
    {
        $user = $request->user();
        if ($transaction->business_id !== $user?->business_id && $transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        if (! $transaction->invoice) {
            abort(404, 'Faktur belum tersedia untuk transaksi ini.');
        }
    }
}
