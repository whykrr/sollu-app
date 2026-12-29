<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\StockOpnameMode;
use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockOpname;
use App\Models\Inventory\StockOpnameItem;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockOpnameService
{
    private const EPSILON = 0.0001;

    private const BULK_CHUNK_SIZE = 500;

    protected StockFreezeService $stockFreezeService;

    public function __construct(
        protected ActivityLogService $activityLog,
        protected InventoryCostingService $costingService,
        protected InventorySodService $inventorySodService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
        protected InventoryDocumentNumberService $numberService = new InventoryDocumentNumberService,
        ?StockFreezeService $stockFreezeService = null,
    ) {
        $this->stockFreezeService = $stockFreezeService ?? app(StockFreezeService::class);
    }

    // ── Mode 1: Quick Opname (Micro / 1-Step) ────────────────────────

    /**
     * Create and immediately finalize/submit a Quick Opname (1-Step Micro flow).
     * If SoD is inactive or user can bypass, posts immediately to Approved.
     * If SoD is active, creates as PendingApproval.
     *
     * @param  array<string, mixed>  $data
     */
    public function createQuickOpname(array $data, User $creator): StockOpname
    {
        return $this->runWithActiveSessionConstraintGuard(function () use ($data, $creator): StockOpname {
            return DB::transaction(function () use ($data, $creator): StockOpname {
                $outletId = (string) $data['outlet_id'];
                $outlet = $this->lockOutletAndAssertNoActiveSession((string) $creator->business_id, $outletId);
                $business = $outlet->business ?? $creator->business;

                $itemsInput = $this->normalizeItemsInput($data['items'] ?? []);
                if ($itemsInput === []) {
                    throw ValidationException::withMessages([
                        'items' => 'Minimal 1 barang harus dimasukkan untuk opname.',
                    ]);
                }

                $itemIds = array_keys($itemsInput);
                $this->assertItemsBelongToBusiness((string) $creator->business_id, $itemIds);

                $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);
                $now = now();

                $opname = StockOpname::create([
                    'business_id' => $creator->business_id,
                    'outlet_id' => $outlet->id,
                    'opname_number' => $this->generateOpnameNumber((string) $creator->business_id),
                    'status' => StockOpnameStatus::InProgress,
                    'opname_mode' => StockOpnameMode::QUICK,
                    'scope_type' => StockOpnameScope::CUSTOM,
                    'is_blind_count' => (bool) ($data['is_blind_count'] ?? false),
                    'snapshot_at' => $now,
                    'auto_froze_outlet' => false,
                    'version' => 1,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $creator->id,
                ]);

                $insertRows = [];
                foreach ($itemsInput as $invItemId => $row) {
                    $balance = $lockedBalances->get($invItemId);
                    $systemQty = (float) ($balance?->current_stock ?? 0.0);
                    $actualQty = $row['actual_qty'] !== null ? (float) $row['actual_qty'] : $systemQty;
                    $diff = $actualQty - $systemQty;
                    $unitCost = $this->resolveUnitCost($balance);

                    $insertRows[] = [
                        'id' => (string) Str::uuid(),
                        'stock_opname_id' => $opname->id,
                        'inventory_item_id' => $invItemId,
                        'system_qty' => $systemQty,
                        'actual_qty' => $actualQty,
                        'difference_qty' => $diff,
                        'counted_at' => $now,
                        'counted_by' => $creator->id,
                        'live_system_qty_at_approval' => null,
                        'concurrent_movement_delta' => 0,
                        'late_pre_count_delta' => 0,
                        'unit_cost_applied' => null,
                        'estimated_unit_cost' => $unitCost,
                        'financial_impact' => round($diff * $unitCost, 2),
                        'updated_at' => $now,
                    ];
                }

                $this->bulkInsertItems($insertRows);
                $this->recalculateHeaderCounters($opname, incrementVersion: false);

                $requiresSupervision = $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_opname')
                    && ! $this->inventorySodService->canBypass($business, $creator);

                if ($requiresSupervision) {
                    $opname->update([
                        'status' => StockOpnameStatus::PendingApproval,
                        'submitted_by' => $creator->id,
                        'submitted_at' => $now,
                    ]);
                    $this->activityLog->log($opname, 'submitted', $creator, ['mode' => StockOpnameMode::QUICK->value]);

                    return $opname->fresh();
                }

                $opname->load(['outlet.business', 'items.inventoryItem.uom']);

                return $this->executePosting($opname, $creator, $lockedBalances);
            });
        });
    }

    // ── Mode 2: Managed Session (Enterprise / Multi-Step) ────────────

    /**
     * Initiate a Managed Stock Opname session (scope: all_outlet, category, raw_materials, or custom).
     *
     * @param  array<string, mixed>  $data
     */
    public function initiateSession(array $data, User $creator): StockOpname
    {
        return $this->runWithActiveSessionConstraintGuard(function () use ($data, $creator): StockOpname {
            return DB::transaction(function () use ($data, $creator): StockOpname {
                $outletId = (string) $data['outlet_id'];
                $outlet = $this->lockOutletAndAssertNoActiveSession((string) $creator->business_id, $outletId);

                $scope = $data['scope_type'] instanceof StockOpnameScope
                    ? $data['scope_type']
                    : (StockOpnameScope::tryFrom((string) ($data['scope_type'] ?? '')) ?? StockOpnameScope::CUSTOM);

                $scopeCategoryId = ($scope === StockOpnameScope::CATEGORY && ! empty($data['scope_category_id']))
                    ? (string) $data['scope_category_id']
                    : null;

                $requestedFreeze = (bool) ($data['auto_freeze_outlet'] ?? false);
                $now = now();

                // Only claim ownership of auto-freeze if the outlet wasn't already manually frozen.
                $didAutoFreeze = false;
                if ($requestedFreeze && ! $outlet->is_stock_frozen) {
                    $this->stockFreezeService->freeze($outlet, $creator);
                    $didAutoFreeze = true;
                }

                $opname = StockOpname::create([
                    'business_id' => $creator->business_id,
                    'outlet_id' => $outlet->id,
                    'opname_number' => $this->generateOpnameNumber((string) $creator->business_id),
                    'status' => StockOpnameStatus::InProgress,
                    'opname_mode' => StockOpnameMode::MANAGED,
                    'scope_type' => $scope,
                    'scope_category_id' => $scopeCategoryId,
                    'is_blind_count' => (bool) ($data['is_blind_count'] ?? false),
                    'snapshot_at' => $now,
                    'auto_froze_outlet' => $didAutoFreeze,
                    'version' => 1,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $creator->id,
                ]);

                $insertRows = [];

                if ($scope === StockOpnameScope::CUSTOM) {
                    $itemsInput = $this->normalizeItemsInput($data['items'] ?? []);
                    if ($itemsInput !== []) {
                        $itemIds = array_keys($itemsInput);
                        $this->assertItemsBelongToBusiness((string) $creator->business_id, $itemIds);
                        $balances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);

                        foreach ($itemsInput as $invItemId => $row) {
                            $bal = $balances->get($invItemId);
                            $systemQty = (float) ($bal?->current_stock ?? 0.0);
                            $unitCost = $this->resolveUnitCost($bal);
                            $hasActual = $row['actual_qty'] !== null;
                            $actualQty = $hasActual ? (float) $row['actual_qty'] : null;
                            $diff = $hasActual ? ($actualQty - $systemQty) : null;

                            $insertRows[] = [
                                'id' => (string) Str::uuid(),
                                'stock_opname_id' => $opname->id,
                                'inventory_item_id' => $invItemId,
                                'system_qty' => $systemQty,
                                'actual_qty' => $actualQty,
                                'difference_qty' => $diff,
                                'counted_at' => $hasActual ? $now : null,
                                'counted_by' => $hasActual ? $creator->id : null,
                                'live_system_qty_at_approval' => null,
                                'concurrent_movement_delta' => 0,
                                'late_pre_count_delta' => 0,
                                'unit_cost_applied' => null,
                                'estimated_unit_cost' => $unitCost,
                                'financial_impact' => $hasActual ? round($diff * $unitCost, 2) : null,
                                'updated_at' => $now,
                            ];
                        }
                    }
                } else {
                    // Single lean SQL query to generate entire outlet/category/raw-material scope
                    $scopedRows = InventoryItemSearchService::buildActiveOutletItemsQuery(
                        businessId: (string) $creator->business_id,
                        outletId: $outlet->id,
                        categoryId: $scopeCategoryId,
                        onlyRawMaterials: $scope === StockOpnameScope::RAW_MATERIALS,
                        onlyActiveInOutlet: true,
                        includeBalanceJoin: true,
                    )
                        ->orderBy('inventory_items.name')
                        ->get([
                            'inventory_items.id',
                            DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock'),
                            DB::raw('COALESCE(inventory_balances.average_cost, 0) as average_cost'),
                            DB::raw('COALESCE(inventory_balances.last_cost, 0) as last_cost'),
                            DB::raw('COALESCE(inventory_balances.last_purchase_cost, 0) as last_purchase_cost'),
                        ]);

                    if ($scopedRows->isEmpty()) {
                        throw ValidationException::withMessages([
                            'scope_type' => 'Tidak ada barang aktif yang dilacak stoknya pada cakupan yang dipilih.',
                        ]);
                    }

                    foreach ($scopedRows as $row) {
                        $unitCost = $this->resolveUnitCostFromScalar(
                            (float) $row->average_cost,
                            (float) $row->last_cost,
                            (float) $row->last_purchase_cost,
                        );

                        $insertRows[] = [
                            'id' => (string) Str::uuid(),
                            'stock_opname_id' => $opname->id,
                            'inventory_item_id' => (string) $row->id,
                            'system_qty' => (float) $row->current_stock,
                            'actual_qty' => null,
                            'difference_qty' => null,
                            'counted_at' => null,
                            'counted_by' => null,
                            'live_system_qty_at_approval' => null,
                            'concurrent_movement_delta' => 0,
                            'late_pre_count_delta' => 0,
                            'unit_cost_applied' => null,
                            'estimated_unit_cost' => $unitCost,
                            'financial_impact' => null,
                            'updated_at' => $now,
                        ];
                    }
                }

                $this->bulkInsertItems($insertRows);
                $this->recalculateHeaderCounters($opname, incrementVersion: false);

                $this->activityLog->log($opname, 'created', $creator, [
                    'mode' => StockOpnameMode::MANAGED->value,
                    'scope_type' => $scope->value,
                    'auto_froze_outlet' => $didAutoFreeze,
                    'total_items' => count($insertRows),
                ]);

                return $opname->fresh();
            });
        });
    }

    /**
     * Legacy-compatible entry point (creates an InProgress session with server-authoritative snapshots).
     *
     * @param  array<string, mixed>  $data
     */
    public function createOpname(array $data, User $creator): StockOpname
    {
        return $this->runWithActiveSessionConstraintGuard(function () use ($data, $creator): StockOpname {
            return DB::transaction(function () use ($data, $creator): StockOpname {
                $outletId = (string) $data['outlet_id'];
                $outlet = $this->lockOutletAndAssertNoActiveSession((string) $creator->business_id, $outletId);
                $now = now();

                $itemsInput = $this->normalizeItemsInput($data['items'] ?? []);
                $itemIds = array_keys($itemsInput);
                if ($itemIds !== []) {
                    $this->assertItemsBelongToBusiness((string) $creator->business_id, $itemIds);
                }

                $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);

                $opname = StockOpname::create([
                    'business_id' => $creator->business_id,
                    'outlet_id' => $outlet->id,
                    'opname_number' => $this->generateOpnameNumber((string) $creator->business_id),
                    'status' => StockOpnameStatus::InProgress,
                    'opname_mode' => $data['opname_mode'] ?? StockOpnameMode::MANAGED,
                    'scope_type' => $data['scope_type'] ?? StockOpnameScope::CUSTOM,
                    'is_blind_count' => (bool) ($data['is_blind_count'] ?? false),
                    'snapshot_at' => $now,
                    'auto_froze_outlet' => false,
                    'version' => 1,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $creator->id,
                ]);

                $insertRows = [];
                foreach ($itemsInput as $invItemId => $row) {
                    $balance = $lockedBalances->get($invItemId);
                    $systemQty = (float) ($balance?->current_stock ?? 0.0);
                    $actualQty = $row['actual_qty'] !== null ? (float) $row['actual_qty'] : $systemQty;
                    $diff = $actualQty - $systemQty;
                    $unitCost = $this->resolveUnitCost($balance);

                    $insertRows[] = [
                        'id' => (string) Str::uuid(),
                        'stock_opname_id' => $opname->id,
                        'inventory_item_id' => $invItemId,
                        'system_qty' => $systemQty,
                        'actual_qty' => $actualQty,
                        'difference_qty' => $diff,
                        'counted_at' => $now,
                        'counted_by' => $creator->id,
                        'live_system_qty_at_approval' => null,
                        'concurrent_movement_delta' => 0,
                        'late_pre_count_delta' => 0,
                        'unit_cost_applied' => null,
                        'estimated_unit_cost' => $unitCost,
                        'financial_impact' => round($diff * $unitCost, 2),
                        'updated_at' => $now,
                    ];
                }

                $this->bulkInsertItems($insertRows);
                $this->recalculateHeaderCounters($opname, incrementVersion: false);

                $this->activityLog->log($opname, 'created', $creator);

                return $opname->fresh();
            });
        });
    }

    /**
     * Delta-save item physical counts for an InProgress opname session.
     * Captures exact committed server snapshot (S0) and counted_at timestamp per touched item.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function saveItemCounts(
        StockOpname $opname,
        array $rows,
        User $actor,
        ?int $expectedVersion = null,
        ?string $notes = null,
        bool $allowAutoAdd = false,
    ): StockOpname {
        return DB::transaction(function () use ($opname, $rows, $actor, $expectedVersion, $notes, $allowAutoAdd): StockOpname {
            $lockedOpname = $this->lockOpnameForMutation((string) $actor->business_id, (string) $opname->id, $expectedVersion);

            if ($lockedOpname->status !== StockOpnameStatus::InProgress) {
                abort(403, 'Hanya opname berstatus Sedang Dihitung yang dapat diperbarui.');
            }

            if ($notes !== null) {
                $lockedOpname->notes = $notes;
            }

            $normalized = $this->normalizeItemsInput($rows, allowNullActual: true);
            if ($normalized !== []) {
                $itemIds = array_keys($normalized);
                $this->assertItemsBelongToBusiness((string) $actor->business_id, $itemIds);

                $existingIds = StockOpnameItem::query()
                    ->where('stock_opname_id', $lockedOpname->id)
                    ->whereIn('inventory_item_id', $itemIds)
                    ->pluck('id', 'inventory_item_id')
                    ->all();

                if (! $allowAutoAdd && count($existingIds) !== count($itemIds)) {
                    $missingIds = array_values(array_diff($itemIds, array_keys($existingIds)));
                    throw ValidationException::withMessages([
                        'items' => 'Terdapat '.count($missingIds).' barang yang tidak terdaftar dalam sesi opname ini.',
                    ]);
                }

                $outlet = $lockedOpname->outlet ?? Outlet::findOrFail($lockedOpname->outlet_id);
                // Lock balances in deterministic order so S0 is 100% committed and race-free.
                $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);
                $now = now();

                $upsertRows = [];
                foreach ($normalized as $invItemId => $row) {
                    $balance = $lockedBalances->get($invItemId);
                    $systemQty = (float) ($balance?->current_stock ?? 0.0);
                    $unitCost = $this->resolveUnitCost($balance);
                    $hasActual = $row['actual_qty'] !== null;
                    $actualQty = $hasActual ? (float) $row['actual_qty'] : null;
                    $diff = $hasActual ? ($actualQty - $systemQty) : null;

                    $upsertRows[] = [
                        'id' => $existingIds[$invItemId] ?? (string) Str::uuid(),
                        'stock_opname_id' => $lockedOpname->id,
                        'inventory_item_id' => $invItemId,
                        'system_qty' => $systemQty,
                        'actual_qty' => $actualQty,
                        'difference_qty' => $diff,
                        'counted_at' => $hasActual ? $now : null,
                        'counted_by' => $hasActual ? $actor->id : null,
                        'live_system_qty_at_approval' => null,
                        'concurrent_movement_delta' => 0,
                        'late_pre_count_delta' => 0,
                        'unit_cost_applied' => null,
                        'estimated_unit_cost' => $unitCost,
                        'financial_impact' => $hasActual ? round($diff * $unitCost, 2) : null,
                        'updated_at' => $now,
                    ];
                }

                $this->bulkUpsertItems($upsertRows, [
                    'system_qty',
                    'actual_qty',
                    'difference_qty',
                    'counted_at',
                    'counted_by',
                    'live_system_qty_at_approval',
                    'concurrent_movement_delta',
                    'late_pre_count_delta',
                    'estimated_unit_cost',
                    'financial_impact',
                    'updated_at',
                ]);
            }

            $lockedOpname->save();
            $this->recalculateHeaderCounters($lockedOpname, incrementVersion: true);

            $this->activityLog->log($lockedOpname, 'progress_saved', $actor, [
                'updated_count' => count($normalized),
            ]);

            return $lockedOpname->fresh();
        });
    }

    /**
     * Add one or more tracked items to an InProgress session (server-authoritative snapshot, skips duplicates).
     *
     * @param  array<int, string>  $itemIds
     * @return array{opname: StockOpname, added_count: int}
     */
    public function addSessionItems(StockOpname $opname, array $itemIds, User $actor, ?int $expectedVersion = null): array
    {
        return DB::transaction(function () use ($opname, $itemIds, $actor, $expectedVersion): array {
            $lockedOpname = $this->lockOpnameForMutation((string) $actor->business_id, (string) $opname->id, $expectedVersion);

            if ($lockedOpname->status !== StockOpnameStatus::InProgress) {
                abort(403, 'Hanya opname berstatus Sedang Dihitung yang dapat ditambah barang.');
            }

            $uniqueIds = array_values(array_unique(array_filter(array_map('strval', $itemIds))));
            if ($uniqueIds === []) {
                return ['opname' => $lockedOpname, 'added_count' => 0];
            }

            $this->assertItemsBelongToBusiness((string) $actor->business_id, $uniqueIds);

            $alreadyIds = StockOpnameItem::query()
                ->where('stock_opname_id', $lockedOpname->id)
                ->whereIn('inventory_item_id', $uniqueIds)
                ->pluck('inventory_item_id')
                ->all();

            $newIds = array_values(array_diff($uniqueIds, $alreadyIds));
            if ($newIds === []) {
                return ['opname' => $lockedOpname, 'added_count' => 0];
            }

            $outlet = $lockedOpname->outlet ?? Outlet::findOrFail($lockedOpname->outlet_id);
            $balances = $this->stockAvailabilityService->lockBalances($outlet, $newIds);
            $now = now();

            $insertRows = [];
            foreach ($newIds as $invItemId) {
                $bal = $balances->get($invItemId);
                $insertRows[] = [
                    'id' => (string) Str::uuid(),
                    'stock_opname_id' => $lockedOpname->id,
                    'inventory_item_id' => $invItemId,
                    'system_qty' => (float) ($bal?->current_stock ?? 0.0),
                    'actual_qty' => null,
                    'difference_qty' => null,
                    'counted_at' => null,
                    'counted_by' => null,
                    'live_system_qty_at_approval' => null,
                    'concurrent_movement_delta' => 0,
                    'late_pre_count_delta' => 0,
                    'unit_cost_applied' => null,
                    'estimated_unit_cost' => $this->resolveUnitCost($bal),
                    'financial_impact' => null,
                    'updated_at' => $now,
                ];
            }

            $this->bulkInsertItems($insertRows);
            $this->recalculateHeaderCounters($lockedOpname, incrementVersion: true);

            return ['opname' => $lockedOpname->fresh(), 'added_count' => count($insertRows)];
        });
    }

    /**
     * Remove a single item from an InProgress opname session.
     */
    public function removeSessionItem(StockOpname $opname, string $inventoryItemId, User $actor, ?int $expectedVersion = null): StockOpname
    {
        return DB::transaction(function () use ($opname, $inventoryItemId, $actor, $expectedVersion): StockOpname {
            $lockedOpname = $this->lockOpnameForMutation((string) $actor->business_id, (string) $opname->id, $expectedVersion);

            if ($lockedOpname->status !== StockOpnameStatus::InProgress) {
                abort(403, 'Hanya opname berstatus Sedang Dihitung yang dapat menghapus barang.');
            }

            StockOpnameItem::query()
                ->where('stock_opname_id', $lockedOpname->id)
                ->where('inventory_item_id', $inventoryItemId)
                ->delete();

            $this->recalculateHeaderCounters($lockedOpname, incrementVersion: true);

            return $lockedOpname->fresh();
        });
    }

    /**
     * Read-only Live Reconciliation Preview before finalizing or approving a session.
     * Classifies post-count movements vs late-arriving offline POS pre-count movements,
     * checks physical stock deficits vs reserved_stock warnings, and flags zero-cost surpluses.
     *
     * @return array<string, mixed>
     */
    public function previewReconciliation(StockOpname $opname, User $viewer): array
    {
        $opname->loadMissing(['outlet.business', 'items.inventoryItem.uom:id,name,code', 'items.inventoryItem.productItem:id,sku']);
        $outlet = $opname->outlet;
        $business = $outlet?->business ?? $viewer->business;
        $canViewHpp = $business?->canUserViewOpnameHpp($viewer) ?? false;

        $allItemIds = $opname->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
        $balances = $allItemIds !== []
            ? InventoryBalance::query()
                ->where('business_id', $business->id)
                ->where('outlet_id', $outlet->id)
                ->whereIn('inventory_item_id', $allItemIds)
                ->get()
                ->keyBy('inventory_item_id')
            : collect();

        $recon = $this->computeLiveReconciliation($opname, $balances, includeMovementBreakdown: true);
        $uncountedCount = $recon['uncounted_count'];
        $totalCount = $opname->items->count();
        $countedCount = $totalCount - $uncountedCount;

        $driftedItems = [];
        foreach ($recon['drifted_items'] as $entry) {
            $item = [
                'inventory_item_id' => $entry['inventory_item_id'],
                'name' => $entry['name'],
                'sku' => $entry['sku'],
                'uom' => $entry['uom'],
                'counted_at' => $entry['counted_at'],
                'system_qty_at_count' => $entry['system_qty_at_count'],
                'actual_qty' => $entry['actual_qty'],
                'late_pre_count_delta' => $entry['late_pre_count_delta'],
                'adjusted_system_qty' => $entry['adjusted_system_qty'],
                'concurrent_movement_delta' => $entry['concurrent_movement_delta'],
                'live_system_qty' => $entry['live_system_qty'],
                'effective_diff' => $entry['effective_diff'],
                'projected_final_stock' => $entry['projected_final_stock'],
                'movements_breakdown' => $entry['movements_breakdown'],
            ];
            $driftedItems[] = $item;
        }

        return [
            'opname_id' => (string) $opname->id,
            'opname_number' => (string) $opname->opname_number,
            'version' => (int) ($opname->version ?? 1),
            'total_items' => $totalCount,
            'counted_items' => $countedCount,
            'uncounted_items' => $uncountedCount,
            'can_finalize' => $totalCount > 0 && $uncountedCount === 0,
            'matched_items' => $recon['matched_count'],
            'variance_items' => $recon['variance_count'],
            'total_surplus' => round($recon['total_surplus'], 4),
            'total_shortage' => round($recon['total_shortage'], 4),
            'can_view_hpp' => $canViewHpp,
            'net_financial_impact' => $canViewHpp ? round($recon['net_financial_impact'], 2) : null,
            'zero_cost_surplus_count' => $canViewHpp ? $recon['zero_cost_surplus_count'] : 0,
            'drifted_count' => count($driftedItems),
            'late_sync_count' => $recon['late_sync_count'],
            'drifted_items' => array_slice($driftedItems, 0, 100),
            'reservation_warnings' => array_slice($recon['reservation_warnings'], 0, 50),
            'reservation_warning_count' => count($recon['reservation_warnings']),
            'is_blind_count' => (bool) $opname->is_blind_count,
            'auto_froze_outlet' => (bool) $opname->auto_froze_outlet,
            'requires_supervision' => $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_opname')
                && ! $this->inventorySodService->canBypass($business, $viewer),
        ];
    }

    /**
     * Finalize a Managed Opname session (requires all items counted).
     * Posts immediately if flexible/bypass, otherwise moves to PendingApproval.
     */
    public function finalizeSession(
        StockOpname $opname,
        User $actor,
        ?int $expectedVersion = null,
        ?string $notes = null,
    ): StockOpname {
        return DB::transaction(function () use ($opname, $actor, $expectedVersion, $notes): StockOpname {
            $lockedOpname = $this->lockOpnameForMutation((string) $actor->business_id, (string) $opname->id, $expectedVersion);

            if ($lockedOpname->status !== StockOpnameStatus::InProgress) {
                abort(403, 'Hanya opname berstatus Sedang Dihitung yang dapat difinalisasi.');
            }

            if ($notes !== null) {
                $lockedOpname->notes = $notes;
                $lockedOpname->save();
            }

            $totalCount = StockOpnameItem::query()->where('stock_opname_id', $lockedOpname->id)->count();
            if ($totalCount === 0) {
                throw ValidationException::withMessages([
                    'items' => 'Minimal 1 barang harus ada dalam sesi opname sebelum difinalisasi.',
                ]);
            }

            $uncountedCount = StockOpnameItem::query()
                ->where('stock_opname_id', $lockedOpname->id)
                ->whereNull('actual_qty')
                ->count();

            if ($uncountedCount > 0) {
                throw ValidationException::withMessages([
                    'items' => "Masih ada {$uncountedCount} barang yang belum dihitung. Lengkapi hasil fisik atau hapus barang yang tidak termasuk sesi ini.",
                ]);
            }

            $lockedOpname->load(['outlet.business', 'items.inventoryItem.uom']);
            $business = $lockedOpname->outlet?->business ?? $actor->business;

            $requiresSupervision = $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_opname')
                && ! $this->inventorySodService->canBypass($business, $actor);

            if ($requiresSupervision) {
                $lockedOpname->update([
                    'status' => StockOpnameStatus::PendingApproval,
                    'submitted_by' => $actor->id,
                    'submitted_at' => now(),
                    'version' => (int) $lockedOpname->version + 1,
                ]);
                $this->activityLog->log($lockedOpname, 'submitted', $actor);

                return $lockedOpname->fresh();
            }

            return $this->executePosting($lockedOpname, $actor);
        });
    }

    /**
     * Backward-compatible update entry point (saves progress or submits/completes).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateOpname(StockOpname $opname, array $data, User $updater, ?bool $isFinalSubmission = null): StockOpname
    {
        return DB::transaction(function () use ($opname, $data, $updater, $isFinalSubmission): StockOpname {
            $expectedVersion = isset($data['expected_version']) ? (int) $data['expected_version'] : null;
            $lockedOpname = $this->lockOpnameForMutation((string) $updater->business_id, (string) $opname->id, $expectedVersion);

            if ($lockedOpname->status !== StockOpnameStatus::InProgress) {
                abort(403, 'Hanya opname berstatus In Progress yang dapat diubah.');
            }

            $isFinal = $isFinalSubmission ?? (isset($data['is_final']) ? (bool) $data['is_final'] : true);

            if (isset($data['notes'])) {
                $lockedOpname->update(['notes' => $data['notes']]);
            }

            if (isset($data['items']) && is_array($data['items'])) {
                $lockedOpname = $this->saveItemCounts(
                    opname: $lockedOpname,
                    rows: $data['items'],
                    actor: $updater,
                    expectedVersion: (int) $lockedOpname->version,
                    notes: $data['notes'] ?? null,
                    allowAutoAdd: true,
                );
            }

            if (! $isFinal) {
                return $lockedOpname->fresh();
            }

            return $this->finalizeSession($lockedOpname, $updater, (int) $lockedOpname->version);
        });
    }

    /**
     * Approve & post a Stock Opname (supports both PendingApproval and direct InProgress bypass).
     *
     * @param  array<string, mixed>  $data
     */
    public function completeOpname(StockOpname $opname, array $data, User $approver): StockOpname
    {
        return DB::transaction(function () use ($opname, $data, $approver): StockOpname {
            $expectedVersion = isset($data['expected_version']) ? (int) $data['expected_version'] : null;
            $lockedOpname = $this->lockOpnameForMutation((string) $approver->business_id, (string) $opname->id, $expectedVersion);

            if (! in_array($lockedOpname->status, [StockOpnameStatus::PendingApproval, StockOpnameStatus::InProgress], true)) {
                abort(403, 'Opname harus dalam status Menunggu Persetujuan atau Sedang Berjalan.');
            }

            $this->inventorySodService->assertCanApproveOpname($lockedOpname, $approver);

            $lockedOpname->load(['outlet.business', 'items.inventoryItem.uom']);
            $outlet = $lockedOpname->outlet;

            // Optional backward-compatible items update during approval (only if caller passes items)
            if (isset($data['items']) && is_array($data['items']) && $data['items'] !== []) {
                $normalized = $this->normalizeItemsInput($data['items'], allowNullActual: false);
                $itemIds = array_keys($normalized);
                $this->assertItemsBelongToBusiness((string) $approver->business_id, $itemIds);

                $existingMap = $lockedOpname->items->keyBy('inventory_item_id');
                $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);
                $now = now();

                $upsertRows = [];
                foreach ($normalized as $invItemId => $row) {
                    $existing = $existingMap->get($invItemId);
                    $bal = $lockedBalances->get($invItemId);
                    // Preserve original server snapshot if item already existed; otherwise read server locked balance.
                    $systemQty = $existing ? (float) $existing->system_qty : (float) ($bal?->current_stock ?? 0.0);
                    $actualQty = (float) ($row['actual_qty'] ?? $systemQty);
                    $diff = $actualQty - $systemQty;
                    $unitCost = $this->resolveUnitCost($bal);

                    $upsertRows[] = [
                        'id' => $existing ? (string) $existing->id : (string) Str::uuid(),
                        'stock_opname_id' => $lockedOpname->id,
                        'inventory_item_id' => $invItemId,
                        'system_qty' => $systemQty,
                        'actual_qty' => $actualQty,
                        'difference_qty' => $diff,
                        'counted_at' => $existing?->counted_at ?? $lockedOpname->snapshot_at ?? $now,
                        'counted_by' => $existing?->counted_by ?? $approver->id,
                        'live_system_qty_at_approval' => null,
                        'concurrent_movement_delta' => 0,
                        'late_pre_count_delta' => 0,
                        'unit_cost_applied' => null,
                        'estimated_unit_cost' => $unitCost,
                        'financial_impact' => round($diff * $unitCost, 2),
                        'updated_at' => $now,
                    ];
                }

                $this->bulkUpsertItems($upsertRows, [
                    'system_qty',
                    'actual_qty',
                    'difference_qty',
                    'counted_at',
                    'counted_by',
                    'estimated_unit_cost',
                    'financial_impact',
                    'updated_at',
                ]);

                $lockedOpname->load('items.inventoryItem.uom');

                return $this->executePosting($lockedOpname, $approver, $lockedBalances);
            }

            return $this->executePosting($lockedOpname, $approver);
        });
    }

    /**
     * Reject a PendingApproval opname and release auto-freeze if owned by this session.
     *
     * @param  array<string, mixed>  $data
     */
    public function rejectOpname(StockOpname $opname, array $data, User $rejecter): StockOpname
    {
        return DB::transaction(function () use ($opname, $data, $rejecter): StockOpname {
            $lockedOpname = $this->lockOpnameForMutation((string) $rejecter->business_id, (string) $opname->id);

            if ($lockedOpname->status !== StockOpnameStatus::PendingApproval) {
                abort(403, 'Opname harus dalam status Menunggu Persetujuan untuk ditolak.');
            }

            $this->inventorySodService->assertCanApproveOpname($lockedOpname, $rejecter);

            $lockedOpname->status = StockOpnameStatus::Rejected;
            $lockedOpname->rejected_by = $rejecter->id;
            $lockedOpname->rejected_at = now();
            $lockedOpname->rejection_reason = $data['notes'] ?? null;
            $lockedOpname->approved_by = null;
            $lockedOpname->approved_at = null;
            $lockedOpname->version = (int) $lockedOpname->version + 1;
            $lockedOpname->save();

            $this->releaseAutoFreezeIfOwned($lockedOpname, $rejecter);

            $this->activityLog->log($lockedOpname, 'rejected', $rejecter, ['notes' => $data['notes'] ?? null]);

            return $lockedOpname->fresh();
        });
    }

    /**
     * Reopen a rejected stock opname back to InProgress (checks 1 active session per outlet
     * and re-applies auto-freeze if this session originally owned it).
     */
    public function reopenRejectedOpname(StockOpname $opname, User $actor): StockOpname
    {
        return $this->runWithActiveSessionConstraintGuard(function () use ($opname, $actor): StockOpname {
            return DB::transaction(function () use ($opname, $actor): StockOpname {
                $outlet = $this->lockOutletAndAssertNoActiveSession(
                    (string) $actor->business_id,
                    (string) $opname->outlet_id,
                    ignoreOpnameId: (string) $opname->id,
                );

                $lockedOpname = $this->lockOpnameForMutation((string) $actor->business_id, (string) $opname->id);

                if ($lockedOpname->status !== StockOpnameStatus::Rejected) {
                    abort(403, 'Hanya stock opname berstatus Ditolak yang dapat dibuka ulang untuk revisi.');
                }

                $this->inventorySodService->assertCanEditRejectedDocument(
                    $actor,
                    $lockedOpname->created_by,
                    PermissionEnum::INVENTORY_OPNAME_CREATE,
                    PermissionEnum::INVENTORY_OPNAME_UPDATE,
                    $lockedOpname->business ?? $actor->business,
                );

                $lockedOpname->status = StockOpnameStatus::InProgress;
                $lockedOpname->rejected_by = null;
                $lockedOpname->rejected_at = null;
                $lockedOpname->rejection_reason = null;
                $lockedOpname->approved_by = null;
                $lockedOpname->approved_at = null;
                $lockedOpname->version = (int) $lockedOpname->version + 1;
                $lockedOpname->save();

                if ($lockedOpname->auto_froze_outlet && ! $outlet->is_stock_frozen) {
                    $this->stockFreezeService->freeze($outlet, $actor);
                }

                $this->activityLog->log($lockedOpname, 'reopened_for_revision', $actor);

                return $lockedOpname->fresh();
            });
        });
    }

    /**
     * Permanently delete an InProgress or Rejected stock opname and release auto-freeze if owned.
     */
    public function deleteOpname(StockOpname $opname, User $actor): void
    {
        DB::transaction(function () use ($opname, $actor): void {
            $lockedOpname = $this->lockOpnameForMutation((string) $actor->business_id, (string) $opname->id);
            $isRejected = $lockedOpname->status === StockOpnameStatus::Rejected;

            if (! in_array($lockedOpname->status, [StockOpnameStatus::InProgress, StockOpnameStatus::Rejected], true)) {
                throw new \DomainException('Hanya sesi opname yang sedang berjalan atau ditolak yang dapat dihapus.');
            }

            if ($isRejected) {
                $this->inventorySodService->assertCanDeleteRejectedDocument(
                    $actor,
                    $lockedOpname->created_by,
                    PermissionEnum::INVENTORY_OPNAME_CREATE,
                    PermissionEnum::INVENTORY_OPNAME_DELETE,
                    $lockedOpname->business ?? $actor->business,
                );
            }

            $this->releaseAutoFreezeIfOwned($lockedOpname, $actor);

            $this->activityLog->log($lockedOpname, 'deleted', $actor);
            $lockedOpname->items()->delete();
            $lockedOpname->delete();
        });
    }

    /**
     * Symmetric reversal (void) of an approved stock opname (restores both qty and P&L net to 0).
     * Blocked if a newer Approved opname exists for any overlapping SKU at the same outlet.
     */
    public function voidOpname(StockOpname $opname, User $voider, ?string $reason = null): StockOpname
    {
        return DB::transaction(function () use ($opname, $voider, $reason): StockOpname {
            $lockedOpname = $this->lockOpnameForMutation((string) $voider->business_id, (string) $opname->id);

            if ($lockedOpname->status !== StockOpnameStatus::Approved) {
                throw new \DomainException('Hanya stock opname berstatus Selesai yang dapat dibatalkan (void).');
            }

            $lockedOpname->load(['outlet.business', 'items.inventoryItem.uom']);
            $outlet = $lockedOpname->outlet;
            $business = $outlet?->business ?? $voider->business;

            $this->stockFreezeService->assertNotFrozen($outlet);
            $this->assertNoNewerApprovedOpnameForVoid($lockedOpname);

            $originalMovements = InventoryMovement::query()
                ->where('business_id', $business->id)
                ->where('reference_type', StockOpname::class)
                ->where('reference_id', $lockedOpname->id)
                ->get(['inventory_item_id', 'movement_type', 'qty_change', 'unit_cost', 'total_cost', 'pnl_effect_amount'])
                ->groupBy('inventory_item_id');

            $allItemIds = $lockedOpname->items->pluck('inventory_item_id')->filter()->values()->all();
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $allItemIds);

            $voidDemands = [];
            foreach ($lockedOpname->items as $opnameItem) {
                $diffQty = (float) ($opnameItem->difference_qty ?? 0.0);
                if ($diffQty > self::EPSILON && $opnameItem->inventory_item_id) {
                    $voidDemands[] = new StockDemandItem(
                        inventoryItemId: (string) $opnameItem->inventory_item_id,
                        qty: $diffQty,
                        name: (string) ($opnameItem->inventoryItem?->name ?? 'Barang'),
                        uomName: $opnameItem->inventoryItem?->uom?->name,
                        trackInventory: true,
                    );
                }
            }

            if ($voidDemands !== []) {
                $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                    outlet: $outlet,
                    demands: $voidDemands,
                    lock: true,
                    preloadedBalances: $lockedBalances,
                    respectNegativeSetting: true,
                    errorPrefix: 'Stock opname tidak dapat dibatalkan karena stok fisik tidak mencukupi',
                    ignoreReserved: true,
                );
            }

            $reasonSuffix = $reason ? ' - Alasan: '.$reason : '';

            foreach ($lockedOpname->items as $opnameItem) {
                $diffQty = (float) ($opnameItem->difference_qty ?? 0.0);
                if (abs($diffQty) <= self::EPSILON) {
                    continue;
                }

                $invItem = $opnameItem->inventoryItem;
                $balance = $lockedBalances->get($opnameItem->inventory_item_id);
                $origMov = ($originalMovements->get($opnameItem->inventory_item_id) ?? collect())->first();
                $origPnl = (float) ($origMov?->pnl_effect_amount ?? 0.0);

                if ($diffQty > self::EPSILON) {
                    $this->costingService->recordOutgoingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: $diffQty,
                        movementType: InventoryMovementType::OpnameVoidSurplus,
                        reference: $lockedOpname,
                        description: 'Void Surplus Opname: '.$lockedOpname->opname_number.$reasonSuffix,
                        user: $voider,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OperatingPnl,
                        pnlEffectAmount: -$origPnl,
                    );
                } else {
                    $unitCost = (float) ($origMov?->unit_cost ?? $opnameItem->unit_cost_applied ?? $this->resolveUnitCost($balance));
                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: abs($diffQty),
                        unitCost: $unitCost,
                        movementType: InventoryMovementType::OpnameVoidDeficit,
                        reference: $lockedOpname,
                        description: 'Void Defisit Opname: '.$lockedOpname->opname_number.$reasonSuffix,
                        user: $voider,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OperatingPnl,
                        pnlEffectAmount: -$origPnl,
                    );
                }
            }

            $lockedOpname->update([
                'status' => StockOpnameStatus::Voided,
                'voided_at' => now(),
                'voided_by' => $voider->id,
                'void_reason' => $reason,
                'version' => (int) $lockedOpname->version + 1,
            ]);

            $this->activityLog->log($lockedOpname, 'voided', $voider, ['reason' => $reason]);

            return $lockedOpname->fresh();
        });
    }

    // ── Core DRY Posting & Live Reconciliation Engines ───────────────

    /**
     * Single atomic posting engine shared by Quick 1-Step, Managed Direct Finalize, and Supervisor Approve.
     *
     * @param  Collection<string, InventoryBalance>|null  $preloadedBalances
     */
    private function executePosting(
        StockOpname $opname,
        User $approver,
        ?Collection $preloadedBalances = null,
    ): StockOpname {
        $outlet = $opname->outlet;
        $business = $outlet?->business ?? $approver->business;

        $itemIds = $opname->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
        $lockedBalances = $preloadedBalances ?? $this->stockAvailabilityService->lockBalances($outlet, $itemIds);

        $recon = $this->computeLiveReconciliation($opname, $lockedBalances, includeMovementBreakdown: false);

        if ($recon['uncounted_count'] > 0) {
            throw ValidationException::withMessages([
                'items' => "Masih ada {$recon['uncounted_count']} barang yang belum dihitung.",
            ]);
        }

        // Physical stock check (ignores reserved_stock per design decision E2)
        $outgoingDemands = [];
        foreach ($opname->items as $opnameItem) {
            $meta = $recon['by_item_id'][$opnameItem->inventory_item_id];
            $effectiveDiff = (float) $meta['effective_diff'];
            if ($effectiveDiff < -self::EPSILON) {
                $outgoingDemands[] = new StockDemandItem(
                    inventoryItemId: (string) $opnameItem->inventory_item_id,
                    qty: abs($effectiveDiff),
                    name: (string) ($opnameItem->inventoryItem?->name ?? 'Barang'),
                    uomName: $opnameItem->inventoryItem?->uom?->name,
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
                errorPrefix: 'Stok tidak mencukupi untuk menyelesaikan rekonsiliasi stock opname',
                ignoreReserved: true,
            );
        }

        $now = now();
        $upsertRows = [];
        $netFinancialImpact = 0.0;

        foreach ($opname->items as $opnameItem) {
            $invItemId = (string) $opnameItem->inventory_item_id;
            $invItem = $opnameItem->inventoryItem;
            $balance = $lockedBalances->get($invItemId);
            $meta = $recon['by_item_id'][$invItemId];
            $diffQty = (float) $meta['effective_diff'];
            $unitCostApplied = null;
            $financialImpact = 0.0;

            // Costing ONLY runs for items with non-zero variance (massive speedup on full-outlet counts)
            if ($diffQty > self::EPSILON) {
                $unitCostApplied = $this->resolveUnitCost($balance);

                $this->costingService->recordIncomingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    qty: $diffQty,
                    unitCost: $unitCostApplied,
                    movementType: InventoryMovementType::OpnameSurplus,
                    reference: $opname,
                    description: 'Selisih Lebih Opname: '.$opname->opname_number,
                    user: $approver,
                    preloadedBalance: $balance,
                    accountingImpact: InventoryAccountingImpact::OperatingPnl,
                );
                $financialImpact = round($diffQty * $unitCostApplied, 2);
            } elseif ($diffQty < -self::EPSILON) {
                $outResult = $this->costingService->recordOutgoingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    qty: abs($diffQty),
                    movementType: InventoryMovementType::OpnameDeficit,
                    reference: $opname,
                    description: 'Selisih Kurang Opname: '.$opname->opname_number,
                    user: $approver,
                    preloadedBalance: $balance,
                    accountingImpact: InventoryAccountingImpact::OperatingPnl,
                );
                $unitCostApplied = (float) $outResult['unit_cogs'];
                $financialImpact = round($diffQty * $unitCostApplied, 2);
            }

            $netFinancialImpact += $financialImpact;

            $upsertRows[] = [
                'id' => (string) $opnameItem->id,
                'stock_opname_id' => $opname->id,
                'inventory_item_id' => $invItemId,
                'system_qty' => (float) $opnameItem->system_qty,
                'actual_qty' => $opnameItem->actual_qty !== null ? (float) $opnameItem->actual_qty : null,
                'difference_qty' => $diffQty,
                'counted_at' => $opnameItem->counted_at,
                'counted_by' => $opnameItem->counted_by,
                'live_system_qty_at_approval' => (float) $meta['live_system_qty'],
                'concurrent_movement_delta' => (float) $meta['concurrent_movement_delta'],
                'late_pre_count_delta' => (float) $meta['late_pre_count_delta'],
                'unit_cost_applied' => $unitCostApplied,
                'estimated_unit_cost' => (float) ($unitCostApplied ?? $this->resolveUnitCost($balance)),
                'financial_impact' => $financialImpact,
                'updated_at' => $now,
            ];
        }

        $this->bulkUpsertItems($upsertRows, [
            'difference_qty',
            'live_system_qty_at_approval',
            'concurrent_movement_delta',
            'late_pre_count_delta',
            'unit_cost_applied',
            'estimated_unit_cost',
            'financial_impact',
            'updated_at',
        ]);

        $opname->status = StockOpnameStatus::Approved;
        $opname->approved_by = $approver->id;
        $opname->approved_at = $now;
        $opname->net_financial_impact = round($netFinancialImpact, 2);
        $opname->variance_items_count = $recon['variance_count'];
        $opname->total_items_count = $opname->items->count();
        $opname->counted_items_count = $opname->items->count();
        $opname->version = (int) $opname->version + 1;
        $opname->save();

        $this->releaseAutoFreezeIfOwned($opname, $approver);

        $this->activityLog->log($opname, 'approved', $approver, [
            'variance_items' => $recon['variance_count'],
            'net_financial_impact' => round($netFinancialImpact, 2),
            'late_sync_count' => $recon['late_sync_count'],
        ]);

        return $opname->fresh();
    }

    /**
     * DRY Per-Item Cut-Off Live Reconciliation engine.
     *
     * Exact identity:
     *   S0_adj         = S0 + late_pre_count_delta   (movements with effective_at <= counted_at < created_at)
     *   after_delta    = (S1 - S0) - late_pre_count_delta
     *   effective_diff = A0 - S0_adj
     *
     * @param  Collection<string, InventoryBalance>  $balances
     * @return array<string, mixed>
     */
    private function computeLiveReconciliation(
        StockOpname $opname,
        Collection $balances,
        bool $includeMovementBreakdown = false,
    ): array {
        $items = $opname->items;
        $itemIds = $items->pluck('inventory_item_id')->filter()->unique()->values()->all();

        $minCountedAt = null;
        $countedAtByItem = [];
        foreach ($items as $item) {
            if ($item->actual_qty === null) {
                continue;
            }
            $cutoff = $item->counted_at ?? $opname->snapshot_at;
            if ($cutoff !== null) {
                $cutoffCarbon = $cutoff instanceof Carbon ? $cutoff : Carbon::parse((string) $cutoff);
                $countedAtByItem[(string) $item->inventory_item_id] = $cutoffCarbon;
                if ($minCountedAt === null || $cutoffCarbon->lt($minCountedAt)) {
                    $minCountedAt = $cutoffCarbon;
                }
            }
        }

        // Single indexed query for movements recorded AFTER earliest counted_at
        $movementsByItem = collect();
        if ($minCountedAt !== null && $itemIds !== []) {
            $movementsByItem = InventoryMovement::query()
                ->where('business_id', $opname->business_id)
                ->where('outlet_id', $opname->outlet_id)
                ->whereIn('inventory_item_id', $itemIds)
                ->where('created_at', '>', $minCountedAt)
                ->get(['inventory_item_id', 'movement_type', 'qty_change', 'created_at', 'effective_at'])
                ->groupBy('inventory_item_id');
        }

        $byItemId = [];
        $driftedItems = [];
        $reservationWarnings = [];
        $uncountedCount = 0;
        $matchedCount = 0;
        $varianceCount = 0;
        $totalSurplus = 0.0;
        $totalShortage = 0.0;
        $netFinancialImpact = 0.0;
        $zeroCostSurplusCount = 0;
        $lateSyncCount = 0;

        foreach ($items as $item) {
            $invItemId = (string) $item->inventory_item_id;
            $balance = $balances->get($invItemId);
            $liveSystemQty = (float) ($balance?->current_stock ?? 0.0);
            $reservedStock = max(0.0, (float) ($balance?->reserved_stock ?? 0.0));
            $systemQtyAtCount = (float) ($item->system_qty ?? 0.0);
            $unitCost = $this->resolveUnitCost($balance);

            if ($item->actual_qty === null) {
                $uncountedCount++;
                $byItemId[$invItemId] = [
                    'live_system_qty' => $liveSystemQty,
                    'concurrent_movement_delta' => 0.0,
                    'late_pre_count_delta' => 0.0,
                    'effective_diff' => 0.0,
                ];

                continue;
            }

            $actualQty = (float) $item->actual_qty;
            $cutoff = $countedAtByItem[$invItemId] ?? null;

            $latePreCountDelta = 0.0;
            $postCountMovements = [];
            $latePreMovements = [];

            if ($cutoff !== null) {
                $itemMovs = $movementsByItem->get($invItemId) ?? collect();
                foreach ($itemMovs as $mov) {
                    $createdAt = $mov->created_at instanceof Carbon ? $mov->created_at : Carbon::parse((string) $mov->created_at);
                    if (! $createdAt->gt($cutoff)) {
                        continue;
                    }

                    $effectiveAt = $mov->effective_at
                        ? ($mov->effective_at instanceof Carbon ? $mov->effective_at : Carbon::parse((string) $mov->effective_at))
                        : $createdAt;
                    $qtyChange = (float) $mov->qty_change;

                    if ($effectiveAt->lte($cutoff)) {
                        $latePreCountDelta += $qtyChange;
                        if ($includeMovementBreakdown) {
                            $latePreMovements[] = $mov;
                        }
                    } elseif ($includeMovementBreakdown) {
                        $postCountMovements[] = $mov;
                    }
                }
            }

            $totalDelta = $liveSystemQty - $systemQtyAtCount;
            $adjustedSystemQty = $systemQtyAtCount + $latePreCountDelta;
            $afterDelta = $totalDelta - $latePreCountDelta;
            $effectiveDiff = $cutoff !== null
                ? ($actualQty - $adjustedSystemQty)
                : (float) ($item->difference_qty ?? ($actualQty - $systemQtyAtCount));
            $projectedFinalStock = $liveSystemQty + $effectiveDiff;

            if (abs($latePreCountDelta) > self::EPSILON) {
                $lateSyncCount++;
            }

            if (abs($effectiveDiff) <= self::EPSILON) {
                $matchedCount++;
            } else {
                $varianceCount++;
                if ($effectiveDiff > self::EPSILON) {
                    $totalSurplus += $effectiveDiff;
                    if ($unitCost <= 0.0) {
                        $zeroCostSurplusCount++;
                    }
                } else {
                    $totalShortage += abs($effectiveDiff);
                }
                $netFinancialImpact += round($effectiveDiff * $unitCost, 2);
            }

            $byItemId[$invItemId] = [
                'live_system_qty' => $liveSystemQty,
                'concurrent_movement_delta' => $afterDelta,
                'late_pre_count_delta' => $latePreCountDelta,
                'effective_diff' => $effectiveDiff,
            ];

            if ($includeMovementBreakdown) {
                $hasDrift = abs($totalDelta) > self::EPSILON || abs($latePreCountDelta) > self::EPSILON;
                if ($hasDrift) {
                    $breakdown = [];
                    foreach ($this->summarizeMovementsByType($latePreMovements) as $label => $sum) {
                        $breakdown[] = ['label' => $label, 'qty' => $sum, 'is_late_pre' => true];
                    }
                    foreach ($this->summarizeMovementsByType($postCountMovements) as $label => $sum) {
                        $breakdown[] = ['label' => $label, 'qty' => $sum, 'is_late_pre' => false];
                    }

                    $driftedItems[] = [
                        'inventory_item_id' => $invItemId,
                        'name' => (string) ($item->inventoryItem?->name ?? '-'),
                        'sku' => $item->inventoryItem?->productItem?->sku ?? $item->inventoryItem?->getAttribute('sku'),
                        'uom' => $item->inventoryItem?->uom?->name ?? 'Pcs',
                        'counted_at' => $cutoff?->toISOString(),
                        'system_qty_at_count' => $systemQtyAtCount,
                        'actual_qty' => $actualQty,
                        'late_pre_count_delta' => $latePreCountDelta,
                        'adjusted_system_qty' => $adjustedSystemQty,
                        'concurrent_movement_delta' => $afterDelta,
                        'live_system_qty' => $liveSystemQty,
                        'effective_diff' => $effectiveDiff,
                        'projected_final_stock' => $projectedFinalStock,
                        'movements_breakdown' => $breakdown,
                    ];
                }

                if ($effectiveDiff < -self::EPSILON && $reservedStock > self::EPSILON && $projectedFinalStock < $reservedStock - self::EPSILON) {
                    $reservationWarnings[] = [
                        'inventory_item_id' => $invItemId,
                        'name' => (string) ($item->inventoryItem?->name ?? '-'),
                        'sku' => $item->inventoryItem?->productItem?->sku ?? $item->inventoryItem?->getAttribute('sku'),
                        'uom' => $item->inventoryItem?->uom?->name ?? 'Pcs',
                        'projected_final_stock' => $projectedFinalStock,
                        'reserved_stock' => $reservedStock,
                    ];
                }
            }
        }

        return [
            'by_item_id' => $byItemId,
            'drifted_items' => $driftedItems,
            'reservation_warnings' => $reservationWarnings,
            'uncounted_count' => $uncountedCount,
            'matched_count' => $matchedCount,
            'variance_count' => $varianceCount,
            'total_surplus' => $totalSurplus,
            'total_shortage' => $totalShortage,
            'net_financial_impact' => $netFinancialImpact,
            'zero_cost_surplus_count' => $zeroCostSurplusCount,
            'late_sync_count' => $lateSyncCount,
        ];
    }

    /**
     * @param  array<int, InventoryMovement>  $movements
     * @return array<string, float>
     */
    private function summarizeMovementsByType(array $movements): array
    {
        $map = [];
        foreach ($movements as $mov) {
            $type = $mov->movement_type instanceof InventoryMovementType
                ? $mov->movement_type
                : InventoryMovementType::tryFrom((string) $mov->movement_type);
            $label = $type?->label() ?? (string) $mov->movement_type;
            $map[$label] = ($map[$label] ?? 0.0) + (float) $mov->qty_change;
        }

        return $map;
    }

    // ── Anti-Race, Bulk & Policy Helpers ─────────────────────────────

    private function lockOutletAndAssertNoActiveSession(
        string $businessId,
        string $outletId,
        ?string $ignoreOpnameId = null,
    ): Outlet {
        $outlet = Outlet::query()
            ->where('business_id', $businessId)
            ->where('id', $outletId)
            ->lockForUpdate()
            ->firstOrFail();

        $activeQuery = StockOpname::query()
            ->where('business_id', $businessId)
            ->where('outlet_id', $outlet->id)
            ->whereIn('status', StockOpnameStatus::activeValues());

        if ($ignoreOpnameId !== null) {
            $activeQuery->where('id', '!=', $ignoreOpnameId);
        }

        $active = $activeQuery->first(['id', 'opname_number', 'status']);
        if ($active) {
            throw ValidationException::withMessages([
                'outlet_id' => "Outlet \"{$outlet->name}\" sedang memiliki sesi opname aktif ({$active->opname_number} - {$active->status->label()}). Selesaikan atau batalkan sesi tersebut terlebih dahulu.",
            ]);
        }

        return $outlet;
    }

    private function lockOpnameForMutation(string $businessId, string $opnameId, ?int $expectedVersion = null): StockOpname
    {
        $opname = StockOpname::query()
            ->where('business_id', $businessId)
            ->where('id', $opnameId)
            ->lockForUpdate()
            ->firstOrFail();

        if ($expectedVersion !== null && (int) $opname->version !== $expectedVersion) {
            throw ValidationException::withMessages([
                'version' => 'Dokumen stock opname telah diperbarui oleh pengguna lain. Silakan muat ulang untuk melihat data terbaru.',
            ]);
        }

        return $opname;
    }

    /**
     * @param  array<int, string>  $itemIds
     * @return array<int, string>
     */
    private function assertItemsBelongToBusiness(string $businessId, array $itemIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('strval', $itemIds))));
        if ($uniqueIds === []) {
            return [];
        }

        $foundIds = InventoryItem::query()
            ->where('business_id', $businessId)
            ->whereIn('id', $uniqueIds)
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        if (count($foundIds) !== count($uniqueIds)) {
            throw ValidationException::withMessages([
                'items' => 'Terdapat barang inventori yang tidak ditemukan atau bukan milik bisnis ini.',
            ]);
        }

        return $foundIds;
    }

    private function assertNoNewerApprovedOpnameForVoid(StockOpname $opname): void
    {
        $itemIds = $opname->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
        if ($itemIds === []) {
            return;
        }

        $cutoff = $opname->approved_at ?? $opname->updated_at ?? $opname->created_at;

        $newer = DB::table('stock_opnames as so')
            ->join('stock_opname_items as soi', 'soi.stock_opname_id', '=', 'so.id')
            ->where('so.business_id', $opname->business_id)
            ->where('so.outlet_id', $opname->outlet_id)
            ->where('so.status', StockOpnameStatus::Approved->value)
            ->where('so.id', '!=', $opname->id)
            ->whereIn('soi.inventory_item_id', $itemIds)
            ->where(function ($q) use ($cutoff, $opname): void {
                $q->where('so.approved_at', '>', $cutoff)
                    ->orWhere(function ($sub) use ($cutoff, $opname): void {
                        $sub->where('so.approved_at', '=', $cutoff)
                            ->where('so.created_at', '>', $opname->created_at);
                    });
            })
            ->select('so.opname_number')
            ->first();

        if ($newer) {
            throw ValidationException::withMessages([
                'void' => "Tidak dapat membatalkan (Void) karena sudah ada stock opname lebih baru yang selesai ({$newer->opname_number}) pada SKU yang sama. Batalkan opname yang lebih baru terlebih dahulu.",
            ]);
        }
    }

    private function releaseAutoFreezeIfOwned(StockOpname $opname, User $actor): void
    {
        if (! $opname->auto_froze_outlet) {
            return;
        }

        $outlet = $opname->relationLoaded('outlet') && $opname->outlet
            ? $opname->outlet
            : Outlet::find($opname->outlet_id);

        if ($outlet && $outlet->is_stock_frozen) {
            $this->stockFreezeService->unfreeze($outlet, $actor);
        }
    }

    private function recalculateHeaderCounters(StockOpname $opname, bool $incrementVersion = true): void
    {
        $agg = DB::table('stock_opname_items')
            ->where('stock_opname_id', $opname->id)
            ->selectRaw('COUNT(*) as total_cnt, COUNT(actual_qty) as counted_cnt, SUM(CASE WHEN ABS(COALESCE(difference_qty, 0)) > ? THEN 1 ELSE 0 END) as variance_cnt, COALESCE(SUM(financial_impact), 0) as net_impact', [self::EPSILON])
            ->first();

        $updates = [
            'total_items_count' => (int) ($agg->total_cnt ?? 0),
            'counted_items_count' => (int) ($agg->counted_cnt ?? 0),
            'variance_items_count' => (int) ($agg->variance_cnt ?? 0),
            'net_financial_impact' => round((float) ($agg->net_impact ?? 0.0), 2),
        ];

        if ($incrementVersion) {
            $updates['version'] = (int) $opname->version + 1;
        }

        $opname->update($updates);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, array{inventory_item_id: string, actual_qty: ?float}>
     */
    private function normalizeItemsInput(array $items, bool $allowNullActual = true): array
    {
        $map = [];
        foreach ($items as $item) {
            if (! is_array($item) || empty($item['inventory_item_id'])) {
                continue;
            }
            $id = (string) $item['inventory_item_id'];
            $hasActual = array_key_exists('actual_qty', $item) && $item['actual_qty'] !== '' && $item['actual_qty'] !== null;
            if (! $hasActual && ! $allowNullActual) {
                continue;
            }
            $map[$id] = [
                'inventory_item_id' => $id,
                'actual_qty' => $hasActual ? (float) $item['actual_qty'] : null,
            ];
        }

        return $map;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function bulkInsertItems(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        foreach (array_chunk($rows, self::BULK_CHUNK_SIZE) as $chunk) {
            StockOpnameItem::insert($chunk);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $updateColumns
     */
    private function bulkUpsertItems(array $rows, array $updateColumns): void
    {
        if ($rows === []) {
            return;
        }

        foreach (array_chunk($rows, self::BULK_CHUNK_SIZE) as $chunk) {
            StockOpnameItem::upsert($chunk, ['stock_opname_id', 'inventory_item_id'], $updateColumns);
        }
    }

    private function resolveUnitCost(?InventoryBalance $balance): float
    {
        if (! $balance) {
            return 0.0;
        }

        return $this->resolveUnitCostFromScalar(
            (float) ($balance->average_cost ?? 0.0),
            (float) ($balance->last_cost ?? 0.0),
            (float) ($balance->last_purchase_cost ?? 0.0),
        );
    }

    private function resolveUnitCostFromScalar(float $avg, float $last, float $lastPurchase): float
    {
        if ($avg > 0.0) {
            return $avg;
        }
        if ($last > 0.0) {
            return $last;
        }

        return max(0.0, $lastPurchase);
    }

    private function generateOpnameNumber(string $businessId): string
    {
        return $this->numberService->generate(
            table: 'stock_opnames',
            column: 'opname_number',
            businessId: $businessId,
            prefix: 'OP',
            dateFormat: 'Ym',
            padLength: 3,
        );
    }

    /**
     * Convert PostgreSQL partial unique index violation into a clean 422 message.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runWithActiveSessionConstraintGuard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'uq_stock_opnames_active_outlet')) {
                throw ValidationException::withMessages([
                    'outlet_id' => 'Outlet ini sedang memiliki sesi opname aktif lain. Muat ulang halaman untuk melanjutkan sesi tersebut.',
                ]);
            }

            throw $e;
        }
    }
}
