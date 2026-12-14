<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\AuditModuleEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Models\Inventory\StockAdjustment;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Reclassify approved StockAdjustments between Operating P&L and Opening Equity (Non-P&L)
 * without mutating physical stock quantities or Moving Average HPP.
 */
class StockAdjustmentReclassificationService
{
    public function __construct(
        protected ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * Bulk or single reclassification of approved StockAdjustments to non-P&L Opening Equity.
     * Executes in O(1) set-based SQL queries regardless of document count.
     *
     * @param  array<int, string>  $adjustmentIds
     * @return array{reclassified_count: int, total_pnl_cleared: float, document_numbers: array<int, string>}
     */
    public function reclassifyAsOpeningEquity(
        array $adjustmentIds,
        string $reason,
        User $actor,
    ): array {
        $this->assertAuthorized($actor);

        $ids = array_values(array_unique(array_filter($adjustmentIds)));
        if ($ids === []) {
            throw new \InvalidArgumentException('Pilih minimal satu dokumen Penyesuaian Stok.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 5) {
            throw new \InvalidArgumentException('Alasan reklasifikasi wajib diisi minimal 5 karakter.');
        }

        return DB::transaction(function () use ($ids, $trimmedReason, $actor): array {
            $adjustments = StockAdjustment::query()
                ->where('business_id', $actor->business_id)
                ->whereIn('id', $ids)
                ->get(['id', 'outlet_id', 'adjustment_number', 'status', 'accounting_impact']);

            if ($adjustments->count() !== count($ids)) {
                throw new \DomainException('Satu atau lebih dokumen Penyesuaian Stok tidak ditemukan atau bukan milik bisnis Anda.');
            }

            $outletIds = $adjustments->pluck('outlet_id')->unique()->values()->all();
            $lockedOutlets = Outlet::query()
                ->where('business_id', $actor->business_id)
                ->whereIn('id', $outletIds)
                ->whereNotNull('opening_balance_locked_at')
                ->pluck('name')
                ->all();

            if ($lockedOutlets !== []) {
                $outletNames = implode(', ', $lockedOutlets);
                throw new \DomainException("Saldo awal outlet ({$outletNames}) telah dikunci. Buka kunci saldo awal terlebih dahulu sebelum mereklasifikasi dokumen.");
            }

            $invalidDocs = $adjustments
                ->filter(fn (StockAdjustment $adj): bool => $adj->status !== AdjustmentStatus::Approved)
                ->pluck('adjustment_number')
                ->all();

            if ($invalidDocs !== []) {
                throw new \DomainException('Hanya dokumen berstatus Selesai yang dapat direklasifikasi. Dokumen tidak valid: '.implode(', ', $invalidDocs));
            }

            $targetIds = $adjustments
                ->filter(fn (StockAdjustment $adj): bool => $adj->accounting_impact !== InventoryAccountingImpact::OpeningEquity)
                ->pluck('id')
                ->values()
                ->all();

            if ($targetIds === []) {
                throw new \DomainException('Semua dokumen yang dipilih sudah berstatus Non-P&L (Saldo Awal / Migrasi).');
            }

            // 1. Aggregate previous P&L impact in 1 query for audit trail
            $pnlByRef = DB::table('inventory_movements')
                ->where('business_id', $actor->business_id)
                ->where('reference_type', StockAdjustment::class)
                ->whereIn('reference_id', $targetIds)
                ->where('accounting_impact', InventoryAccountingImpact::OperatingPnl->value)
                ->selectRaw('reference_id, COALESCE(SUM(pnl_effect_amount), 0) as total_pnl')
                ->groupBy('reference_id')
                ->pluck('total_pnl', 'reference_id');

            $totalPnlCleared = (float) $pnlByRef->sum();
            $now = now();

            // 2. Bulk update inventory_movements in 1 query (zero qty/cost change)
            DB::table('inventory_movements')
                ->where('business_id', $actor->business_id)
                ->where('reference_type', StockAdjustment::class)
                ->whereIn('reference_id', $targetIds)
                ->update([
                    'accounting_impact' => InventoryAccountingImpact::OpeningEquity->value,
                    'pnl_effect_amount' => 0.0,
                ]);

            // 3. Bulk update stock_adjustments headers in 1 query
            DB::table('stock_adjustments')
                ->where('business_id', $actor->business_id)
                ->whereIn('id', $targetIds)
                ->update([
                    'accounting_impact' => InventoryAccountingImpact::OpeningEquity->value,
                    'reclassified_at' => $now,
                    'reclassified_by' => $actor->id,
                    'reclassification_reason' => $trimmedReason,
                    'updated_at' => $now,
                ]);

            $targetNumbers = $adjustments
                ->whereIn('id', $targetIds)
                ->pluck('adjustment_number')
                ->values()
                ->all();

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'stock_adjustment.reclassified_to_opening_equity',
                description: count($targetIds).' dokumen penyesuaian stok direklasifikasi ke Saldo Awal / Migrasi (Non-P&L)',
                subject: $adjustments->firstWhere('id', $targetIds[0]),
                causer: $actor,
                businessId: (string) $actor->business_id,
                properties: [
                    'adjustment_ids' => $targetIds,
                    'adjustment_numbers' => $targetNumbers,
                    'old_pnl_impact' => round($totalPnlCleared, 2),
                    'new_pnl_impact' => 0.0,
                    'reason' => $trimmedReason,
                ],
            );

            return [
                'reclassified_count' => count($targetIds),
                'total_pnl_cleared' => round($totalPnlCleared, 2),
                'document_numbers' => $targetNumbers,
            ];
        });
    }

    /**
     * Undo reclassification: restore a StockAdjustment back to Operating P&L impact.
     */
    public function revertToOperatingPnl(
        StockAdjustment $adjustment,
        string $reason,
        User $actor,
    ): StockAdjustment {
        $this->assertAuthorized($actor);

        if ($adjustment->business_id !== $actor->business_id) {
            abort(404);
        }

        if ($adjustment->status !== AdjustmentStatus::Approved) {
            throw new \DomainException('Hanya dokumen berstatus Selesai yang dapat dikembalikan dampaknya ke Operasional (P&L).');
        }

        if ($adjustment->accounting_impact !== InventoryAccountingImpact::OpeningEquity) {
            throw new \DomainException('Dokumen ini tidak sedang dalam status Non-P&L (Migrasi).');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 5) {
            throw new \InvalidArgumentException('Alasan pembatalan reklasifikasi wajib diisi minimal 5 karakter.');
        }

        return DB::transaction(function () use ($adjustment, $trimmedReason, $actor): StockAdjustment {
            $outlet = Outlet::query()->where('business_id', $actor->business_id)->find($adjustment->outlet_id);
            if ($outlet && $outlet->isOpeningBalanceLocked()) {
                throw new \DomainException("Saldo awal outlet '{$outlet->name}' telah dikunci. Buka kunci saldo awal terlebih dahulu.");
            }

            // Guard: disallow reverting true system initial_stock documents
            $hasInitialStockItem = $adjustment->items()
                ->where('reason', AdjustmentReason::InitialStock->value)
                ->exists();

            if ($hasInitialStockItem) {
                throw new \DomainException('Dokumen stok awal bawaan sistem tidak dapat dikembalikan ke beban Operasional (Laba Rugi).');
            }

            $productionItemIds = $adjustment->items()
                ->where('reason', AdjustmentReason::Production->value)
                ->pluck('inventory_item_id')
                ->all();

            // Restore movement impact via single SQL expression
            $positiveTypes = [
                InventoryMovementType::Waste->value,
                InventoryMovementType::AdjustmentOut->value,
                InventoryMovementType::AdjustmentVoidOut->value,
            ];
            $negativeTypes = [
                InventoryMovementType::AdjustmentIn->value,
                InventoryMovementType::AdjustmentVoidIn->value,
            ];

            DB::table('inventory_movements')
                ->where('business_id', $actor->business_id)
                ->where('reference_type', StockAdjustment::class)
                ->where('reference_id', $adjustment->id)
                ->whereNotIn('inventory_item_id', $productionItemIds === [] ? ['__none__'] : $productionItemIds)
                ->update([
                    'accounting_impact' => InventoryAccountingImpact::OperatingPnl->value,
                    'pnl_effect_amount' => DB::raw(sprintf(
                        "CASE WHEN movement_type IN ('%s') THEN COALESCE(total_cost, 0) WHEN movement_type IN ('%s') THEN -COALESCE(total_cost, 0) ELSE 0 END",
                        implode("','", $positiveTypes),
                        implode("','", $negativeTypes),
                    )),
                ]);

            if ($productionItemIds !== []) {
                DB::table('inventory_movements')
                    ->where('business_id', $actor->business_id)
                    ->where('reference_type', StockAdjustment::class)
                    ->where('reference_id', $adjustment->id)
                    ->whereIn('inventory_item_id', $productionItemIds)
                    ->update([
                        'accounting_impact' => InventoryAccountingImpact::Neutral->value,
                        'pnl_effect_amount' => 0.0,
                    ]);
            }

            $restoredPnl = (float) DB::table('inventory_movements')
                ->where('business_id', $actor->business_id)
                ->where('reference_type', StockAdjustment::class)
                ->where('reference_id', $adjustment->id)
                ->sum('pnl_effect_amount');

            $adjustment->update([
                'accounting_impact' => InventoryAccountingImpact::OperatingPnl,
                'reclassified_at' => null,
                'reclassified_by' => null,
                'reclassification_reason' => null,
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'stock_adjustment.reclassification_reverted',
                description: 'Reklasifikasi dokumen '.$adjustment->adjustment_number.' dikembalikan ke Operasional (P&L)',
                subject: $adjustment,
                causer: $actor,
                businessId: (string) $actor->business_id,
                outletId: (string) $adjustment->outlet_id,
                properties: [
                    'adjustment_number' => $adjustment->adjustment_number,
                    'restored_pnl_impact' => round($restoredPnl, 2),
                    'reason' => $trimmedReason,
                ],
            );

            return $adjustment->fresh();
        });
    }

    protected function assertAuthorized(User $actor): void
    {
        if (! $actor->is_root_user && ! $actor->can(PermissionEnum::INVENTORY_OPENING_BALANCE_LOCK->value)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mereklasifikasi dokumen ke Saldo Awal (Non-P&L).');
        }
    }
}
