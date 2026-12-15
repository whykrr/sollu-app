<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Helpers\SelectedOutlet;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Traits\HasQuantityFormatter;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StockQueryService
{
    use HasQuantityFormatter;

    /**
     * Whitelist sortable columns for single-outlet stock queries.
     *
     * @var array<string, string>
     */
    protected const SINGLE_SORT_COLUMNS = [
        'sku' => 'product_items.sku',
        'item_name' => 'item_name',
        'product_items.name' => 'item_name',
        'inventory_items.name' => 'item_name',
        'name' => 'item_name',
        'current_stock' => 'inventory_balances.current_stock',
        'minimum_stock' => 'inventory_balances.minimum_stock',
        'updated_at' => 'inventory_balances.updated_at',
    ];

    /**
     * Whitelist sortable columns for grouped multi-outlet stock queries.
     *
     * @var array<string, string>
     */
    protected const GROUPED_SORT_COLUMNS = [
        'sku' => 'product_items.sku',
        'item_name' => 'item_name',
        'product_items.name' => 'item_name',
        'inventory_items.name' => 'item_name',
        'name' => 'item_name',
        'current_stock' => 'current_stock',
        'updated_at' => 'updated_at',
    ];

    /**
     * Cost-sensitive sortable columns guarded by inventory.view_cost permission.
     *
     * @var array<string, string>
     */
    protected const COST_SORT_COLUMNS = [
        'last_purchase_cost' => 'last_purchase_cost',
        'average_cost' => 'average_cost',
    ];

    public function __construct(
        private readonly MovementReferenceResolver $referenceResolver,
    ) {}

    /**
     * Resolve active outlet IDs that the user is authorized to view.
     *
     * @return array<int, string>
     */
    public function resolveAccessibleOutletIds(User $user, ?string $effectiveOutletId = null): array
    {
        if ($effectiveOutletId !== null && $effectiveOutletId !== '') {
            return [$effectiveOutletId];
        }

        $outlets = SelectedOutlet::make($user)->getAccessibleOutletsList();
        $ids = [];

        foreach ($outlets as $outlet) {
            $id = is_array($outlet) ? ($outlet['id'] ?? null) : ($outlet->id ?? null);
            if ($id) {
                $ids[] = (string) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Determine whether listing should group items across multiple outlets.
     *
     * @param  array<int, string>  $accessibleOutletIds
     */
    public function isMultiOutletMode(?string $effectiveOutletId, array $accessibleOutletIds): bool
    {
        if ($effectiveOutletId !== null && $effectiveOutletId !== '') {
            return false;
        }

        return count($accessibleOutletIds) > 1;
    }

    /**
     * Compute KPI summary in a single database query.
     *
     * @param  array<int, string>  $accessibleOutletIds
     * @return array{total_item: int, total_nilai_stok: ?int, stok_menipis: int, stok_habis: int}
     */
    public function getSummary(
        string $businessId,
        array $accessibleOutletIds,
        bool $isMultiOutletMode,
        bool $canViewCost,
    ): array {
        if ($accessibleOutletIds === []) {
            return [
                'total_item' => 0,
                'total_nilai_stok' => $canViewCost ? 0 : null,
                'stok_menipis' => 0,
                'stok_habis' => 0,
            ];
        }

        $baseQuery = DB::table('inventory_balances')
            ->join('inventory_items', 'inventory_balances.inventory_item_id', '=', 'inventory_items.id')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->join('outlets', 'inventory_balances.outlet_id', '=', 'outlets.id')
            ->where('inventory_balances.business_id', $businessId)
            ->whereIn('inventory_balances.outlet_id', $accessibleOutletIds)
            ->where('outlets.is_active', true)
            ->where('inventory_items.is_active', true)
            ->where('product_items.track_inventory', true)
            ->where('product_items.is_active', true)
            ->whereNull('product_items.deleted_at');

        if ($isMultiOutletMode) {
            $kpiSelect = 'COUNT(DISTINCT inventory_balances.inventory_item_id) as total_items, '
                .'COUNT(DISTINCT CASE WHEN inventory_balances.current_stock > 0 AND inventory_balances.current_stock <= inventory_balances.minimum_stock THEN inventory_balances.inventory_item_id END) as stok_menipis, '
                .'COUNT(DISTINCT CASE WHEN inventory_balances.current_stock <= 0 THEN inventory_balances.inventory_item_id END) as stok_habis';
        } else {
            $kpiSelect = 'COUNT(*) as total_items, '
                .'COALESCE(SUM(CASE WHEN inventory_balances.current_stock > 0 AND inventory_balances.current_stock <= inventory_balances.minimum_stock THEN 1 ELSE 0 END), 0) as stok_menipis, '
                .'COALESCE(SUM(CASE WHEN inventory_balances.current_stock <= 0 THEN 1 ELSE 0 END), 0) as stok_habis';
        }

        if ($canViewCost) {
            $kpiSelect .= ', COALESCE(SUM(inventory_balances.total_value), 0) as total_nilai_stok';
        }

        $stats = $baseQuery->selectRaw($kpiSelect)->first();

        return [
            'total_item' => (int) ($stats->total_items ?? 0),
            'total_nilai_stok' => $canViewCost ? (int) round((float) ($stats->total_nilai_stok ?? 0)) : null,
            'stok_menipis' => (int) ($stats->stok_menipis ?? 0),
            'stok_habis' => (int) ($stats->stok_habis ?? 0),
        ];
    }

    /**
     * Resolve whitelisted sort column and direction from request.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function resolveSort(Request $request, bool $canViewCost, bool $isMultiOutletMode): array
    {
        $baseColumns = $isMultiOutletMode ? self::GROUPED_SORT_COLUMNS : self::SINGLE_SORT_COLUMNS;
        $allowedColumns = $canViewCost
            ? array_merge($baseColumns, self::COST_SORT_COLUMNS)
            : $baseColumns;

        $requestedSort = (string) $request->get('sort', 'item_name');
        $normalizedSort = array_key_exists($requestedSort, $allowedColumns) ? $requestedSort : 'item_name';
        $sortColumn = $allowedColumns[$normalizedSort] ?? 'item_name';
        $direction = strtolower((string) $request->get('direction', 'asc')) === 'desc' ? 'desc' : 'asc';

        return [$normalizedSort, $sortColumn, $direction];
    }

    /**
     * Paginate inventory stocks for index view.
     *
     * @param  array<int, string>  $accessibleOutletIds
     */
    public function paginateStocks(
        string $businessId,
        array $accessibleOutletIds,
        bool $isMultiOutletMode,
        Request $request,
        bool $canViewCost,
        int $perPage,
    ): LengthAwarePaginator {
        [$normalizedSort, $sortColumn, $direction] = $this->resolveSort($request, $canViewCost, $isMultiOutletMode);

        if ($accessibleOutletIds === []) {
            return new LengthAwarePaginator([], 0, $perPage);
        }

        $query = $this->buildFilteredQuery(
            $businessId,
            $accessibleOutletIds,
            $isMultiOutletMode,
            $request,
            $canViewCost
        );

        return $query
            ->orderBy($sortColumn, $direction)
            ->orderBy('inventory_items.id', 'asc')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (object $row): array => $this->formatStockRow($row, $isMultiOutletMode, $canViewCost));
    }

    /**
     * Fetch stock rows for PDF list export (capped at 1000 rows).
     *
     * @param  array<int, string>  $accessibleOutletIds
     * @return Collection<int, array<string, mixed>>
     */
    public function getStocksForPdfList(
        string $businessId,
        array $accessibleOutletIds,
        bool $isMultiOutletMode,
        Request $request,
        bool $canViewCost,
        int $limit = 1000,
    ): Collection {
        if ($accessibleOutletIds === []) {
            return collect();
        }

        [, $sortColumn, $direction] = $this->resolveSort($request, $canViewCost, $isMultiOutletMode);

        return $this->buildFilteredQuery(
            $businessId,
            $accessibleOutletIds,
            $isMultiOutletMode,
            $request,
            $canViewCost
        )
            ->orderBy($sortColumn, $direction)
            ->orderBy('inventory_items.id', 'asc')
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => $this->formatStockRow($row, $isMultiOutletMode, $canViewCost));
    }

    /**
     * Load item header metadata and accessible per-outlet balances for Detail PopUp.
     *
     * @return array{
     *     item: array<string, mixed>,
     *     outlets: array<int, array<string, mixed>>,
     *     current_balance: ?array<string, mixed>,
     *     active_outlet_id: ?string,
     *     total_stock: float,
     *     total_stock_formatted: string,
     *     total_value: ?float
     * }
     */
    public function getItemDetail(
        User $user,
        string $id,
        ?string $requestedOutletId,
        bool $canViewCost,
    ): array {
        $businessId = $user->business_id;
        $accessibleOutletIds = $this->resolveAccessibleOutletIds($user, null);

        $resolvedBalance = null;
        $inventoryItem = InventoryItem::without(['productItem'])
            ->where('business_id', $businessId)
            ->select(['id', 'business_id', 'product_item_id', 'name', 'uom_id', 'minimum_stock', 'is_active'])
            ->with([
                'uom:id,name,code',
                'productItem:id,product_id,name,sku,barcode,item_type,track_inventory,is_active',
                'productItem.product:id,product_category_id',
                'productItem.product.category:id,name',
            ])
            ->find($id);

        if (! $inventoryItem) {
            $resolvedBalance = InventoryBalance::where('business_id', $businessId)
                ->select(['id', 'outlet_id', 'inventory_item_id'])
                ->findOrFail($id);

            if (! in_array($resolvedBalance->outlet_id, $accessibleOutletIds, true)) {
                abort(403, 'Anda tidak memiliki akses ke outlet ini.');
            }

            $inventoryItem = InventoryItem::without(['productItem'])
                ->where('business_id', $businessId)
                ->select(['id', 'business_id', 'product_item_id', 'name', 'uom_id', 'minimum_stock', 'is_active'])
                ->with([
                    'uom:id,name,code',
                    'productItem:id,product_id,name,sku,barcode,item_type,track_inventory,is_active',
                    'productItem.product:id,product_category_id',
                    'productItem.product.category:id,name',
                ])
                ->findOrFail($resolvedBalance->inventory_item_id);
        }

        $balanceColumns = [
            'inventory_balances.id',
            'inventory_balances.outlet_id',
            'outlets.name as outlet_name',
            'inventory_balances.inventory_item_id',
            'inventory_balances.current_stock',
            'inventory_balances.minimum_stock',
            'inventory_balances.updated_at',
        ];

        if ($canViewCost) {
            $balanceColumns[] = 'inventory_balances.average_cost';
            $balanceColumns[] = 'inventory_balances.last_purchase_cost';
            $balanceColumns[] = 'inventory_balances.last_purchased_at';
            $balanceColumns[] = 'inventory_balances.total_value';
        }

        $balanceRows = $accessibleOutletIds === []
            ? collect()
            : DB::table('inventory_balances')
                ->join('outlets', 'inventory_balances.outlet_id', '=', 'outlets.id')
                ->where('inventory_balances.business_id', $businessId)
                ->where('inventory_balances.inventory_item_id', $inventoryItem->id)
                ->whereIn('inventory_balances.outlet_id', $accessibleOutletIds)
                ->where('outlets.is_active', true)
                ->orderBy('outlets.name')
                ->get($balanceColumns);

        $outlets = $balanceRows->map(fn (object $row): array => $this->formatBalanceRow($row, $canViewCost))->values()->all();

        $activeOutletId = $this->resolveActiveDetailOutletId(
            $outlets,
            $requestedOutletId,
            $resolvedBalance?->outlet_id,
            SelectedOutlet::make($user)->currentId(),
        );

        $currentBalance = null;
        if ($activeOutletId !== null) {
            foreach ($outlets as $outletBalance) {
                if ($outletBalance['outlet_id'] === $activeOutletId) {
                    $currentBalance = $outletBalance;
                    break;
                }
            }
        }

        $totalStock = (float) $balanceRows->sum('current_stock');
        $totalValue = $canViewCost ? (float) $balanceRows->sum('total_value') : null;

        return [
            'item' => [
                'id' => $inventoryItem->id,
                'name' => $inventoryItem->getRawOriginal('name') ?? $inventoryItem->productItem?->name,
                'sku' => $inventoryItem->productItem?->sku,
                'barcode' => $inventoryItem->productItem?->barcode,
                'item_type' => $inventoryItem->productItem?->item_type,
                'is_active' => (bool) $inventoryItem->is_active,
                'track_inventory' => $inventoryItem->productItem
                    ? (bool) $inventoryItem->productItem->track_inventory
                    : (bool) $inventoryItem->is_active,
                'uom' => $inventoryItem->uom ? [
                    'id' => $inventoryItem->uom->id,
                    'name' => $inventoryItem->uom->name,
                    'code' => $inventoryItem->uom->code,
                ] : null,
                'category_name' => $inventoryItem->productItem?->product?->category?->name,
                'product' => $inventoryItem->productItem?->product?->category ? [
                    'category' => [
                        'id' => $inventoryItem->productItem->product->category->id,
                        'name' => $inventoryItem->productItem->product->category->name,
                    ],
                ] : null,
            ],
            'outlets' => $outlets,
            'current_balance' => $currentBalance,
            'active_outlet_id' => $activeOutletId,
            'total_stock' => $totalStock,
            'total_stock_formatted' => $this->formatQuantity($totalStock),
            'total_value' => $totalValue,
        ];
    }

    /**
     * Paginate movements for a specific item & outlet with O(1) reference resolution.
     *
     * @return array{
     *     data: array<int, array<string, mixed>>,
     *     current_page: int,
     *     last_page: int,
     *     per_page: int,
     *     total: int,
     *     from: ?int,
     *     to: ?int
     * }
     */
    public function paginateMovements(
        User $user,
        string $inventoryItemId,
        string $outletId,
        bool $canViewCost,
        int $perPage = 15,
    ): array {
        $accessibleOutletIds = $this->resolveAccessibleOutletIds($user, null);
        if (! in_array($outletId, $accessibleOutletIds, true)) {
            abort(403, 'Anda tidak memiliki akses ke outlet ini.');
        }

        $businessId = $user->business_id;
        $columns = [
            'inventory_movements.id',
            'inventory_movements.outlet_id',
            'inventory_movements.inventory_item_id',
            'inventory_movements.movement_type',
            'inventory_movements.qty_change',
            'inventory_movements.stock_before',
            'inventory_movements.stock_after',
            'inventory_movements.description',
            'inventory_movements.reference_id',
            'inventory_movements.reference_type',
            'inventory_movements.created_by',
            'inventory_movements.created_at',
            'inventory_movements.effective_at',
            'users.name as creator_name',
        ];

        if ($canViewCost) {
            $columns[] = 'inventory_movements.unit_cost';
            $columns[] = 'inventory_movements.total_cost';
        }

        $paginator = DB::table('inventory_movements')
            ->leftJoin('users', 'inventory_movements.created_by', '=', 'users.id')
            ->where('inventory_movements.business_id', $businessId)
            ->where('inventory_movements.inventory_item_id', $inventoryItemId)
            ->where('inventory_movements.outlet_id', $outletId)
            ->select($columns)
            ->orderByDesc('inventory_movements.effective_at')
            ->orderByDesc('inventory_movements.created_at')
            ->orderByDesc('inventory_movements.id')
            ->paginate($perPage);

        $rows = collect($paginator->items());
        $resolvedReferences = $this->referenceResolver->resolve($rows, $businessId, $user);

        $formatted = $rows->map(function (object $row) use ($canViewCost, $resolvedReferences): array {
            $createdCarbon = $row->created_at ? Carbon::parse($row->created_at) : null;
            $effectiveCarbon = ($row->effective_at ?? $row->created_at)
                ? Carbon::parse($row->effective_at ?? $row->created_at)
                : null;
            $isBackdated = $effectiveCarbon !== null
                && $createdCarbon !== null
                && $effectiveCarbon->toDateString() !== $createdCarbon->toDateString();

            $item = [
                'id' => $row->id,
                'outlet_id' => $row->outlet_id,
                'inventory_item_id' => $row->inventory_item_id,
                'movement_type' => $row->movement_type,
                'qty_change' => (float) $row->qty_change,
                'qty_change_formatted' => $this->formatQuantity((float) $row->qty_change),
                'stock_before' => (float) $row->stock_before,
                'stock_before_formatted' => $this->formatQuantity((float) $row->stock_before),
                'stock_after' => (float) $row->stock_after,
                'stock_after_formatted' => $this->formatQuantity((float) $row->stock_after),
                'description' => $row->description,
                'reference_id' => $row->reference_id,
                'reference_type' => $row->reference_type,
                'source_document' => $resolvedReferences[(string) $row->id] ?? null,
                'creator' => $row->creator_name ? [
                    'id' => $row->created_by,
                    'name' => $row->creator_name,
                ] : null,
                'effective_at' => $effectiveCarbon?->toISOString(),
                'created_at' => $createdCarbon?->toISOString(),
                'is_backdated' => $isBackdated,
            ];

            if ($canViewCost) {
                $item['unit_cost'] = (float) ($row->unit_cost ?? 0);
                $item['total_cost'] = (float) ($row->total_cost ?? 0);
            }

            return $item;
        })->values()->all();

        return [
            'data' => $formatted,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    /**
     * Resolve InventoryItem ID from either inventory_item_id or inventory_balance_id.
     */
    public function resolveInventoryItemId(string $businessId, string $id): string
    {
        $existsAsItem = DB::table('inventory_items')
            ->where('business_id', $businessId)
            ->where('id', $id)
            ->exists();

        if ($existsAsItem) {
            return $id;
        }

        $balance = DB::table('inventory_balances')
            ->where('business_id', $businessId)
            ->where('id', $id)
            ->first(['inventory_item_id']);

        if ($balance) {
            return (string) $balance->inventory_item_id;
        }

        abort(404);
    }

    /**
     * Build shared filtered query for both single-outlet and grouped multi-outlet views.
     *
     * @param  array<int, string>  $accessibleOutletIds
     */
    protected function buildFilteredQuery(
        string $businessId,
        array $accessibleOutletIds,
        bool $isMultiOutletMode,
        Request $request,
        bool $canViewCost,
    ): Builder {
        $query = DB::table('inventory_balances')
            ->join('inventory_items', 'inventory_balances.inventory_item_id', '=', 'inventory_items.id')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('uoms', 'inventory_items.uom_id', '=', 'uoms.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->join('outlets', 'inventory_balances.outlet_id', '=', 'outlets.id')
            ->where('inventory_balances.business_id', $businessId)
            ->whereIn('inventory_balances.outlet_id', $accessibleOutletIds)
            ->where('outlets.is_active', true)
            ->whereNull('product_items.deleted_at');

        if ($search = $request->get('search')) {
            $query->where(function (Builder $q) use ($search): void {
                $q->whereLike('inventory_items.name', "%{$search}%")
                    ->orWhereLike('product_items.name', "%{$search}%")
                    ->orWhereLike('product_items.sku', "%{$search}%")
                    ->orWhereLike('product_items.barcode', "%{$search}%");
            });
        }

        if ($itemType = $request->get('item_type')) {
            $query->where('product_items.item_type', $itemType);
        }

        if ($categoryId = $request->get('category_id')) {
            $query->where('products.product_category_id', $categoryId);
        }

        $trackingStatus = (string) $request->get('tracking_status', '');
        if ($trackingStatus === 'untracked') {
            $query->where(function (Builder $q): void {
                $q->where('inventory_items.is_active', false)
                    ->orWhere('product_items.track_inventory', false)
                    ->orWhere('product_items.is_active', false);
            });
        } else {
            $query->where('inventory_items.is_active', true)
                ->where('product_items.track_inventory', true)
                ->where('product_items.is_active', true);
        }

        if ($isMultiOutletMode) {
            return $this->applyGroupedProjection($query, $request, $canViewCost);
        }

        return $this->applySingleOutletProjection($query, $request, $canViewCost);
    }

    /**
     * Apply single-outlet SELECT and status filters.
     */
    protected function applySingleOutletProjection(Builder $query, Request $request, bool $canViewCost): Builder
    {
        $columns = [
            'inventory_balances.id',
            'inventory_balances.outlet_id',
            'inventory_balances.inventory_item_id',
            'inventory_balances.current_stock',
            'inventory_balances.minimum_stock',
            DB::raw('COALESCE(inventory_items.name, product_items.name) as item_name'),
            'product_items.item_type',
            'product_items.sku',
            'product_items.barcode',
            'inventory_items.is_active',
            'product_items.track_inventory',
            'uoms.code as uom',
            'uoms.name as uom_name',
            'outlets.name as outlet_name',
            'product_categories.name as category_name',
            'inventory_balances.updated_at',
            DB::raw('CASE WHEN inventory_balances.current_stock > 0 AND inventory_balances.current_stock <= inventory_balances.minimum_stock THEN 1 ELSE 0 END as is_low_stock'),
        ];

        if ($canViewCost) {
            $columns[] = 'inventory_balances.last_purchase_cost';
            $columns[] = 'inventory_balances.last_purchased_at';
            $columns[] = 'inventory_balances.average_cost';
            $columns[] = 'inventory_balances.total_value';
        }

        if ($status = $request->get('stock_status')) {
            if ($status === 'aman') {
                $query->whereRaw('inventory_balances.current_stock > inventory_balances.minimum_stock');
            } elseif ($status === 'menipis') {
                $query->where('inventory_balances.current_stock', '>', 0)
                    ->whereRaw('inventory_balances.current_stock <= inventory_balances.minimum_stock');
            } elseif ($status === 'habis') {
                $query->where('inventory_balances.current_stock', '<=', 0);
            }
        }

        if ($request->boolean('in_stock_only')) {
            $query->where('inventory_balances.current_stock', '>', 0);
        }

        return $query->select($columns);
    }

    /**
     * Apply grouped multi-outlet SELECT, GROUP BY, and HAVING filters.
     */
    protected function applyGroupedProjection(Builder $query, Request $request, bool $canViewCost): Builder
    {
        $columns = [
            'inventory_items.id as id',
            'inventory_items.id as inventory_item_id',
            DB::raw('COALESCE(inventory_items.name, product_items.name) as item_name'),
            'product_items.item_type',
            'product_items.sku',
            'product_items.barcode',
            'inventory_items.is_active',
            'product_items.track_inventory',
            'uoms.code as uom',
            'uoms.name as uom_name',
            'product_categories.name as category_name',
            DB::raw('SUM(inventory_balances.current_stock) as current_stock'),
            DB::raw('COUNT(DISTINCT inventory_balances.outlet_id) as outlet_count'),
            DB::raw('SUM(CASE WHEN inventory_balances.current_stock <= 0 THEN 1 ELSE 0 END) as out_of_stock_outlets_count'),
            DB::raw('SUM(CASE WHEN inventory_balances.current_stock > 0 AND inventory_balances.current_stock <= inventory_balances.minimum_stock THEN 1 ELSE 0 END) as low_stock_outlets_count'),
            DB::raw('MAX(inventory_balances.updated_at) as updated_at'),
        ];

        if ($canViewCost) {
            $columns[] = DB::raw('MAX(inventory_balances.last_purchase_cost) as last_purchase_cost');
            $columns[] = DB::raw('MAX(inventory_balances.last_purchased_at) as last_purchased_at');
            $columns[] = DB::raw(
                'CASE WHEN SUM(CASE WHEN inventory_balances.current_stock > 0 THEN inventory_balances.current_stock ELSE 0 END) > 0 '
                .'THEN SUM(CASE WHEN inventory_balances.current_stock > 0 THEN inventory_balances.total_value ELSE 0 END) '
                .'/ SUM(CASE WHEN inventory_balances.current_stock > 0 THEN inventory_balances.current_stock ELSE 0 END) '
                .'ELSE COALESCE(AVG(NULLIF(inventory_balances.average_cost, 0)), 0) END as average_cost'
            );
            $columns[] = DB::raw('SUM(inventory_balances.total_value) as total_value');
        }

        $query->select($columns)->groupBy([
            'inventory_items.id',
            'inventory_items.name',
            'product_items.name',
            'product_items.item_type',
            'product_items.sku',
            'product_items.barcode',
            'inventory_items.is_active',
            'product_items.track_inventory',
            'uoms.code',
            'uoms.name',
            'product_categories.name',
        ]);

        if ($status = $request->get('stock_status')) {
            if ($status === 'aman') {
                $query->havingRaw('SUM(CASE WHEN inventory_balances.current_stock <= inventory_balances.minimum_stock THEN 1 ELSE 0 END) = 0');
            } elseif ($status === 'menipis') {
                $query->havingRaw('SUM(CASE WHEN inventory_balances.current_stock > 0 AND inventory_balances.current_stock <= inventory_balances.minimum_stock THEN 1 ELSE 0 END) > 0');
            } elseif ($status === 'habis') {
                $query->havingRaw('SUM(CASE WHEN inventory_balances.current_stock <= 0 THEN 1 ELSE 0 END) > 0');
            }
        }

        if ($request->boolean('in_stock_only')) {
            $query->havingRaw('SUM(inventory_balances.current_stock) > 0');
        }

        return $query;
    }

    /**
     * Format a listing row uniformly for single-outlet and grouped multi-outlet modes.
     *
     * @return array<string, mixed>
     */
    protected function formatStockRow(object $row, bool $isMultiOutletMode, bool $canViewCost): array
    {
        $currentStock = (float) ($row->current_stock ?? 0);

        if ($isMultiOutletMode) {
            $outletCount = (int) ($row->outlet_count ?? 0);
            $outCount = (int) ($row->out_of_stock_outlets_count ?? 0);
            $lowCount = (int) ($row->low_stock_outlets_count ?? 0);
            $healthyCount = max(0, $outletCount - $outCount - $lowCount);

            $formatted = [
                'id' => $row->id,
                'inventory_item_id' => $row->inventory_item_id,
                'outlet_id' => null,
                'outlet_name' => null,
                'item_name' => $row->item_name,
                'item_type' => $row->item_type,
                'sku' => $row->sku,
                'barcode' => $row->barcode,
                'is_active' => (bool) $row->is_active,
                'track_inventory' => (bool) $row->track_inventory,
                'uom' => $row->uom ?: ($row->uom_name ?: 'Pcs'),
                'uom_name' => $row->uom_name ?: ($row->uom ?: 'Pcs'),
                'category_name' => $row->category_name,
                'current_stock' => $currentStock,
                'current_stock_formatted' => $this->formatQuantity($currentStock),
                'minimum_stock' => null,
                'minimum_stock_formatted' => null,
                'is_low_stock' => $lowCount > 0,
                'outlet_count' => $outletCount,
                'out_of_stock_outlets_count' => $outCount,
                'low_stock_outlets_count' => $lowCount,
                'healthy_outlets_count' => $healthyCount,
                'updated_at' => $row->updated_at,
            ];
        } else {
            $minStock = (float) ($row->minimum_stock ?? 0);
            $isLow = $currentStock > 0 && $currentStock <= $minStock;
            $isOut = $currentStock <= 0;

            $formatted = [
                'id' => $row->id,
                'inventory_item_id' => $row->inventory_item_id,
                'outlet_id' => $row->outlet_id,
                'outlet_name' => $row->outlet_name,
                'item_name' => $row->item_name,
                'item_type' => $row->item_type,
                'sku' => $row->sku,
                'barcode' => $row->barcode,
                'is_active' => (bool) $row->is_active,
                'track_inventory' => (bool) $row->track_inventory,
                'uom' => $row->uom ?: ($row->uom_name ?: 'Pcs'),
                'uom_name' => $row->uom_name ?: ($row->uom ?: 'Pcs'),
                'category_name' => $row->category_name,
                'current_stock' => $currentStock,
                'current_stock_formatted' => $this->formatQuantity($currentStock),
                'minimum_stock' => $minStock,
                'minimum_stock_formatted' => $this->formatQuantity($minStock),
                'is_low_stock' => $isLow,
                'outlet_count' => 1,
                'out_of_stock_outlets_count' => $isOut ? 1 : 0,
                'low_stock_outlets_count' => $isLow ? 1 : 0,
                'healthy_outlets_count' => (! $isOut && ! $isLow) ? 1 : 0,
                'updated_at' => $row->updated_at,
            ];
        }

        if ($canViewCost) {
            $formatted['last_purchase_cost'] = $row->last_purchase_cost !== null
                ? (float) $row->last_purchase_cost
                : null;
            $formatted['last_purchased_at'] = $row->last_purchased_at;
            $formatted['average_cost'] = round((float) ($row->average_cost ?? 0), 2);
            $formatted['total_value'] = round((float) ($row->total_value ?? 0), 2);
        }

        return $formatted;
    }

    /**
     * Format a per-outlet balance row for the Detail PopUp.
     *
     * @return array<string, mixed>
     */
    protected function formatBalanceRow(object $row, bool $canViewCost): array
    {
        $currentStock = (float) $row->current_stock;
        $minStock = (float) $row->minimum_stock;

        $balance = [
            'id' => $row->id,
            'balance_id' => $row->id,
            'outlet_id' => $row->outlet_id,
            'outlet_name' => $row->outlet_name,
            'inventory_item_id' => $row->inventory_item_id,
            'current_stock' => $currentStock,
            'current_stock_formatted' => $this->formatQuantity($currentStock),
            'minimum_stock' => $minStock,
            'minimum_stock_formatted' => $this->formatQuantity($minStock),
            'is_low_stock' => $currentStock > 0 && $currentStock <= $minStock,
            'is_out_of_stock' => $currentStock <= 0,
            'updated_at' => $row->updated_at,
        ];

        if ($canViewCost) {
            $balance['average_cost'] = (float) ($row->average_cost ?? 0);
            $balance['last_purchase_cost'] = $row->last_purchase_cost !== null
                ? (float) $row->last_purchase_cost
                : null;
            $balance['last_purchased_at'] = $row->last_purchased_at;
            $balance['total_value'] = (float) ($row->total_value ?? 0);
        }

        return $balance;
    }

    /**
     * Resolve which outlet tab should be active initially in Detail PopUp.
     *
     * @param  array<int, array<string, mixed>>  $outlets
     */
    protected function resolveActiveDetailOutletId(
        array $outlets,
        ?string $requestedOutletId,
        ?string $balanceOutletId,
        ?string $selectedOutletId,
    ): ?string {
        $availableIds = array_column($outlets, 'outlet_id');
        if ($availableIds === []) {
            return null;
        }

        foreach ([$requestedOutletId, $balanceOutletId, $selectedOutletId] as $candidate) {
            if ($candidate && in_array($candidate, $availableIds, true)) {
                return $candidate;
            }
        }

        return $availableIds[0];
    }
}
