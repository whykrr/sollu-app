<?php

declare(strict_types=1);

namespace App\Services\App\Transaction;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\FeatureEnum;
use App\Enums\PaymentReferencePolicy;
use App\Enums\PermissionEnum;
use App\Enums\SalesReturnStatus;
use App\Enums\ShiftStatus;
use App\Enums\TransactionStatus;
use App\Models\Master\PaymentMethod;
use App\Models\OutletDevice;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use App\Models\User;
use App\Services\Pos\PosNudgeQueueService;
use App\Services\Pos\PosSupervisorAuthService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionPaymentCorrectionService
{
    public function __construct(
        private readonly ActivityLoggerInterface $auditLogger,
        private readonly PosSupervisorAuthService $supervisorAuthService,
        private readonly PosNudgeQueueService $nudgeQueue,
    ) {}

    /**
     * Correct payment method(s) on a completed POS transaction without voiding or re-ringing items.
     *
     * Rules:
     * - POS source: only allowed while the transaction's shift is still open.
     * - Backoffice source: open shift allows any change; closed shift allows Non-Cash <-> Non-Cash only
     *   (Cash <-> Non-Cash is blocked to protect reconciled physical cash & deposit ledgers).
     * - Preserves PostgreSQL co-partitioned FK (transaction_id, transaction_date).
     *
     * @param  array<int, array<string, mixed>>  $newPayments
     * @param  array<string, mixed>|null  $supervisorAuthPayload
     *
     * @throws ValidationException
     */
    public function correctPayments(
        Transaction $transaction,
        array $newPayments,
        string $reason,
        User $actor,
        string $source = 'backoffice',
        ?User $supervisor = null,
        ?array $supervisorAuthPayload = null,
        ?OutletDevice $device = null,
        bool $forceAcceptOffline = false,
    ): Transaction {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan koreksi metode pembayaran wajib diisi.',
            ]);
        }

        if (empty($newPayments)) {
            throw ValidationException::withMessages([
                'payments' => 'Minimal satu metode pembayaran wajib disertakan.',
            ]);
        }

        return DB::transaction(function () use (
            $transaction,
            $newPayments,
            $trimmedReason,
            $actor,
            $source,
            $supervisor,
            $supervisorAuthPayload,
            $device,
            $forceAcceptOffline,
        ): Transaction {
            $tx = Transaction::with(['payments.paymentMethod', 'shift', 'outlet.business'])
                ->where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($tx->business_id !== $actor->business_id) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaksi tidak berada dalam lingkup bisnis Anda.',
                ]);
            }

            if ($device !== null && $tx->outlet_id !== $device->outlet_id) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaksi tidak berada pada outlet perangkat ini.',
                ]);
            }

            $statusVal = $tx->status instanceof \BackedEnum ? (string) $tx->status->value : (string) $tx->status;
            if (! in_array($statusVal, [TransactionStatus::Completed->value, 'paid'], true)) {
                throw ValidationException::withMessages([
                    'transaction' => 'Hanya transaksi selesai yang dapat dikoreksi metode pembayarannya.',
                ]);
            }

            $activeReturnNumber = SalesReturn::query()
                ->where('business_id', $tx->business_id)
                ->where('transaction_id', $tx->id)
                ->whereIn('status', [SalesReturnStatus::PendingApproval->value, SalesReturnStatus::Approved->value])
                ->value('return_number');

            if ($activeReturnNumber) {
                throw ValidationException::withMessages([
                    'transaction' => "Metode pembayaran tidak dapat diubah karena transaksi memiliki retur aktif ({$activeReturnNumber}).",
                ]);
            }

            $shiftStatus = $tx->shift
                ? ($tx->shift->status instanceof \BackedEnum ? (string) $tx->shift->status->value : (string) $tx->shift->status)
                : 'none';

            $anomalies = [];
            if ($source === 'pos' && $shiftStatus === ShiftStatus::Closed->value) {
                if (! $forceAcceptOffline) {
                    throw ValidationException::withMessages([
                        'shift' => 'Shift transaksi ini sudah ditutup. Koreksi metode pembayaran tidak diizinkan dari POS.',
                    ]);
                }
                $anomalies[] = 'shift_already_closed';
            }

            // Authorization checks (allow soft-policy drift force-accept for offline POS sync, never bypass invalid proof/PIN)
            try {
                $this->authorizeCorrection(
                    tx: $tx,
                    actor: $actor,
                    source: $source,
                    supervisor: $supervisor,
                    supervisorAuthPayload: $supervisorAuthPayload,
                    device: $device,
                );
            } catch (ValidationException $e) {
                $errorKeys = array_keys($e->errors());
                $isSoftPolicyDrift = $forceAcceptOffline
                    && $source === 'pos'
                    && $errorKeys !== []
                    && array_diff($errorKeys, ['supervisor', 'authorization']) === [];

                if (! $isSoftPolicyDrift) {
                    throw $e;
                }

                $anomalies[] = 'auth_policy_drift: '.implode('; ', collect($e->errors())->flatten()->all());
            }

            if ($anomalies !== []) {
                $this->auditLogger->log(
                    module: AuditModuleEnum::POS->value,
                    action: 'sync.policy_anomaly',
                    description: "Koreksi metode pembayaran offline transaksi #{$tx->transaction_number} diterima paksa (Tier-1 Force-Accept).",
                    subject: $tx,
                    causer: $supervisor ?? $actor,
                    businessId: (string) $tx->business_id,
                    outletId: (string) $tx->outlet_id,
                    properties: [
                        'operation_type' => 'transaction.payment_update',
                        'transaction_id' => $tx->id,
                        'anomalies' => $anomalies,
                        'actor_id' => $actor->id,
                        'supervisor_id' => $supervisor?->id,
                    ],
                );
            }

            // Load and validate referenced payment methods in 1 query
            $existingMethodIds = $tx->payments->pluck('payment_method_id')->filter()->unique()->values()->all();
            $requestedMethodIds = collect($newPayments)
                ->pluck('payment_method_id')
                ->filter()
                ->map(static fn ($id) => (string) $id)
                ->unique()
                ->values()
                ->all();

            $methods = PaymentMethod::query()
                ->where('business_id', $tx->business_id)
                ->whereIn('id', $requestedMethodIds)
                ->where(function ($query) use ($tx, $existingMethodIds): void {
                    $query->activeForOutlet($tx->outlet_id);
                    if (! empty($existingMethodIds)) {
                        $query->orWhereIn('id', $existingMethodIds);
                    }
                })
                ->get()
                ->keyBy('id');

            $expectedTotal = round((float) ($tx->total_paid > 0 ? $tx->total_paid : $tx->total), 4);
            $normalizedRows = [];
            $newNetSum = 0.0;
            $newCashNet = 0.0;

            foreach ($newPayments as $index => $row) {
                $methodId = isset($row['payment_method_id']) ? (string) $row['payment_method_id'] : '';
                /** @var PaymentMethod|null $method */
                $method = $methods->get($methodId);

                if (! $method) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.payment_method_id" => 'Metode pembayaran tidak valid atau tidak aktif pada outlet ini.',
                    ]);
                }

                $amount = round((float) ($row['amount'] ?? 0), 4);
                $changeAmount = round(max(0.0, (float) ($row['change_amount'] ?? 0)), 4);

                if ($amount <= 0) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.amount" => 'Nominal pembayaran harus lebih besar dari 0.',
                    ]);
                }

                $isCash = $this->isCashMethod($method);
                if (! $isCash && $changeAmount > 0.0001) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.change_amount" => "Metode pembayaran {$method->name} tidak mendukung uang kembalian.",
                    ]);
                }

                $refPolicy = $method->reference_policy instanceof PaymentReferencePolicy
                    ? $method->reference_policy->value
                    : (string) ($method->reference_policy ?? 'optional');

                $reference = isset($row['payment_reference']) ? trim((string) $row['payment_reference']) : '';
                if ($refPolicy === PaymentReferencePolicy::MANDATORY->value && $reference === '') {
                    throw ValidationException::withMessages([
                        "payments.{$index}.payment_reference" => "Nomor referensi wajib diisi untuk metode {$method->name}.",
                    ]);
                }

                if ($refPolicy === PaymentReferencePolicy::HIDDEN->value) {
                    $reference = '';
                }

                $netAmount = max(0.0, round($amount - $changeAmount, 4));
                $newNetSum += $netAmount;
                if ($isCash) {
                    $newCashNet += $netAmount;
                }

                $normalizedRows[] = [
                    'method' => $method,
                    'payment_method_id' => $method->id,
                    'amount' => $amount,
                    'change_amount' => $changeAmount,
                    'payment_reference' => $reference !== '' ? $reference : null,
                    'paid_at' => ! empty($row['paid_at']) ? Carbon::parse((string) $row['paid_at']) : null,
                    'notes' => isset($row['notes']) && trim((string) $row['notes']) !== '' ? trim((string) $row['notes']) : null,
                ];
            }

            if (abs(round($newNetSum, 4) - $expectedTotal) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'Total pembayaran bersih (Rp '.number_format($newNetSum, 0, ',', '.').') harus sama dengan total transaksi (Rp '.number_format($expectedTotal, 0, ',', '.').').',
                ]);
            }

            // Guard Cash <-> Non-Cash changes on closed shift (Backoffice)
            $oldCashNet = 0.0;
            $oldSnapshot = [];
            $earliestPaidAt = null;

            foreach ($tx->payments as $oldPayment) {
                $oldAmount = (float) $oldPayment->amount;
                $oldChange = (float) ($oldPayment->change_amount ?? 0);
                $oldNet = max(0.0, round($oldAmount - $oldChange, 4));
                if ($this->isCashMethod($oldPayment->paymentMethod)) {
                    $oldCashNet += $oldNet;
                }

                if ($oldPayment->payment_date && ($earliestPaidAt === null || $oldPayment->payment_date->lt($earliestPaidAt))) {
                    $earliestPaidAt = $oldPayment->payment_date;
                }

                $oldSnapshot[] = [
                    'payment_method_id' => $oldPayment->payment_method_id,
                    'payment_method_name' => $oldPayment->paymentMethod?->name ?? 'Tunai',
                    'payment_method_type' => strtolower((string) ($oldPayment->paymentMethod?->type ?? 'cash')),
                    'amount' => $oldAmount,
                    'change_amount' => $oldChange,
                    'net_amount' => $oldNet,
                    'payment_reference' => $oldPayment->payment_reference,
                ];
            }

            if ($source === 'backoffice' && $shiftStatus === ShiftStatus::Closed->value && abs($oldCashNet - $newCashNet) > 0.0001) {
                throw ValidationException::withMessages([
                    'payments' => 'Perubahan antara Tunai dan Non-Tunai tidak diizinkan setelah shift ditutup demi menjaga rekonsiliasi uang fisik dan setoran kas.',
                ]);
            }

            // Replace transaction_payments while preserving PostgreSQL co-partitioned transaction_date FK
            $deleteQuery = TransactionPayment::query()->where('transaction_id', $tx->id);
            if ($tx->transaction_date !== null) {
                $deleteQuery->where('transaction_date', $tx->transaction_date);
            }
            $deleteQuery->delete();

            $newSnapshot = [];
            foreach ($normalizedRows as $row) {
                /** @var PaymentMethod $method */
                $method = $row['method'];
                $paymentDate = $row['paid_at'] ?? $earliestPaidAt ?? $tx->transaction_date ?? now();

                TransactionPayment::create([
                    'transaction_id' => $tx->id,
                    'transaction_date' => $tx->transaction_date ?? $tx->created_at ?? now(),
                    'payment_method_id' => $row['payment_method_id'],
                    'amount' => $row['amount'],
                    'change_amount' => $row['change_amount'],
                    'payment_reference' => $row['payment_reference'],
                    'payment_date' => $paymentDate,
                    'notes' => $row['notes'],
                    'created_by' => $actor->id,
                ]);

                $newSnapshot[] = [
                    'payment_method_id' => $method->id,
                    'payment_method_name' => $method->name,
                    'payment_method_type' => strtolower((string) $method->type),
                    'amount' => $row['amount'],
                    'change_amount' => $row['change_amount'],
                    'net_amount' => max(0.0, round($row['amount'] - $row['change_amount'], 4)),
                    'payment_reference' => $row['payment_reference'],
                ];
            }

            // Touch parent Transaction so TransactionObserver invalidates DashboardService caches
            $tx->updated_by = $actor->id;
            $tx->updated_at = now();
            $tx->save();

            if ($source === 'backoffice') {
                $this->nudgeQueue->queueSignal((string) $tx->outlet_id, 'shift');
            }

            $oldSummary = collect($oldSnapshot)->pluck('payment_method_name')->implode(', ');
            $newSummary = collect($newSnapshot)->pluck('payment_method_name')->implode(', ');

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'transaction.payment_corrected',
                description: "Koreksi metode pembayaran transaksi #{$tx->transaction_number} ({$oldSummary} → {$newSummary}). Alasan: {$trimmedReason}",
                subject: $tx,
                causer: $actor,
                businessId: (string) $tx->business_id,
                outletId: (string) $tx->outlet_id,
                properties: [
                    'old' => ['payments' => $oldSnapshot],
                    'new' => ['payments' => $newSnapshot],
                    'metadata' => [
                        'reason' => $trimmedReason,
                        'source' => $source,
                        'shift_id' => $tx->shift_id,
                        'shift_status' => $shiftStatus,
                        'old_cash_net' => round($oldCashNet, 4),
                        'new_cash_net' => round($newCashNet, 4),
                        'supervisor_id' => $supervisor?->id,
                        'supervisor_name' => $supervisor?->name,
                    ],
                ],
            );

            return $tx->fresh(['payments.paymentMethod', 'shift', 'creator:id,name']);
        });
    }

    /**
     * Evaluate whether a payment method counts toward physical cash drawer reconciliation.
     */
    public function isCashMethod(?PaymentMethod $method): bool
    {
        if ($method === null) {
            return true;
        }

        $type = strtolower((string) $method->type);
        $name = strtolower((string) $method->name);

        return $type === 'cash' || str_contains($name, 'tunai');
    }

    /**
     * Check whether the outlet has Supervisor PIN guard active.
     */
    public function isSupervisorPinEnabledForTransaction(Transaction $tx): bool
    {
        $outlet = $tx->outlet;
        if (! $outlet || ! $outlet->business?->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)) {
            return false;
        }

        $raw = $outlet->settings()
            ->where('category', 'pos')
            ->where('key', 'enable_supervisor_pin')
            ->value('value');

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<string, mixed>|null  $supervisorAuthPayload
     *
     * @throws ValidationException
     */
    private function authorizeCorrection(
        Transaction $tx,
        User $actor,
        string $source,
        ?User $supervisor,
        ?array $supervisorAuthPayload,
        ?OutletDevice $device,
    ): void {
        if ($source === 'backoffice') {
            $allowed = $actor->is_root_user
                || $this->supervisorAuthService->userHasPermission($actor, PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value, (string) $tx->business_id)
                || $this->supervisorAuthService->userHasPermission($actor, PermissionEnum::TRANSACTION_VOID->value, (string) $tx->business_id);

            if (! $allowed) {
                throw ValidationException::withMessages([
                    'authorization' => 'Anda tidak memiliki izin untuk mengoreksi metode pembayaran transaksi.',
                ]);
            }

            return;
        }

        // POS source
        if ($this->isSupervisorPinEnabledForTransaction($tx) && ! $actor->is_root_user) {
            if ($device === null) {
                throw ValidationException::withMessages([
                    'supervisor' => 'Otorisasi perangkat diperlukan untuk verifikasi PIN supervisor.',
                ]);
            }

            $this->supervisorAuthService->verifySupervisorAuthorization(
                device: $device,
                supervisor: $supervisor,
                action: 'transaction.payment_update',
                entityId: (string) $tx->id,
                authPayload: $supervisorAuthPayload ?? [],
                excludeActorId: $tx->created_by ? (string) $tx->created_by : null,
                allowOwnerBypass: true,
            );

            return;
        }

        // When enable_supervisor_pin is off, cashiers with transaction.create may correct on open shift (audit only).
        if (! $this->supervisorAuthService->userHasPermission($actor, PermissionEnum::TRANSACTION_CREATE->value, (string) $tx->business_id)) {
            throw ValidationException::withMessages([
                'authorization' => 'Kasir tidak memiliki izin transaksi untuk mengoreksi metode pembayaran.',
            ]);
        }
    }
}
