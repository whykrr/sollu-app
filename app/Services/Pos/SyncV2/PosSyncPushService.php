<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\ShiftStatus;
use App\Enums\TransactionStatus;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockConversion;
use App\Models\OutletDevice;
use App\Models\Pos\PosSyncIdempotencyKey;
use App\Models\Pos\PosSyncLog;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Sales\Transaction;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use App\Services\App\Draft\DocumentDraftService;
use App\Services\App\Transaction\TransactionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class PosSyncPushService
{
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly ActivityLoggerInterface $auditLogger,
        private readonly PosStockAdjustmentService $posStockAdjustmentService,
        private readonly PosStockConversionService $posStockConversionService,
    ) {}

    /**
     * Process an ordered batch of offline POS operations with per-item isolation,
     * O(1) idempotency checks, and authoritative post-mutation inventory balances.
     *
     * @param  array<int, array<string, mixed>>  $operations
     * @return array<string, mixed>
     */
    public function processBatch(
        OutletDevice $device,
        array $operations,
        ?string $batchId = null,
        ?string $appVersion = null
    ): array {
        $startedAt = microtime(true);
        $outlet = $device->outlet;
        $outletId = $outlet->id;
        $businessId = $outlet->business_id;

        $keys = collect($operations)->pluck('idempotency_key')->unique()->values()->all();
        $existingKeys = PosSyncIdempotencyKey::where('outlet_id', $outletId)
            ->whereIn('idempotency_key', $keys)
            ->get()
            ->keyBy('idempotency_key');

        $results = [];
        $affectedInventoryItemIds = [];
        $appliedCount = 0;
        $duplicateCount = 0;
        $failedCount = 0;
        $errors = [];

        foreach ($operations as $op) {
            $idempotencyKey = (string) $op['idempotency_key'];
            $type = (string) $op['type'];
            $entityId = (string) $op['entity_id'];
            $occurredAt = Carbon::parse((string) $op['occurred_at']);
            $payload = (array) ($op['payload'] ?? []);

            // 1. O(1) Idempotency short-circuit
            if ($existingKeys->has($idempotencyKey)) {
                $existingRecord = $existingKeys->get($idempotencyKey);
                $duplicateCount++;
                $results[] = [
                    'idempotency_key' => $idempotencyKey,
                    'type' => $type,
                    'entity_id' => $existingRecord->entity_id ?? $entityId,
                    'status' => 'duplicate',
                    'error_code' => null,
                    'error_message' => null,
                ];

                continue;
            }

            // 2. Per-operation isolated DB transaction (1 bad item never poisons the batch)
            try {
                $opOutcome = DB::transaction(function () use ($device, $outletId, $idempotencyKey, $type, $entityId, $occurredAt, $payload) {
                    $outcome = match ($type) {
                        'shift.open' => $this->applyShiftOpen($device, $entityId, $occurredAt, $payload),
                        'shift.close' => $this->applyShiftClose($device, $entityId, $occurredAt, $payload),
                        'shift.cash_log' => $this->applyShiftCashLog($device, $entityId, $occurredAt, $payload),
                        'shift.cash_log.update' => $this->applyShiftCashLogUpdate($device, $entityId, $occurredAt, $payload),
                        'shift.cash_log.delete' => $this->applyShiftCashLogDelete($device, $entityId),
                        'transaction.create' => $this->applyTransactionCreate($device, $entityId, $occurredAt, $payload),
                        'transaction.void' => $this->applyTransactionVoid($device, $entityId, $occurredAt, $payload),
                        'stock_adjustment.create' => $this->applyStockAdjustmentCreate($device, $entityId, $occurredAt, $payload),
                        'stock_adjustment.update' => $this->applyStockAdjustmentUpdate($device, $entityId, $occurredAt, $payload),
                        'stock_adjustment.delete' => $this->applyStockAdjustmentDelete($device, $entityId, $occurredAt, $payload),
                        'stock_conversion.create' => $this->applyStockConversionCreate($device, $entityId, $occurredAt, $payload),
                        'stock_conversion.update' => $this->applyStockConversionUpdate($device, $entityId, $occurredAt, $payload),
                        'stock_conversion.delete' => $this->applyStockConversionDelete($device, $entityId, $occurredAt, $payload),
                        'document_draft.upsert' => $this->applyDocumentDraftUpsert($device, $entityId, $payload),
                        'document_draft.delete' => $this->applyDocumentDraftDelete($device, $entityId, $payload),
                        default => throw new InvalidArgumentException("Unsupported sync operation type: {$type}"),
                    };

                    PosSyncIdempotencyKey::firstOrCreate(
                        [
                            'outlet_id' => $outletId,
                            'idempotency_key' => $idempotencyKey,
                        ],
                        [
                            'device_id' => $device->id,
                            'operation_type' => $type,
                            'entity_id' => $outcome['entity_id'],
                            'status' => 'applied',
                            'response_snapshot' => [
                                'status' => $outcome['status'],
                                'entity_id' => $outcome['entity_id'],
                            ],
                        ]
                    );

                    return $outcome;
                });

                if ($opOutcome['status'] === 'duplicate') {
                    $duplicateCount++;
                } else {
                    $appliedCount++;
                }

                if (! empty($opOutcome['inventory_item_ids'])) {
                    $affectedInventoryItemIds = array_merge(
                        $affectedInventoryItemIds,
                        $opOutcome['inventory_item_ids']
                    );
                }

                $existingKeys->put($idempotencyKey, new PosSyncIdempotencyKey([
                    'idempotency_key' => $idempotencyKey,
                    'entity_id' => $opOutcome['entity_id'],
                ]));

                $results[] = array_filter([
                    'idempotency_key' => $idempotencyKey,
                    'type' => $type,
                    'entity_id' => $opOutcome['entity_id'],
                    'status' => $opOutcome['status'],
                    'error_code' => null,
                    'error_message' => null,
                    'adjustment_number' => $opOutcome['adjustment_number'] ?? null,
                    'adjustment_status' => $opOutcome['adjustment_status'] ?? null,
                    'conversion_number' => $opOutcome['conversion_number'] ?? null,
                    'conversion_status' => $opOutcome['conversion_status'] ?? null,
                ], static fn ($v, $k) => $v !== null || in_array($k, ['error_code', 'error_message'], true), ARRAY_FILTER_USE_BOTH);
            } catch (Throwable $e) {
                $failedCount++;
                $errorCode = $e instanceof InvalidArgumentException ? 'VALIDATION_ERROR' : 'PROCESSING_ERROR';
                $errorMessage = mb_substr($e->getMessage(), 0, 500);

                $errors[] = [
                    'idempotency_key' => $idempotencyKey,
                    'type' => $type,
                    'entity_id' => $entityId,
                    'error_code' => $errorCode,
                    'error_message' => $errorMessage,
                ];

                $results[] = [
                    'idempotency_key' => $idempotencyKey,
                    'type' => $type,
                    'entity_id' => $entityId,
                    'status' => 'rejected',
                    'error_code' => $errorCode,
                    'error_message' => $errorMessage,
                ];
            }
        }

        // 3. Authoritative post-mutation inventory balances for affected items (1 query)
        $affectedInventoryItemIds = array_values(array_unique(array_filter($affectedInventoryItemIds)));
        $updatedBalances = [];
        $anomalyCount = 0;

        if (! empty($affectedInventoryItemIds)) {
            $balances = InventoryBalance::where('outlet_id', $outletId)
                ->whereIn('inventory_item_id', $affectedInventoryItemIds)
                ->select(['inventory_item_id', 'current_stock', 'updated_at'])
                ->get();

            foreach ($balances as $balance) {
                $stock = (float) $balance->current_stock;
                if ($stock < 0) {
                    $anomalyCount++;
                }
                $updatedBalances[] = [
                    'inventory_item_id' => $balance->inventory_item_id,
                    'current_stock' => $stock,
                    'updated_at' => $balance->updated_at?->toIso8601String(),
                ];
            }
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        // 4. Lightweight observability log: persist only on failures, partial failures, or negative stock anomalies
        if ($failedCount > 0 || $anomalyCount > 0) {
            $logStatus = $failedCount === count($operations)
                ? 'failed'
                : ($failedCount > 0 ? 'partial' : 'anomaly');

            PosSyncLog::create([
                'business_id' => $businessId,
                'outlet_id' => $outletId,
                'device_id' => $device->id,
                'batch_id' => $batchId,
                'direction' => 'push',
                'status' => $logStatus,
                'total_ops' => count($operations),
                'applied_ops' => $appliedCount + $duplicateCount,
                'failed_ops' => $failedCount,
                'anomaly_count' => $anomalyCount,
                'duration_ms' => $durationMs,
                'error_summary' => ! empty($errors) ? $errors : null,
                'app_version' => $appVersion ?? $device->app_version,
            ]);
        }

        return [
            'batch_id' => $batchId,
            'server_time' => now()->toIso8601String(),
            'summary' => [
                'total' => count($operations),
                'applied' => $appliedCount,
                'duplicate' => $duplicateCount,
                'rejected' => $failedCount,
                'anomalies' => $anomalyCount,
                'duration_ms' => $durationMs,
            ],
            'results' => $results,
            'updated_inventory_balances' => $updatedBalances,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyShiftOpen(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $shiftId = ! empty($payload['shift_id']) && Str::isUuid((string) $payload['shift_id'])
            ? (string) $payload['shift_id']
            : $entityId;

        $openedAt = ! empty($payload['opened_at']) ? Carbon::parse((string) $payload['opened_at']) : $occurredAt;
        $openingCash = (float) ($payload['opening_cash'] ?? 0);
        $expectedOpeningCash = array_key_exists('expected_opening_cash', $payload) && $payload['expected_opening_cash'] !== null
            ? (float) $payload['expected_opening_cash']
            : null;
        $openingDiscrepancy = $expectedOpeningCash !== null
            ? round($openingCash - $expectedOpeningCash, 4)
            : 0.0;

        $shift = Shift::where('outlet_id', $device->outlet_id)->where('id', $shiftId)->first();
        if ($shift) {
            if ($shift->outlet_device_id === null) {
                $shift->update(['outlet_device_id' => $device->id]);
            }

            return ['status' => 'duplicate', 'entity_id' => $shift->id, 'inventory_item_ids' => []];
        }

        $userId = $this->resolveUserId($device, $payload['user_id'] ?? null);

        $shift = new Shift;
        $shift->id = $shiftId;
        $shift->created_at = $openedAt;
        $shift->fill([
            'outlet_id' => $device->outlet_id,
            'outlet_device_id' => $device->id,
            'user_id' => $userId,
            'previous_shift_id' => $payload['previous_shift_id'] ?? null,
            'shift_number' => $payload['shift_number'] ?? ('SH-'.$openedAt->format('YmdHis')),
            'opening_cash' => $openingCash,
            'expected_opening_cash' => $expectedOpeningCash,
            'opening_discrepancy' => $openingDiscrepancy,
            'opening_note' => $payload['opening_note'] ?? null,
            'status' => 'open',
        ]);
        $shift->save();

        $this->auditLogger->log(
            module: AuditModuleEnum::POS->value,
            action: 'shift.opened',
            description: 'Buka shift kasir dengan modal awal Rp '.number_format($openingCash, 0, ',', '.'),
            subject: $shift,
            causer: $shift->user,
            businessId: $device->outlet->business_id,
            outletId: $device->outlet_id,
            properties: [
                'shift_number' => $shift->shift_number,
                'opening_cash' => $openingCash,
                'outlet_device_id' => $device->id,
                'device_name' => $device->device_name,
            ]
        );

        return ['status' => 'applied', 'entity_id' => $shift->id, 'inventory_item_ids' => []];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyShiftClose(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $shiftId = ! empty($payload['shift_id']) && Str::isUuid((string) $payload['shift_id'])
            ? (string) $payload['shift_id']
            : $entityId;

        $shift = Shift::where('outlet_id', $device->outlet_id)->where('id', $shiftId)->first();

        if (! $shift) {
            // Auto-create shift if closed offline before open arrived
            $openedAt = ! empty($payload['opened_at']) ? Carbon::parse((string) $payload['opened_at']) : $occurredAt;
            $openingCash = (float) ($payload['opening_cash'] ?? 0);
            $shift = new Shift;
            $shift->id = $shiftId;
            $shift->created_at = $openedAt;
            $shift->fill([
                'outlet_id' => $device->outlet_id,
                'outlet_device_id' => $device->id,
                'user_id' => $this->resolveUserId($device, $payload['user_id'] ?? null),
                'previous_shift_id' => $payload['previous_shift_id'] ?? null,
                'shift_number' => $payload['shift_number'] ?? ('SH-'.$openedAt->format('YmdHis')),
                'opening_cash' => $openingCash,
                'status' => 'open',
            ]);
            $shift->save();
        } elseif ($shift->status === 'closed' || $shift->status === ShiftStatus::Closed) {
            return ['status' => 'duplicate', 'entity_id' => $shift->id, 'inventory_item_ids' => []];
        }

        $closingCash = (float) ($payload['closing_cash'] ?? $payload['actual_cash'] ?? 0);
        $retainedCash = min($closingCash, max(0.0, (float) ($payload['retained_cash'] ?? 0)));
        $depositedCash = array_key_exists('deposited_cash', $payload) && $payload['deposited_cash'] !== null
            ? min($closingCash, max(0.0, (float) $payload['deposited_cash']))
            : max(0.0, round($closingCash - $retainedCash, 4));
        $closedBy = $this->resolveUserId($device, $payload['closed_by'] ?? $payload['user_id'] ?? null);

        $shift->update([
            'outlet_device_id' => $shift->outlet_device_id ?? $device->id,
            'closing_cash' => $closingCash,
            'retained_cash' => $retainedCash,
            'deposited_cash' => $depositedCash,
            'expected_cash' => isset($payload['expected_cash']) ? (float) $payload['expected_cash'] : $shift->expected_cash,
            'total_sales' => isset($payload['total_sales']) ? (float) $payload['total_sales'] : $shift->total_sales,
            'closing_note' => $payload['closing_note'] ?? $shift->closing_note,
            'closed_at' => ! empty($payload['closed_at']) ? Carbon::parse((string) $payload['closed_at']) : $occurredAt,
            'closed_by' => $closedBy,
            'status' => 'closed',
        ]);

        return ['status' => 'applied', 'entity_id' => $shift->id, 'inventory_item_ids' => []];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyShiftCashLog(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $logId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $existing = ShiftCashLog::find($logId);
        if ($existing) {
            return ['status' => 'duplicate', 'entity_id' => $existing->id, 'inventory_item_ids' => []];
        }

        $shiftId = (string) ($payload['shift_id'] ?? '');
        $shift = Shift::where('outlet_id', $device->outlet_id)->where('id', $shiftId)->first();
        if (! $shift) {
            throw new InvalidArgumentException("Shift {$shiftId} tidak ditemukan untuk cash log.");
        }

        $log = new ShiftCashLog;
        $log->id = $logId;
        $log->fill([
            'shift_id' => $shift->id,
            'type' => (string) ($payload['type'] ?? 'cash_in'),
            'amount' => (float) ($payload['amount'] ?? 0),
            'description' => $payload['note'] ?? $payload['description'] ?? null,
        ]);
        $log->created_at = ! empty($payload['created_at']) ? Carbon::parse((string) $payload['created_at']) : $occurredAt;
        $log->save();

        return ['status' => 'applied', 'entity_id' => $log->id, 'inventory_item_ids' => []];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyShiftCashLogUpdate(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $logId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $log = ShiftCashLog::where('id', $logId)
            ->whereHas('shift', fn ($q) => $q->where('outlet_id', $device->outlet_id))
            ->first();

        if (! $log) {
            throw new InvalidArgumentException("Cash log {$logId} tidak ditemukan untuk diperbarui.");
        }

        $log->update([
            'type' => (string) ($payload['type'] ?? $log->type->value),
            'amount' => isset($payload['amount']) ? (float) $payload['amount'] : $log->amount,
            'description' => array_key_exists('note', $payload)
                ? $payload['note']
                : (array_key_exists('description', $payload) ? $payload['description'] : $log->description),
        ]);

        return ['status' => 'applied', 'entity_id' => $log->id, 'inventory_item_ids' => []];
    }

    /**
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyShiftCashLogDelete(OutletDevice $device, string $entityId): array
    {
        $log = ShiftCashLog::where('id', $entityId)
            ->whereHas('shift', fn ($q) => $q->where('outlet_id', $device->outlet_id))
            ->first();

        if (! $log) {
            return ['status' => 'duplicate', 'entity_id' => $entityId, 'inventory_item_ids' => []];
        }

        CashTransaction::where('shift_cash_log_id', $log->id)->update(['shift_cash_log_id' => null]);
        $log->delete();

        return ['status' => 'applied', 'entity_id' => $entityId, 'inventory_item_ids' => []];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyTransactionCreate(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $txData = $payload;
        $txData['offline_id'] = $payload['offline_id'] ?? $entityId;
        $txData['is_offline'] = true;
        $txData['occurred_at'] = $payload['occurred_at'] ?? $occurredAt->toIso8601String();

        $alreadyExists = Transaction::where('outlet_id', $device->outlet_id)
            ->where(function ($q) use ($txData) {
                $q->where('id', $txData['offline_id']);
                if (! empty($txData['transaction_number'])) {
                    $q->orWhere('transaction_number', $txData['transaction_number']);
                }
            })
            ->exists();

        $transaction = $this->transactionService->syncOfflineTransaction($txData, $device);
        $transaction->loadMissing('items');

        $inventoryItemIds = $transaction->items
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'status' => $alreadyExists ? 'duplicate' : 'applied',
            'entity_id' => $transaction->id,
            'inventory_item_ids' => $inventoryItemIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyTransactionVoid(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $txId = (string) ($payload['transaction_id'] ?? $entityId);
        $transaction = Transaction::with('items')
            ->where('outlet_id', $device->outlet_id)
            ->where('id', $txId)
            ->first();

        if (! $transaction) {
            throw new InvalidArgumentException("Transaksi {$txId} tidak ditemukan untuk void.");
        }

        if ($transaction->status === TransactionStatus::Void || ! empty($transaction->voided_at)) {
            return [
                'status' => 'duplicate',
                'entity_id' => $transaction->id,
                'inventory_item_ids' => $transaction->items->pluck('inventory_item_id')->filter()->unique()->values()->all(),
            ];
        }

        $userId = $this->resolveUserId($device, $payload['user_id'] ?? $payload['cashier_id'] ?? null);
        $user = User::findOrFail($userId);

        $supervisor = ! empty($payload['supervisor_id']) && Str::isUuid((string) $payload['supervisor_id'])
            ? User::find($payload['supervisor_id'])
            : null;

        $voided = $this->transactionService->voidTransaction(
            transaction: $transaction,
            user: $user,
            reason: (string) ($payload['reason'] ?? 'Void POS Offline'),
            notes: $payload['notes'] ?? null,
            supervisor: $supervisor,
            supervisorPin: $payload['supervisor_pin'] ?? null,
        );

        $inventoryItemIds = $voided->items
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'status' => 'applied',
            'entity_id' => $voided->id,
            'inventory_item_ids' => $inventoryItemIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>, adjustment_number?: string, adjustment_status?: string}
     */
    private function applyStockAdjustmentCreate(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $adjustmentId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $existing = StockAdjustment::with('items')
            ->where('outlet_id', $device->outlet_id)
            ->where('id', $adjustmentId)
            ->first();

        if ($existing) {
            return [
                'status' => 'duplicate',
                'entity_id' => $existing->id,
                'adjustment_number' => $existing->adjustment_number,
                'adjustment_status' => $existing->status instanceof \BackedEnum ? (string) $existing->status->value : (string) $existing->status,
                'inventory_item_ids' => $existing->items->pluck('inventory_item_id')->filter()->unique()->values()->all(),
            ];
        }

        $actorId = $this->resolveUserId($device, $payload['actor_id'] ?? $payload['user_id'] ?? null);

        $res = $this->posStockAdjustmentService->createForDevice($device, [
            'id' => $adjustmentId,
            'draft_id' => $payload['draft_id'] ?? null,
            'actor_id' => $actorId,
            'occurred_at' => $payload['occurred_at'] ?? $occurredAt->toIso8601String(),
            'notes' => $payload['notes'] ?? null,
            'is_draft' => (bool) ($payload['is_draft'] ?? false),
            'items' => $payload['items'] ?? [],
        ]);

        $adj = $res['adjustment'];
        $itemIds = collect($adj['items'] ?? [])
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'status' => 'applied',
            'entity_id' => (string) $adj['id'],
            'adjustment_number' => (string) $adj['adjustment_number'],
            'adjustment_status' => (string) $adj['status'],
            'inventory_item_ids' => $itemIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>, adjustment_number?: string, adjustment_status?: string}
     */
    private function applyStockAdjustmentUpdate(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $adjustmentId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;
        $actorId = $this->resolveUserId($device, $payload['actor_id'] ?? $payload['user_id'] ?? null);

        $res = $this->posStockAdjustmentService->updateForDevice($device, $adjustmentId, [
            'actor_id' => $actorId,
            'notes' => $payload['notes'] ?? null,
            'is_draft' => (bool) ($payload['is_draft'] ?? false),
            'items' => $payload['items'] ?? [],
        ]);

        $adj = $res['adjustment'];
        $itemIds = collect($adj['items'] ?? [])
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'status' => 'applied',
            'entity_id' => (string) $adj['id'],
            'adjustment_number' => (string) $adj['adjustment_number'],
            'adjustment_status' => (string) $adj['status'],
            'inventory_item_ids' => $itemIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyStockAdjustmentDelete(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $adjustmentId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $exists = StockAdjustment::where('outlet_id', $device->outlet_id)
            ->where('id', $adjustmentId)
            ->exists();

        if (! $exists) {
            return [
                'status' => 'duplicate',
                'entity_id' => $adjustmentId,
                'inventory_item_ids' => [],
            ];
        }

        $actorId = $this->resolveUserId($device, $payload['actor_id'] ?? $payload['user_id'] ?? null);
        $this->posStockAdjustmentService->deleteForDevice($device, $adjustmentId, $actorId);

        return [
            'status' => 'applied',
            'entity_id' => $adjustmentId,
            'inventory_item_ids' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>, conversion_number?: string, conversion_status?: string}
     */
    private function applyStockConversionCreate(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $conversionId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $toOutletId = ! empty($payload['to_outlet_id']) ? (string) $payload['to_outlet_id'] : $device->outlet_id;
        if ($toOutletId !== $device->outlet_id) {
            throw new InvalidArgumentException('Konversi stok lintas outlet tidak dapat disinkronkan melalui antrean offline.');
        }

        $existing = StockConversion::with(['items', 'lines'])
            ->where('from_outlet_id', $device->outlet_id)
            ->where('id', $conversionId)
            ->first();

        if ($existing) {
            $itemIds = $existing->items
                ->flatMap(fn ($i) => [$i->source_inventory_item_id, $i->target_inventory_item_id])
                ->merge($existing->lines->pluck('inventory_item_id'))
                ->filter()
                ->unique()
                ->values()
                ->all();

            return [
                'status' => 'duplicate',
                'entity_id' => $existing->id,
                'conversion_number' => $existing->conversion_number,
                'conversion_status' => $existing->status instanceof \BackedEnum ? (string) $existing->status->value : (string) $existing->status,
                'inventory_item_ids' => $itemIds,
            ];
        }

        $actorId = $this->resolveUserId($device, $payload['actor_id'] ?? $payload['user_id'] ?? null);

        $res = $this->posStockConversionService->createForDevice($device, [
            'id' => $conversionId,
            'draft_id' => $payload['draft_id'] ?? null,
            'actor_id' => $actorId,
            'to_outlet_id' => $device->outlet_id,
            'conversion_type' => $payload['conversion_type'] ?? 'one_to_one',
            'allocation_method' => $payload['allocation_method'] ?? null,
            'template_id' => $payload['template_id'] ?? null,
            'save_as_template' => (bool) ($payload['save_as_template'] ?? false),
            'template_name' => $payload['template_name'] ?? null,
            'occurred_at' => $payload['occurred_at'] ?? $occurredAt->toIso8601String(),
            'notes' => $payload['notes'] ?? null,
            'is_draft' => (bool) ($payload['is_draft'] ?? false),
            'items' => $payload['items'] ?? [],
            'sources' => $payload['sources'] ?? [],
            'targets' => $payload['targets'] ?? [],
        ]);

        $conv = $res['conversion'];
        $itemIds = collect($conv['items'] ?? [])
            ->flatMap(fn ($i) => [$i['source_inventory_item_id'] ?? null, $i['target_inventory_item_id'] ?? null])
            ->merge(collect($conv['lines'] ?? [])->pluck('inventory_item_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'status' => 'applied',
            'entity_id' => (string) $conv['id'],
            'conversion_number' => (string) $conv['conversion_number'],
            'conversion_status' => (string) $conv['status'],
            'inventory_item_ids' => $itemIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>, conversion_number?: string, conversion_status?: string}
     */
    private function applyStockConversionUpdate(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $conversionId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $toOutletId = ! empty($payload['to_outlet_id']) ? (string) $payload['to_outlet_id'] : $device->outlet_id;
        if ($toOutletId !== $device->outlet_id) {
            throw new InvalidArgumentException('Konversi stok lintas outlet tidak dapat disinkronkan melalui antrean offline.');
        }

        $actorId = $this->resolveUserId($device, $payload['actor_id'] ?? $payload['user_id'] ?? null);

        $res = $this->posStockConversionService->updateForDevice($device, $conversionId, [
            'actor_id' => $actorId,
            'to_outlet_id' => $device->outlet_id,
            'conversion_type' => $payload['conversion_type'] ?? 'one_to_one',
            'allocation_method' => $payload['allocation_method'] ?? null,
            'template_id' => $payload['template_id'] ?? null,
            'save_as_template' => (bool) ($payload['save_as_template'] ?? false),
            'template_name' => $payload['template_name'] ?? null,
            'notes' => $payload['notes'] ?? null,
            'is_draft' => (bool) ($payload['is_draft'] ?? false),
            'items' => $payload['items'] ?? [],
            'sources' => $payload['sources'] ?? [],
            'targets' => $payload['targets'] ?? [],
        ]);

        $conv = $res['conversion'];
        $itemIds = collect($conv['items'] ?? [])
            ->flatMap(fn ($i) => [$i['source_inventory_item_id'] ?? null, $i['target_inventory_item_id'] ?? null])
            ->merge(collect($conv['lines'] ?? [])->pluck('inventory_item_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'status' => 'applied',
            'entity_id' => (string) $conv['id'],
            'conversion_number' => (string) $conv['conversion_number'],
            'conversion_status' => (string) $conv['status'],
            'inventory_item_ids' => $itemIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyStockConversionDelete(OutletDevice $device, string $entityId, Carbon $occurredAt, array $payload): array
    {
        $conversionId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $exists = StockConversion::where('from_outlet_id', $device->outlet_id)
            ->where('id', $conversionId)
            ->exists();

        if (! $exists) {
            return [
                'status' => 'duplicate',
                'entity_id' => $conversionId,
                'inventory_item_ids' => [],
            ];
        }

        $actorId = $this->resolveUserId($device, $payload['actor_id'] ?? $payload['user_id'] ?? null);
        $this->posStockConversionService->deleteForDevice($device, $conversionId, $actorId);

        return [
            'status' => 'applied',
            'entity_id' => $conversionId,
            'inventory_item_ids' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyDocumentDraftUpsert(OutletDevice $device, string $entityId, array $payload): array
    {
        $draftId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $actorId = $this->resolveUserId($device, $payload['actor_id'] ?? $payload['user_id'] ?? null);
        $payload['actor_id'] = $actorId;

        $res = app(DocumentDraftService::class)->upsertFromPos($device, $draftId, $payload);

        return [
            'status' => 'applied',
            'entity_id' => (string) ($res['draft']['id'] ?? $draftId),
            'inventory_item_ids' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, entity_id: string, inventory_item_ids: array<int, string>}
     */
    private function applyDocumentDraftDelete(OutletDevice $device, string $entityId, array $payload): array
    {
        $draftId = ! empty($payload['id']) && Str::isUuid((string) $payload['id'])
            ? (string) $payload['id']
            : $entityId;

        $res = app(DocumentDraftService::class)->deleteFromPos($device, $draftId, $payload);

        return [
            'status' => ($res['deleted'] ?? false) ? 'applied' : 'duplicate',
            'entity_id' => $draftId,
            'inventory_item_ids' => [],
        ];
    }

    private function resolveUserId(OutletDevice $device, mixed $candidate): string
    {
        if (is_string($candidate) && Str::isUuid($candidate) && User::where('id', $candidate)->exists()) {
            return $candidate;
        }

        $fallback = $device->outlet->business->users()->where('is_root_user', true)->value('id')
            ?? $device->outlet->users()->value('id')
            ?? User::value('id');

        if (! $fallback) {
            throw new InvalidArgumentException('Tidak dapat mengidentifikasi user penanggung jawab.');
        }

        return (string) $fallback;
    }
}
