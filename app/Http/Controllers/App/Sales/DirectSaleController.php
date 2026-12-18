<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Sales;

use App\Constants\AuthorizationMessage;
use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\ShiftStatus;
use App\Enums\TransactionStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Sales\DirectSales\GetDirectSaleRequest;
use App\Http\Requests\App\Sales\DirectSales\UpdateDirectSalePaymentRequest;
use App\Models\Audit\ActivityLog;
use App\Models\Master\PaymentMethod;
use App\Models\Sales\Transaction;
use App\Services\App\Transaction\TransactionPaymentCorrectionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class DirectSaleController extends Controller
{
    /**
     * Display a listing of direct sales (POS) transactions.
     */
    public function index(GetDirectSaleRequest $request): InertiaResponse|JsonResponse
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

        $scopeFilters = Arr::except($filters, ['channel', 'search']);

        $query = Transaction::query()
            ->select([
                'id',
                'outlet_id',
                'customer_id',
                'shift_id',
                'created_by',
                'channel',
                'type',
                'transaction_number',
                'transaction_date',
                'total',
                'total_paid',
                'status',
                'payment_status',
                'created_at',
            ])
            ->where('channel', SalesChannelEnum::POS->value)
            ->when(
                $effectiveOutletId !== null,
                fn (Builder $q) => $q->where('outlet_id', $effectiveOutletId),
                fn (Builder $q) => $q->whereIn('outlet_id', $accessibleOutletIds)
            )
            ->with([
                'customer:id,name,phone,email',
                'outlet:id,name',
                'creator:id,name',
                'shift:id,user_id,shift_number',
                'shift.user:id,name',
            ])
            ->filters($scopeFilters)
            ->when(
                $filters['search'] ?? null,
                function (Builder $q, $search) {
                    $search = trim((string) $search);
                    $q->where(function (Builder $sub) use ($search) {
                        $sub->whereLike('transaction_number', "%{$search}%")
                            ->orWhereHas('customer', fn (Builder $cust) => $cust->whereLike('name', "%{$search}%"))
                            ->orWhereHas('creator', fn (Builder $creator) => $creator->whereLike('name', "%{$search}%"))
                            ->orWhereHas('shift.user', fn (Builder $cashier) => $cashier->whereLike('name', "%{$search}%"));
                    });
                }
            )
            ->sortable($sort, $direction);

        $transactions = $query
            ->paginate($perPage)
            ->withQueryString();

        if ($request->wantsJson()) {
            return Response::json($transactions);
        }

        return Inertia::render('Transactions/DirectSales/Index', [
            'transactions' => $transactions,
            'filters' => $filters,
            'params' => $filters,
            'outlets' => $accessibleOutlets,
        ]);
    }

    /**
     * Display the specified direct sale (POS) transaction details.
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

        if ($channel !== SalesChannelEnum::POS->value) {
            abort(404);
        }

        $transaction->load([
            'items.product',
            'items.productItem',
            'payments.paymentMethod',
            'shift:id,user_id,shift_number,status,closed_at',
            'shift.user:id,name',
            'outlet:id,name,business_id',
            'customer:id,name,phone,email',
            'creator:id,name',
            'voidedBy:id,name',
            'promos',
        ]);

        $availablePaymentMethods = PaymentMethod::query()
            ->where('business_id', $user->business_id)
            ->activeForOutlet((string) $transaction->outlet_id)
            ->orderedByIndustryStandard()
            ->get([
                'id',
                'name',
                'type',
                'provider',
                'reference_policy',
                'is_system',
            ])
            ->map(static fn (PaymentMethod $method): array => [
                'id' => $method->id,
                'name' => $method->name,
                'type' => strtolower((string) $method->type),
                'provider' => $method->provider,
                'reference_policy' => $method->reference_policy instanceof \BackedEnum
                    ? $method->reference_policy->value
                    : (string) ($method->reference_policy ?? 'optional'),
                'is_cash' => strtolower((string) $method->type) === 'cash' || str_contains(strtolower((string) $method->name), 'tunai'),
            ])
            ->values();

        $shiftStatus = $transaction->shift
            ? ($transaction->shift->status instanceof \BackedEnum ? $transaction->shift->status->value : (string) $transaction->shift->status)
            : 'none';
        $txStatus = $transaction->status instanceof \BackedEnum ? $transaction->status->value : (string) $transaction->status;

        $canCorrectPayment = in_array($txStatus, [TransactionStatus::Completed->value, 'paid'], true)
            && ($user->is_root_user
                || $user->can(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value)
                || $user->can(PermissionEnum::TRANSACTION_VOID->value));

        $correctionLogs = ActivityLog::query()
            ->where('business_id', $user->business_id)
            ->where('subject_id', $transaction->id)
            ->where('action', 'transaction.payment_corrected')
            ->with('causer:id,name')
            ->latest('created_at')
            ->limit(20)
            ->get(['id', 'causer_id', 'causer_type', 'description', 'properties', 'created_at'])
            ->map(static fn (ActivityLog $log): array => [
                'id' => $log->id,
                'actor_name' => $log->causer?->name ?? '-',
                'description' => $log->description,
                'old_payments' => $log->properties['old']['payments'] ?? [],
                'new_payments' => $log->properties['new']['payments'] ?? [],
                'reason' => $log->properties['metadata']['reason'] ?? null,
                'source' => $log->properties['metadata']['source'] ?? null,
                'shift_status' => $log->properties['metadata']['shift_status'] ?? null,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values();

        $payload = $transaction->toArray();
        $payload['available_payment_methods'] = $availablePaymentMethods;
        $payload['can_correct_payment'] = $canCorrectPayment;
        $payload['can_switch_cash_type'] = $shiftStatus !== ShiftStatus::Closed->value;
        $payload['shift_status'] = $shiftStatus;
        $payload['payment_correction_logs'] = $correctionLogs;

        return Response::json([
            'data' => $payload,
        ]);
    }

    /**
     * Correct payment method(s) on a direct sale transaction from Backoffice.
     */
    public function updatePaymentMethod(
        UpdateDirectSalePaymentRequest $request,
        Transaction $transaction,
        TransactionPaymentCorrectionService $correctionService,
    ): JsonResponse {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $channel = $transaction->channel instanceof SalesChannelEnum
            ? $transaction->channel->value
            : (string) $transaction->channel;

        if ($channel !== SalesChannelEnum::POS->value) {
            abort(404);
        }

        try {
            $correctionService->correctPayments(
                transaction: $transaction,
                newPayments: $request->validated('payments'),
                reason: (string) $request->validated('reason'),
                actor: $user,
                source: 'backoffice',
            );
        } catch (ValidationException $e) {
            return Response::json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?? 'Validasi koreksi pembayaran gagal.',
                'errors' => $e->errors(),
            ], 422);
        }

        return Response::json([
            'success' => true,
            'message' => 'Metode pembayaran transaksi berhasil diperbarui.',
        ]);
    }
}
