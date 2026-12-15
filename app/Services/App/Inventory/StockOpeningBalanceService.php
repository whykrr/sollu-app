<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\DTOs\Inventory\LedgerState;
use App\DTOs\Inventory\StockDemandItem;
use App\Enums\AuditModuleEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Outlet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockOpeningBalanceService
{
    public function __construct(
        protected ActivityLoggerInterface $auditLogger,
        protected InventoryCostingService $costingService,
        protected InventorySodService $inventorySodService,
        protected InventoryDocumentNumberService $numberService,
        protected StockFreezeService $stockFreezeService,
        protected StockCogsRecalculationService $cogsRecalculationService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
        protected InventoryLedgerReplayService $ledgerReplayService = new InventoryLedgerReplayService,
    ) {}

    /**
     * Create a new Opening Balance / Migration Correction / Cost Revaluation document.
     */
    public function create(array $data, User $user, string $source = 'manual'): StockOpeningBalance
    {
        return DB::transaction(function () use ($data, $user, $source): StockOpeningBalance {
            $outlet = Outlet::query()->where('business_id', $user->business_id)->findOrFail($data['outlet_id']);
            $business = $user->business;

            $this->assertOutletNotLocked($outlet);

            $timestamp = now();
            $mode = OpeningBalanceMode::from((string) ($data['mode'] ?? OpeningBalanceMode::MigrationCorrection->value));
            $ctx = $this->prepareDocumentWriteContext($business, $outlet, $user, $data, null, $timestamp);

            $docNumber = $this->numberService->generate(
                table: 'stock_opening_balances',
                column: 'document_number',
                businessId: (string) $business->id,
                prefix: 'OB',
                dateFormat: 'Ymd',
                padLength: 3,
                timestamp: $timestamp,
            );

            $doc = StockOpeningBalance::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'document_number' => $docNumber,
                'mode' => $mode,
                'source' => $source,
                'effective_date' => $ctx['effective_at'],
                'status' => $ctx['status'],
                'requires_approval' => $ctx['requires_supervision'],
                'recalculate_retroactive_cogs' => $ctx['recalc_retro'],
                'retroactive_from_date' => $ctx['recalc_retro'] ? $ctx['retro_from']?->toDateString() : null,
                'retroactive_to_date' => $ctx['recalc_retro'] ? $ctx['retro_to']?->toDateString() : null,
                'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
                'created_by' => $user->id,
                'approved_by' => $ctx['status'] === OpeningBalanceStatus::Approved ? $user->id : null,
                'approved_at' => $ctx['status'] === OpeningBalanceStatus::Approved ? $timestamp : null,
            ]);

            $this->syncItems($doc, $outlet, $mode, $data['items']);
            $this->finalizeDocumentWrite($doc, $outlet, $business, $user, $ctx['status'], isUpdate: false);

            return $doc->fresh(['outlet:id,name', 'creator:id,name', 'approver:id,name']);
        });
    }

    /**
     * Update a draft Opening Balance document, optionally submitting or applying immediately.
     */
    public function update(StockOpeningBalance $doc, array $data, User $user): StockOpeningBalance
    {
        if ($doc->status !== OpeningBalanceStatus::Draft) {
            throw new \DomainException('Hanya dokumen berstatus Draf yang dapat diubah.');
        }

        return DB::transaction(function () use ($doc, $data, $user): StockOpeningBalance {
            $outlet = Outlet::query()->where('business_id', $user->business_id)->findOrFail($data['outlet_id'] ?? $doc->outlet_id);
            $business = $user->business;

            $this->assertOutletNotLocked($outlet);

            $timestamp = now();
            $mode = OpeningBalanceMode::from((string) ($data['mode'] ?? $doc->mode->value));
            $ctx = $this->prepareDocumentWriteContext($business, $outlet, $user, $data, $doc->effective_date, $timestamp);

            $doc->update([
                'outlet_id' => $outlet->id,
                'mode' => $mode,
                'effective_date' => $ctx['effective_at'],
                'status' => $ctx['status'],
                'requires_approval' => $ctx['requires_supervision'],
                'recalculate_retroactive_cogs' => $ctx['recalc_retro'],
                'retroactive_from_date' => $ctx['recalc_retro'] ? $ctx['retro_from']?->toDateString() : null,
                'retroactive_to_date' => $ctx['recalc_retro'] ? $ctx['retro_to']?->toDateString() : null,
                'notes' => array_key_exists('notes', $data) ? (filled($data['notes']) ? $data['notes'] : null) : $doc->notes,
                'approved_by' => $ctx['status'] === OpeningBalanceStatus::Approved ? $user->id : null,
                'approved_at' => $ctx['status'] === OpeningBalanceStatus::Approved ? $timestamp : null,
            ]);

            if (isset($data['items'])) {
                $this->syncItems($doc, $outlet, $mode, $data['items'], replace: true);
            }

            $this->finalizeDocumentWrite($doc, $outlet, $business, $user, $ctx['status'], isUpdate: true);

            return $doc->fresh(['outlet:id,name', 'creator:id,name', 'approver:id,name']);
        });
    }

    /**
     * Permanently delete a draft document.
     */
    public function delete(StockOpeningBalance $doc, User $user): void
    {
        if ($doc->status !== OpeningBalanceStatus::Draft) {
            throw new \DomainException('Hanya dokumen berstatus Draf yang dapat dihapus.');
        }

        DB::transaction(function () use ($doc, $user): void {
            $this->logAudit($doc, 'opening_balance.deleted', 'Draf dokumen saldo awal dihapus', $user);
            $doc->items()->delete();
            $doc->delete();
        });
    }

    /**
     * Approve a pending-approval opening balance document.
     */
    public function approve(StockOpeningBalance $doc, User $user): StockOpeningBalance
    {
        if ($doc->status !== OpeningBalanceStatus::PendingApproval) {
            throw new \DomainException('Hanya dokumen berstatus Pengajuan yang dapat disetujui.');
        }

        $this->inventorySodService->assertCanApproveOpeningBalance($doc, $user);

        return DB::transaction(function () use ($doc, $user): StockOpeningBalance {
            $doc->load(['outlet.business']);
            $outlet = $doc->outlet;
            $business = $outlet->business ?? $user->business;

            $this->assertOutletNotLocked($outlet);
            $this->stockFreezeService->assertNotFrozen($outlet);

            $this->applyDocument($doc, $outlet, $business, $user);

            $doc->update([
                'status' => OpeningBalanceStatus::Approved,
                'requires_approval' => true,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->logAudit($doc, 'opening_balance.approved', 'Dokumen saldo awal/koreksi migrasi disetujui dan diterapkan', $user);

            return $doc->fresh(['outlet:id,name', 'creator:id,name', 'approver:id,name']);
        });
    }

    /**
     * Reject a pending-approval opening balance document.
     */
    public function reject(StockOpeningBalance $doc, string $reason, User $user): StockOpeningBalance
    {
        if ($doc->status !== OpeningBalanceStatus::PendingApproval) {
            throw new \DomainException('Hanya dokumen berstatus Pengajuan yang dapat ditolak.');
        }

        return DB::transaction(function () use ($doc, $reason, $user): StockOpeningBalance {
            $doc->update([
                'status' => OpeningBalanceStatus::Rejected,
                'requires_approval' => true,
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            $this->logAudit($doc, 'opening_balance.rejected', 'Dokumen saldo awal/koreksi migrasi ditolak', $user, [
                'reason' => $reason,
            ]);

            return $doc->fresh();
        });
    }

    /**
     * Void an approved document: reverses qty non-P&L, restores previous average cost,
     * and rolls back any retroactive COGS recalculation logs cleanly.
     */
    public function void(StockOpeningBalance $doc, User $user, ?string $reason = null): StockOpeningBalance
    {
        if ($doc->status !== OpeningBalanceStatus::Approved) {
            throw new \DomainException('Hanya dokumen berstatus Selesai yang dapat dibatalkan.');
        }

        return DB::transaction(function () use ($doc, $user, $reason): StockOpeningBalance {
            $doc->load(['outlet.business', 'items.inventoryItem.uom']);
            $outlet = $doc->outlet;
            $business = $outlet->business ?? $user->business;

            $this->assertOutletNotLocked($outlet);
            $this->stockFreezeService->assertNotFrozen($outlet);

            $allItemIds = $doc->items->pluck('inventory_item_id')->filter()->values()->all();
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $allItemIds);

            $minEffectiveAt = InventoryMovement::query()
                ->where('business_id', $business->id)
                ->where('outlet_id', $outlet->id)
                ->where('reference_type', StockOpeningBalance::class)
                ->where('reference_id', $doc->id)
                ->min('effective_at');
            $effectiveAt = $minEffectiveAt
                ? Carbon::parse($minEffectiveAt)
                : $this->resolveEffectiveAt($doc->effective_date);

            $outgoingDemands = [];
            foreach ($doc->items as $item) {
                $delta = (float) $item->qty_delta;
                if ($delta > 0 && $item->inventory_item_id) {
                    $outgoingDemands[] = new StockDemandItem(
                        inventoryItemId: (string) $item->inventory_item_id,
                        qty: $delta,
                        name: (string) ($item->inventoryItem?->name ?? 'Barang'),
                        uomName: $item->inventoryItem?->uom?->name,
                        trackInventory: true,
                    );
                }
            }

            if ($outgoingDemands !== []) {
                $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                    outlet: $outlet,
                    demands: $outgoingDemands,
                    lock: true,
                    preloadedBalances: $lockedBalances,
                    respectNegativeSetting: true,
                    errorPrefix: 'Dokumen saldo awal tidak dapat dibatalkan karena stok fisik tidak mencukupi',
                );
            }

            $affectedItemIds = [];
            foreach ($doc->items as $item) {
                $invItem = $item->inventoryItem;
                if (! $invItem) {
                    continue;
                }

                $balance = $lockedBalances->get($item->inventory_item_id);
                $qtyDelta = (float) $item->qty_delta;
                $oldCost = (float) $item->old_average_cost;
                $appliedCost = (float) $item->effective_unit_cost;
                $reasonSuffix = $reason ? ' - Alasan: '.$reason : '';

                if ($qtyDelta > 0.0001) {
                    $this->costingService->recordOutgoingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: $qtyDelta,
                        movementType: InventoryMovementType::OpeningCorrectionOut,
                        reference: $doc,
                        description: 'Void '.$doc->document_number.$reasonSuffix,
                        user: $user,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OpeningEquity,
                        pnlEffectAmount: 0.0,
                        effectiveAt: $effectiveAt,
                    );
                } elseif ($qtyDelta < -0.0001) {
                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: abs($qtyDelta),
                        unitCost: $appliedCost,
                        movementType: InventoryMovementType::OpeningCorrectionIn,
                        reference: $doc,
                        description: 'Void '.$doc->document_number.$reasonSuffix,
                        user: $user,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OpeningEquity,
                        pnlEffectAmount: 0.0,
                        effectiveAt: $effectiveAt,
                    );
                }

                if ($balance === null) {
                    $balance = $this->refreshLockedBalance($lockedBalances, $outlet->id, $invItem->id);
                }

                // Restore average_cost at effective_at to pre-document value when cost changed
                if (abs($appliedCost - $oldCost) >= 0.0001 || abs((float) $balance->average_cost - $oldCost) >= 0.0001) {
                    $this->costingService->recordCostRevaluation(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        newAverageCost: $oldCost,
                        accountingImpact: InventoryAccountingImpact::OpeningEquity,
                        reference: $doc,
                        description: 'Pemulihan HPP Void '.$doc->document_number.$reasonSuffix,
                        user: $user,
                        preloadedBalance: $balance,
                        effectiveAt: $effectiveAt,
                    );
                }

                $affectedItemIds[] = (string) $invItem->id;
            }

            if ($affectedItemIds !== []) {
                $this->ledgerReplayService->replayManyFrom(
                    business: $business,
                    outlet: $outlet,
                    inventoryItemIds: $affectedItemIds,
                    fromEffectiveAt: $effectiveAt,
                    lockedBalances: $lockedBalances,
                );
            }

            $restoredCogsCount = $this->cogsRecalculationService->rollbackForOpeningBalance($doc);

            $doc->update([
                'status' => OpeningBalanceStatus::Voided,
                'voided_at' => now(),
                'voided_by' => $user->id,
                'void_reason' => $reason,
            ]);

            $this->logAudit($doc, 'opening_balance.voided', 'Dokumen saldo awal/koreksi migrasi dibatalkan (void)', $user, [
                'void_reason' => $reason,
                'restored_cogs_lines' => $restoredCogsCount,
            ]);

            return $doc->fresh();
        });
    }

    /**
     * Create a single approved StockOpeningBalance header for bulk system product imports (1 SQL insert).
     */
    public function createSystemBulkHeader(
        Business $business,
        Outlet $outlet,
        ?User $user = null,
        string $source = 'product_import',
        ?string $notes = null,
    ): StockOpeningBalance {
        return DB::transaction(function () use ($business, $outlet, $user, $source, $notes): StockOpeningBalance {
            $actorId = $user?->id ?? User::where('business_id', $business->id)->value('id');
            $now = now();
            $docNumber = $this->numberService->generate(
                table: 'stock_opening_balances',
                column: 'document_number',
                businessId: (string) $business->id,
                prefix: 'OB',
                dateFormat: 'Ymd',
                padLength: 3,
                timestamp: $now,
            );

            $id = (string) Str::uuid();
            $row = [
                'id' => $id,
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'document_number' => $docNumber,
                'mode' => OpeningBalanceMode::Initial->value,
                'source' => $source,
                'effective_date' => $now,
                'status' => OpeningBalanceStatus::Approved->value,
                'requires_approval' => false,
                'recalculate_retroactive_cogs' => false,
                'notes' => $notes ?: 'Stok awal impor produk',
                'created_by' => $actorId,
                'approved_by' => $actorId,
                'approved_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            DB::table('stock_opening_balances')->insert($row);

            $model = new StockOpeningBalance;
            $model->forceFill($row);
            $model->exists = true;

            return $model;
        });
    }

    /**
     * Record a single auto-approved initial stock document from Product Wizard.
     * Allowed even if outlet opening balance lock is active (for brand-new catalog products).
     */
    public function recordSystemInitialStock(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $qty,
        float $unitCost,
        ?User $user = null,
        ?string $notes = null,
        string $source = 'product_wizard',
    ): StockOpeningBalance {
        return DB::transaction(function () use ($business, $outlet, $item, $qty, $unitCost, $user, $notes, $source): StockOpeningBalance {
            $actorId = $user?->id ?? User::where('business_id', $business->id)->value('id');
            $description = $notes ?: 'Stok awal produk';
            $now = now();

            $docNumber = $this->numberService->generate(
                table: 'stock_opening_balances',
                column: 'document_number',
                businessId: (string) $business->id,
                prefix: 'OB',
                dateFormat: 'Ymd',
                padLength: 3,
                timestamp: $now,
            );

            $doc = StockOpeningBalance::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'document_number' => $docNumber,
                'mode' => OpeningBalanceMode::Initial,
                'source' => $source,
                'effective_date' => $now,
                'status' => OpeningBalanceStatus::Approved,
                'requires_approval' => false,
                'notes' => $description,
                'created_by' => $actorId,
                'approved_by' => $actorId,
                'approved_at' => $now,
            ]);

            $doc->items()->create([
                'inventory_item_id' => $item->id,
                'input_mode' => 'target',
                'system_qty_snapshot' => 0,
                'target_qty' => $qty,
                'qty_delta' => $qty,
                'old_average_cost' => 0,
                'new_average_cost' => $unitCost,
                'effective_unit_cost' => $unitCost,
                'value_delta' => max(0.0, $qty * $unitCost),
                'stock_before' => 0,
                'stock_after' => $qty,
                'notes' => $description,
            ]);

            $this->costingService->recordIncomingStock(
                business: $business,
                outlet: $outlet,
                item: $item,
                qty: $qty,
                unitCost: $unitCost,
                movementType: InventoryMovementType::OpeningStock,
                reference: $doc,
                description: $description,
                user: $user,
                accountingImpact: InventoryAccountingImpact::OpeningEquity,
                pnlEffectAmount: 0.0,
            );

            return $doc;
        });
    }

    /**
     * Lock opening balance & migration corrections for an outlet.
     */
    public function lockOutlet(Outlet $outlet, User $actor, ?string $reason = null): Outlet
    {
        $outlet->update([
            'opening_balance_locked_at' => now(),
            'opening_balance_locked_by' => $actor->id,
            'opening_balance_lock_reason' => $reason ?: 'Saldo awal dikunci pasca-migrasi',
        ]);

        $this->auditLogger->log(
            module: AuditModuleEnum::INVENTORY->value,
            action: 'opening_balance.outlet_locked',
            description: 'Saldo awal outlet '.$outlet->name.' dikunci',
            subject: $outlet,
            causer: $actor,
            businessId: (string) $actor->business_id,
            outletId: (string) $outlet->id,
            properties: ['reason' => $outlet->opening_balance_lock_reason],
        );

        return $outlet->fresh();
    }

    /**
     * Unlock opening balance & migration corrections for an outlet.
     */
    public function unlockOutlet(Outlet $outlet, User $actor, string $reason): Outlet
    {
        $outlet->update([
            'opening_balance_locked_at' => null,
            'opening_balance_locked_by' => null,
            'opening_balance_lock_reason' => null,
        ]);

        $this->auditLogger->log(
            module: AuditModuleEnum::INVENTORY->value,
            action: 'opening_balance.outlet_unlocked',
            description: 'Kunci saldo awal outlet '.$outlet->name.' dibuka kembali',
            subject: $outlet,
            causer: $actor,
            businessId: (string) $actor->business_id,
            outletId: (string) $outlet->id,
            properties: ['reason' => $reason],
        );

        return $outlet->fresh();
    }

    public function assertOutletNotLocked(Outlet $outlet): void
    {
        if ($outlet->isOpeningBalanceLocked()) {
            throw new \DomainException("Saldo awal untuk outlet '{$outlet->name}' telah dikunci. Buka kunci saldo awal terlebih dahulu untuk membuat atau mengubah koreksi migrasi.");
        }
    }

    /**
     * Resolve chronological ledger timestamp from an effective date/datetime input.
     * - Date + time (e.g. "2026-12-12 14:30"): preserves exact time ("23:59" => "23:59:59").
     * - Date-only ("2026-12-12"): past date defaults to endOfDay ("23:59:59"), today defaults to now().
     */
    public function resolveEffectiveAt(mixed $effectiveDate): Carbon
    {
        if ($effectiveDate === null || $effectiveDate === '') {
            return now();
        }

        if ($effectiveDate instanceof \DateTimeInterface) {
            return $this->normalizeEndOfMinute(Carbon::instance($effectiveDate));
        }

        $raw = trim((string) $effectiveDate);
        $hasExplicitTime = (bool) preg_match('/\d{2}:\d{2}/', $raw);
        $parsed = Carbon::parse($raw);

        if ($hasExplicitTime) {
            return $this->normalizeEndOfMinute($parsed);
        }

        return $parsed->isToday() ? now() : $parsed->copy()->endOfDay();
    }

    protected function normalizeEndOfMinute(Carbon $dt): Carbon
    {
        return $dt->format('H:i:s') === '23:59:00'
            ? $dt->copy()->endOfMinute()
            : $dt->copy();
    }

    /**
     * Validate effective timestamp, retroactive COGS authorization/range, and SoD supervision status.
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     status: OpeningBalanceStatus,
     *     requires_supervision: bool,
     *     effective_at: Carbon,
     *     recalc_retro: bool,
     *     retro_from: ?Carbon,
     *     retro_to: ?Carbon
     * }
     */
    protected function prepareDocumentWriteContext(
        Business $business,
        Outlet $outlet,
        User $user,
        array $data,
        mixed $fallbackEffectiveDate,
        Carbon $timestamp,
    ): array {
        $saveAsDraft = (bool) ($data['is_draft'] ?? true);
        $recalcRetro = (bool) ($data['recalculate_retroactive_cogs'] ?? false);
        $retroFrom = ! empty($data['retroactive_from_date']) ? Carbon::parse($data['retroactive_from_date']) : null;
        $retroTo = ! empty($data['retroactive_to_date']) ? Carbon::parse($data['retroactive_to_date']) : null;

        if ($recalcRetro) {
            if (! $retroFrom || ! $retroTo) {
                throw new \InvalidArgumentException('Rentang tanggal mulai dan akhir wajib diisi untuk rekalkulasi COGS retroaktif.');
            }
            $this->cogsRecalculationService->assertAuthorizedAndValidRange($business, $user, $retroFrom, $retroTo);
        }

        $requiresSupervision = ! $saveAsDraft
            && ! $this->inventorySodService->canBypass($business, $user)
            && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_opening_balance');

        $status = match (true) {
            $saveAsDraft => OpeningBalanceStatus::Draft,
            $requiresSupervision => OpeningBalanceStatus::PendingApproval,
            default => OpeningBalanceStatus::Approved,
        };

        if ($status === OpeningBalanceStatus::Approved) {
            $this->stockFreezeService->assertNotFrozen($outlet);
        }

        $effectiveAt = $this->resolveEffectiveAt($data['effective_date'] ?? $fallbackEffectiveDate);
        if ($effectiveAt->gt($timestamp->copy()->addMinute())) {
            throw new \InvalidArgumentException('Tanggal & jam efektif tidak boleh melebihi waktu saat ini.');
        }

        return [
            'status' => $status,
            'requires_supervision' => $requiresSupervision,
            'effective_at' => $effectiveAt,
            'recalc_retro' => $recalcRetro,
            'retro_from' => $retroFrom,
            'retro_to' => $retroTo,
        ];
    }

    protected function finalizeDocumentWrite(
        StockOpeningBalance $doc,
        Outlet $outlet,
        Business $business,
        User $user,
        OpeningBalanceStatus $status,
        bool $isUpdate,
    ): void {
        $prefix = $isUpdate ? 'updated' : 'created';

        if ($status === OpeningBalanceStatus::Approved) {
            $this->applyDocument($doc, $outlet, $business, $user);
            $this->logAudit(
                $doc,
                "opening_balance.{$prefix}_and_approved",
                $isUpdate
                    ? 'Dokumen saldo awal diperbarui dan langsung diterapkan'
                    : 'Dokumen saldo awal/koreksi migrasi dibuat dan langsung diterapkan',
                $user
            );
        } elseif ($status === OpeningBalanceStatus::PendingApproval) {
            $this->logAudit(
                $doc,
                'opening_balance.submitted',
                $isUpdate
                    ? 'Dokumen saldo awal diperbarui dan diajukan untuk persetujuan'
                    : 'Dokumen saldo awal/koreksi migrasi diajukan untuk persetujuan',
                $user
            );
        } else {
            $this->logAudit(
                $doc,
                "opening_balance.{$prefix}",
                $isUpdate
                    ? 'Draf dokumen saldo awal diperbarui'
                    : 'Draf dokumen saldo awal/koreksi migrasi disimpan',
                $user
            );
        }
    }

    /**
     * Bulk-preload historical states at effective_date and insert document line items in O(1) SQL queries.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function syncItems(
        StockOpeningBalance $doc,
        Outlet $outlet,
        OpeningBalanceMode $mode,
        array $items,
        bool $replace = false,
    ): void {
        if ($replace) {
            $doc->items()->delete();
        }

        $itemIds = collect($items)
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $effectiveAt = $this->resolveEffectiveAt($doc->effective_date);
        $anchorStates = $this->ledgerReplayService->getStatesAt(
            (string) $outlet->business_id,
            (string) $outlet->id,
            $itemIds,
            $effectiveAt,
            inclusive: true,
        );

        $rows = [];
        foreach ($items as $itemData) {
            $invItemId = (string) $itemData['inventory_item_id'];
            $anchor = $anchorStates[$invItemId] ?? LedgerState::zero();
            $systemQty = $anchor->stock;
            $oldCost = $anchor->effectiveUnitCost();

            $inputMode = $mode === OpeningBalanceMode::CostRevaluation
                ? 'cost_only'
                : (string) ($itemData['input_mode'] ?? 'target');

            $targetQty = null;
            $qtyDelta = 0.0;

            if ($inputMode === 'target') {
                $targetQty = (float) ($itemData['target_qty'] ?? $systemQty);
                $qtyDelta = $targetQty - $systemQty;
            } elseif ($inputMode === 'delta') {
                $qtyDelta = (float) ($itemData['qty_delta'] ?? 0.0);
                $targetQty = $systemQty + $qtyDelta;
            } else {
                $targetQty = $systemQty;
                $qtyDelta = 0.0;
            }

            $newCostInput = isset($itemData['new_average_cost']) && $itemData['new_average_cost'] !== '' && $itemData['new_average_cost'] !== null
                ? (float) $itemData['new_average_cost']
                : null;

            $effectiveUnitCost = $newCostInput ?? $oldCost;
            $projectedAfterQty = max(0.0, $systemQty + $qtyDelta);
            $oldValue = max(0.0, $systemQty * $oldCost);
            $newValue = max(0.0, $projectedAfterQty * $effectiveUnitCost);
            $valueDelta = $newValue - $oldValue;

            $rows[] = [
                'id' => (string) Str::uuid(),
                'stock_opening_balance_id' => $doc->id,
                'inventory_item_id' => $invItemId,
                'input_mode' => $inputMode,
                'system_qty_snapshot' => $systemQty,
                'target_qty' => $targetQty,
                'qty_delta' => $qtyDelta,
                'old_average_cost' => $oldCost,
                'new_average_cost' => $newCostInput,
                'effective_unit_cost' => $effectiveUnitCost,
                'value_delta' => $valueDelta,
                'stock_before' => null,
                'stock_after' => null,
                'notes' => filled($itemData['notes'] ?? null) ? (string) $itemData['notes'] : null,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('stock_opening_balance_items')->insert($chunk);
        }
    }

    /**
     * Atomically apply stock & HPP mutations at effective_date, then chronologically replay all subsequent movements.
     */
    protected function applyDocument(
        StockOpeningBalance $doc,
        Outlet $outlet,
        Business $business,
        User $user,
    ): void {
        $doc->load(['items.inventoryItem.uom']);

        $allItemIds = $doc->items->pluck('inventory_item_id')->filter()->values()->all();
        $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $allItemIds);
        $effectiveAt = $this->resolveEffectiveAt($doc->effective_date);
        $anchorStates = $this->ledgerReplayService->getStatesAt(
            (string) $business->id,
            (string) $outlet->id,
            $allItemIds,
            $effectiveAt,
            $lockedBalances,
            inclusive: true,
        );

        // Pre-compute effective deltas against anchor state at effective_date,
        // and validate final live stock >= 0 when allow_negative_stock is disabled.
        $resolvedDeltas = [];
        $outgoingDemands = [];

        foreach ($doc->items as $item) {
            $invItemId = (string) $item->inventory_item_id;
            $anchor = $anchorStates[$invItemId] ?? LedgerState::zero();
            $anchorStock = $anchor->stock;

            $delta = match ($item->input_mode) {
                'cost_only' => 0.0,
                'target' => (float) ($item->target_qty ?? $anchorStock) - $anchorStock,
                default => (float) $item->qty_delta,
            };

            $resolvedDeltas[$item->id] = $delta;

            if ($delta < -0.0001) {
                $outgoingDemands[] = new StockDemandItem(
                    inventoryItemId: $invItemId,
                    qty: abs($delta),
                    name: (string) ($item->inventoryItem?->name ?? 'Barang'),
                    uomName: $item->inventoryItem?->uom?->name,
                    trackInventory: true,
                );
            }
        }

        if ($outgoingDemands !== []) {
            $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $outgoingDemands,
                lock: true,
                preloadedBalances: $lockedBalances,
                respectNegativeSetting: true,
                errorPrefix: 'Stok tidak mencukupi untuk koreksi saldo awal',
            );
        }

        $revaluedCostsByItemId = [];
        $affectedItemIds = [];
        $lastCostUpdatedItemIds = [];
        $itemSnapshotUpdates = [];
        $isInitialMode = $doc->mode === OpeningBalanceMode::Initial;

        foreach ($doc->items as $item) {
            $invItem = $item->inventoryItem;
            if (! $invItem) {
                continue;
            }

            $balance = $lockedBalances->get($invItem->id);
            $anchor = $anchorStates[$invItem->id] ?? LedgerState::zero();
            $stockBefore = $anchor->stock;
            $oldCost = $anchor->effectiveUnitCost();
            $qtyDelta = (float) ($resolvedDeltas[$item->id] ?? 0.0);
            $stockAfter = $stockBefore + $qtyDelta;
            $newCostTarget = $item->new_average_cost !== null ? (float) $item->new_average_cost : null;
            $effectiveUnitCost = $newCostTarget ?? $oldCost;
            $description = $item->notes ?: ($doc->mode->label().' ('.$doc->document_number.')');
            $finalAvgAtEffective = $oldCost;

            if ($qtyDelta > 0.0001) {
                $movementType = $isInitialMode
                    ? InventoryMovementType::OpeningStock
                    : InventoryMovementType::OpeningCorrectionIn;

                $this->costingService->recordIncomingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    qty: $qtyDelta,
                    unitCost: $effectiveUnitCost,
                    movementType: $movementType,
                    reference: $doc,
                    description: $description,
                    user: $user,
                    preloadedBalance: $balance,
                    accountingImpact: InventoryAccountingImpact::OpeningEquity,
                    pnlEffectAmount: 0.0,
                    effectiveAt: $effectiveAt,
                );

                if ($balance === null) {
                    $balance = $this->refreshLockedBalance($lockedBalances, $outlet->id, $invItem->id);
                }

                $projectedAvgAtEffective = InventoryCostingService::computeMovingAverage(
                    $stockBefore,
                    $oldCost,
                    $qtyDelta,
                    $effectiveUnitCost,
                );
                $finalAvgAtEffective = $projectedAvgAtEffective;

                if ($newCostTarget !== null && abs($projectedAvgAtEffective - $newCostTarget) >= 0.0001) {
                    $this->costingService->recordCostRevaluation(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        newAverageCost: $newCostTarget,
                        accountingImpact: InventoryAccountingImpact::OpeningEquity,
                        reference: $doc,
                        description: 'Penyelarasan HPP '.$doc->document_number,
                        user: $user,
                        preloadedBalance: $balance,
                        updateLastCost: $isInitialMode,
                        effectiveAt: $effectiveAt,
                    );
                    $finalAvgAtEffective = $newCostTarget;
                }
            } elseif ($qtyDelta < -0.0001) {
                $this->costingService->recordOutgoingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    qty: abs($qtyDelta),
                    movementType: InventoryMovementType::OpeningCorrectionOut,
                    reference: $doc,
                    description: $description,
                    user: $user,
                    preloadedBalance: $balance,
                    accountingImpact: InventoryAccountingImpact::OpeningEquity,
                    pnlEffectAmount: 0.0,
                    effectiveAt: $effectiveAt,
                );

                if ($balance === null) {
                    $balance = $this->refreshLockedBalance($lockedBalances, $outlet->id, $invItem->id);
                }

                if ($newCostTarget !== null && abs($oldCost - $newCostTarget) >= 0.0001) {
                    $this->costingService->recordCostRevaluation(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        newAverageCost: $newCostTarget,
                        accountingImpact: InventoryAccountingImpact::OpeningEquity,
                        reference: $doc,
                        description: 'Revaluasi HPP '.$doc->document_number,
                        user: $user,
                        preloadedBalance: $balance,
                        effectiveAt: $effectiveAt,
                    );
                    $finalAvgAtEffective = $newCostTarget;
                }
            } elseif ($newCostTarget !== null && abs($oldCost - $newCostTarget) >= 0.0001) {
                $this->costingService->recordCostRevaluation(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    newAverageCost: $newCostTarget,
                    accountingImpact: InventoryAccountingImpact::OpeningEquity,
                    reference: $doc,
                    description: $description,
                    user: $user,
                    preloadedBalance: $balance,
                    effectiveAt: $effectiveAt,
                );

                if ($balance === null) {
                    $balance = $this->refreshLockedBalance($lockedBalances, $outlet->id, $invItem->id);
                }

                $finalAvgAtEffective = $newCostTarget;
            }

            $oldValue = max(0.0, $stockBefore * $oldCost);
            $newValue = max(0.0, $stockAfter * $finalAvgAtEffective);

            $itemSnapshotUpdates[] = [
                'id' => (string) $item->id,
                'qty_delta' => $qtyDelta,
                'old_average_cost' => $oldCost,
                'effective_unit_cost' => $finalAvgAtEffective,
                'value_delta' => $newValue - $oldValue,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
            ];

            if ($newCostTarget !== null && abs($finalAvgAtEffective - $oldCost) >= 0.0001) {
                $revaluedCostsByItemId[$invItem->id] = [
                    'old_cost' => $oldCost,
                    'new_cost' => $finalAvgAtEffective,
                ];
            }

            $affectedItemIds[] = (string) $invItem->id;
            if ($isInitialMode) {
                $lastCostUpdatedItemIds[] = (string) $invItem->id;
            }
        }

        InventoryLedgerReplayService::batchUpdateNumericColumns(
            table: 'stock_opening_balance_items',
            columns: [
                'qty_delta',
                'old_average_cost',
                'effective_unit_cost',
                'value_delta',
                'stock_before',
                'stock_after',
            ],
            rows: $itemSnapshotUpdates,
        );

        if ($affectedItemIds !== []) {
            $this->ledgerReplayService->replayManyFrom(
                business: $business,
                outlet: $outlet,
                inventoryItemIds: $affectedItemIds,
                fromEffectiveAt: $effectiveAt,
                lockedBalances: $lockedBalances,
                lastCostUpdatedItemIds: $lastCostUpdatedItemIds,
            );
        }

        if ($doc->recalculate_retroactive_cogs && $revaluedCostsByItemId !== [] && $doc->retroactive_from_date && $doc->retroactive_to_date) {
            $summary = $this->cogsRecalculationService->recalculateForOpeningBalance(
                openingBalance: $doc,
                business: $business,
                outlet: $outlet,
                revaluedCostsByItemId: $revaluedCostsByItemId,
                fromDate: Carbon::parse($doc->retroactive_from_date),
                toDate: Carbon::parse($doc->retroactive_to_date),
                actor: $user,
            );

            $doc->update(['retroactive_summary' => $summary]);
        }
    }

    /**
     * Keep balance collection synchronized after row creation/mutation inside the same transaction.
     *
     * @param  Collection<string, InventoryBalance>  $lockedBalances
     */
    protected function refreshLockedBalance($lockedBalances, string $outletId, string $inventoryItemId): InventoryBalance
    {
        $fresh = InventoryBalance::query()
            ->where('outlet_id', $outletId)
            ->where('inventory_item_id', $inventoryItemId)
            ->lockForUpdate()
            ->firstOrFail();

        $lockedBalances->put($inventoryItemId, $fresh);

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    protected function logAudit(
        StockOpeningBalance $doc,
        string $action,
        string $description,
        User $user,
        array $properties = [],
    ): void {
        $this->auditLogger->log(
            module: AuditModuleEnum::INVENTORY->value,
            action: $action,
            description: $description,
            subject: $doc,
            causer: $user,
            businessId: (string) $doc->business_id,
            outletId: (string) $doc->outlet_id,
            properties: [
                'document_number' => $doc->document_number,
                'mode' => $doc->mode instanceof OpeningBalanceMode ? $doc->mode->value : $doc->mode,
                ...$properties,
            ],
        );
    }
}
