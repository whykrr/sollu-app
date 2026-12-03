<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Sales;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionStatus;
use App\Events\Transaction\TransactionCompleted;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Sales\Invoices\CancelSalesInvoiceRequest;
use App\Http\Requests\App\Sales\Invoices\DeleteSalesInvoiceRequest;
use App\Http\Requests\App\Sales\Invoices\GetSalesInvoiceRequest;
use App\Http\Requests\App\Sales\Invoices\RecordPaymentInvoiceRequest;
use App\Http\Requests\App\Sales\Invoices\StoreSalesInvoiceRequest;
use App\Http\Requests\App\Sales\Invoices\UpdateDueDateRequest;
use App\Http\Requests\App\Sales\Invoices\UpdateSalesInvoiceRequest;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Services\App\Transaction\Contracts\B2bTransactionServiceInterface;
use App\Services\App\Transaction\DynamicInvoiceNumberService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class SalesInvoiceController extends Controller
{
    public function __construct(
        private readonly B2bTransactionServiceInterface $b2bTransactionService,
    ) {}

    /**
     * Display a listing of wholesale/B2B sales invoices.
     */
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

        $scopeFilters = Arr::except($filters, ['channel']);

        $query = Transaction::query()
            ->select([
                'id',
                'outlet_id',
                'customer_id',
                'channel',
                'type',
                'transaction_number',
                'transaction_date',
                'total',
                'balance_due',
                'status',
                'payment_status',
                'created_at',
            ])
            ->where('channel', SalesChannelEnum::Wholesale->value)
            ->when(
                $effectiveOutletId !== null,
                fn (Builder $q) => $q->where('outlet_id', $effectiveOutletId),
                fn (Builder $q) => $q->whereIn('outlet_id', $accessibleOutletIds)
            )
            ->with([
                'customer:id,name,phone,email',
                'outlet:id,name',
                'invoice:id,transaction_id,invoice_number,invoice_date,due_date,payment_term,status',
            ])
            ->filters($scopeFilters)
            ->sortable($sort, $direction);

        $transactions = $query
            ->paginate($perPage)
            ->withQueryString();

        if ($request->wantsJson()) {
            return Response::json($transactions);
        }

        return Inertia::render('Sales/Invoices/Index', [
            'transactions' => $transactions,
            'filters' => $filters,
            'params' => $filters,
            'outlets' => $accessibleOutlets,
        ]);
    }

    /**
     * Display the specified sales invoice details.
     */
    public function show(Request $request, Transaction $transaction): JsonResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $channel = $transaction->channel instanceof SalesChannelEnum
            ? $transaction->channel->value
            : (string) $transaction->channel;

        if ($channel === SalesChannelEnum::POS->value) {
            abort(404);
        }

        $transaction->load([
            'items.product',
            'items.productItem',
            'items.inventoryItem',
            'payments.paymentMethod',
            'invoice',
            'customer',
            'outlet',
            'creator',
            'promos',
        ]);

        return Response::json([
            'data' => $transaction,
        ]);
    }

    /**
     * Store a newly created sales invoice.
     */
    public function store(StoreSalesInvoiceRequest $request): JsonResponse|RedirectResponse
    {
        $dto = $request->toDTO();
        $user = $request->user();

        $transaction = $this->b2bTransactionService->createTransaction($dto, $user);

        // Jika diajukan untuk persetujuan supervisor
        if ($dto->submitForApproval) {
            $message = 'Faktur penjualan berhasil diajukan untuk persetujuan supervisor.';
        } elseif ($request->boolean('issue_now')) {
            $paymentData = $request->input('payment', []);
            $transaction = $this->b2bTransactionService->issueInvoice($transaction, $user, $paymentData);
            $message = 'Faktur penjualan berhasil diterbitkan.';
        } else {
            $message = 'Draf faktur penjualan berhasil disimpan.';
        }

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction->fresh(['invoice', 'items', 'customer']),
            ], 201);
        }

        return redirect()
            ->back()
            ->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Approve a pending sales invoice and issue official invoice.
     */
    public function approve(Request $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        // 1. Tenant Isolation
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        // 2. Supervisor Authorization check
        if (! $user->is_root_user && ! $user->can(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value)) {
            abort(403, 'Anda tidak memiliki wewenang supervisi untuk menyetujui transaksi.');
        }

        // 3. Maker-Checker constraint: Maker cannot approve their own transaction
        if (! $user->is_root_user && $transaction->created_by === $user->id) {
            abort(403, 'Pelanggaran SoD: Pembuat faktur tidak dapat menyetujui transaksinya sendiri.');
        }

        // 4. Validate status
        $currentStatus = $transaction->status instanceof TransactionStatus
            ? $transaction->status->value
            : (string) $transaction->status;

        if (! in_array($currentStatus, ['pending_approval', 'draft'], true)) {
            abort(422, 'Hanya transaksi dengan status menunggu persetujuan yang dapat disetujui.');
        }

        return DB::transaction(function () use ($transaction, $user, $request) {
            $outlet = $transaction->outlet ?? Outlet::findOrFail($transaction->outlet_id);

            // Update transaction status
            $transaction->status = TransactionStatus::Completed;
            $transaction->updated_by = $user->id;
            $transaction->save();

            // Generate official invoice number via DynamicInvoiceNumberService
            $invoiceNumber = app(DynamicInvoiceNumberService::class)->generate(
                $outlet,
                $transaction->transaction_date
            );

            // Due date calculation
            $dueDate = $transaction->invoice?->due_date;
            if (! $dueDate) {
                $dueDate = Carbon::parse($transaction->transaction_date)->addDays(30);
            }

            if ($transaction->invoice) {
                $transaction->invoice->update([
                    'invoice_number' => $invoiceNumber,
                    'status' => TransactionStatus::Completed,
                    'due_date' => $dueDate,
                    'notes' => $transaction->notes,
                ]);
            } else {
                $transaction->invoice()->create([
                    'invoice_number' => $invoiceNumber,
                    'invoice_date' => $transaction->transaction_date,
                    'due_date' => $dueDate,
                    'payment_term' => 'credit',
                    'payment_term_code' => 'custom',
                    'status' => TransactionStatus::Completed,
                    'notes' => $transaction->notes,
                    'created_by' => $user->id,
                ]);
            }

            // Dispatch TransactionCompleted event
            TransactionCompleted::dispatch($transaction);

            // Audit log
            app(ActivityLoggerInterface::class)->log(
                module: AuditModuleEnum::POS->value,
                action: 'transaction.approved',
                description: "Faktur penjualan {$transaction->transaction_number} disetujui oleh supervisor {$user->name} dan faktur {$invoiceNumber} diterbitkan.",
                subject: $transaction,
                causer: $user,
                businessId: $user->business_id,
                outletId: $outlet->id,
            );

            $message = 'Faktur penjualan berhasil disetujui dan faktur resmi telah diterbitkan.';

            if ($request->wantsJson()) {
                return Response::json([
                    'message' => $message,
                    'data' => $transaction->fresh(['invoice', 'items', 'customer']),
                ]);
            }

            return redirect()
                ->back()
                ->with(FlashDataVariable::SUCCESS->value, $message);
        });
    }

    /**
     * Reject a pending sales invoice.
     */
    public function reject(Request $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        // 1. Tenant Isolation
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        // 2. Supervisor Authorization check
        if (! $user->is_root_user && ! $user->can(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value)) {
            abort(403, 'Anda tidak memiliki wewenang supervisi untuk menolak transaksi.');
        }

        // 3. Maker-Checker constraint
        if (! $user->is_root_user && $transaction->created_by === $user->id) {
            abort(403, 'Pelanggaran SoD: Pembuat faktur tidak dapat memproses persetujuan transaksinya sendiri.');
        }

        // 4. Validate status
        $currentStatus = $transaction->status instanceof TransactionStatus
            ? $transaction->status->value
            : (string) $transaction->status;

        if ($currentStatus !== 'pending_approval') {
            abort(422, 'Hanya transaksi yang menunggu persetujuan yang dapat ditolak.');
        }

        $reason = $request->input('reason', 'Ditolak oleh supervisor.');

        return DB::transaction(function () use ($transaction, $user, $reason, $request) {
            $transaction->status = TransactionStatus::Cancelled;
            $transaction->notes = trim(($transaction->notes ? $transaction->notes."\n" : '')."[Ditolak Supervisor]: {$reason}");
            $transaction->updated_by = $user->id;
            $transaction->save();

            if ($transaction->invoice) {
                $transaction->invoice->update([
                    'status' => TransactionStatus::Cancelled,
                ]);
            }

            app(ActivityLoggerInterface::class)->log(
                module: AuditModuleEnum::POS->value,
                action: 'transaction.rejected',
                description: "Faktur penjualan {$transaction->transaction_number} ditolak oleh supervisor {$user->name}. Alasan: {$reason}",
                subject: $transaction,
                causer: $user,
                businessId: $user->business_id,
                outletId: $transaction->outlet_id,
            );

            $message = 'Faktur penjualan telah ditolak.';

            if ($request->wantsJson()) {
                return Response::json([
                    'message' => $message,
                    'data' => $transaction->fresh(),
                ]);
            }

            return redirect()
                ->back()
                ->with(FlashDataVariable::SUCCESS->value, $message);
        });
    }

    /**
     * Update an existing draft sales invoice.
     */
    public function update(UpdateSalesInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $dto = $request->toDTO();
        $transaction = $this->b2bTransactionService->updateDraftTransaction($transaction, $dto, $user);

        // Jika user memilih untuk langsung menerbitkan faktur
        if ($request->boolean('issue_now')) {
            $paymentData = $request->input('payment', []);
            $transaction = $this->b2bTransactionService->issueInvoice($transaction, $user, $paymentData);
            $message = 'Faktur penjualan berhasil diterbitkan.';
        } else {
            $message = 'Draf faktur penjualan berhasil diperbarui.';
        }

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction,
            ]);
        }

        return redirect()
            ->back()
            ->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Delete an existing draft sales invoice.
     */
    public function destroy(DeleteSalesInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $this->b2bTransactionService->deleteDraftTransaction($transaction, $user);
        $message = 'Draf faktur penjualan berhasil dihapus.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
            ]);
        }

        return redirect()
            ->back()
            ->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Issue invoice for an existing transaction.
     */
    public function issue(Request $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $paymentData = $request->input('payment', []);
        $transaction = $this->b2bTransactionService->issueInvoice($transaction, $user, $paymentData);
        $message = 'Faktur berhasil diterbitkan.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction,
            ]);
        }

        return redirect()
            ->back()
            ->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Record payment for a sales invoice.
     */
    public function recordPayment(RecordPaymentInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $dto = $request->toDTO();
        $transaction = $this->b2bTransactionService->recordPayment($transaction, $dto, $user);
        $message = 'Pembayaran berhasil dicatat.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction,
            ]);
        }

        return redirect()
            ->back()
            ->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Update due date for a sales invoice.
     */
    public function updateDueDate(UpdateDueDateRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $transaction = $this->b2bTransactionService->updateDueDate(
            $transaction,
            (string) $request->validated('due_date'),
            $user,
            $request->validated('reason')
        );
        $message = 'Tanggal jatuh tempo berhasil diperbarui.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction,
            ]);
        }

        return redirect()
            ->back()
            ->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Cancel sales invoice and restore inventory stock balance.
     */
    public function cancel(CancelSalesInvoiceRequest $request, Transaction $transaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $transaction = $this->b2bTransactionService->cancelTransaction(
            $transaction,
            $user,
            $request->validated('reason')
        );
        $message = 'Faktur penjualan berhasil dibatalkan dan saldo stok inventori telah dipulihkan.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $transaction,
            ]);
        }

        return redirect()
            ->back()
            ->with(FlashDataVariable::SUCCESS->value, $message);
    }
}
