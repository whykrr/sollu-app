<?php

namespace App\Jobs\Inventory;

use App\Helpers\SelectedOutlet;
use App\Jobs\ImportExport\AbstractExcelExportJob;
use App\Models\Inventory\InventoryBalance;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ExportStockJob extends AbstractExcelExportJob
{
    protected $businessId;

    protected $filters;

    protected bool $canViewCost;

    public function __construct(User $user, $businessId, array $filters = [], bool $canViewCost = false)
    {
        parent::__construct($user);
        $this->businessId = $businessId;
        $this->filters = $filters;
        $this->canViewCost = $canViewCost;
    }

    public function getQuery()
    {
        $columns = [
            'inventory_balances.current_stock',
            'inventory_balances.minimum_stock',
            DB::raw('COALESCE(inventory_items.name, product_items.name) as item_name'),
            'product_items.item_type',
            'product_items.sku',
            'product_items.barcode',
            'inventory_items.is_active',
            'uoms.name as uom_name',
            'uoms.code as uom_code',
            'outlets.name as outlet_name',
            'product_categories.name as category_name',
        ];

        if ($this->canViewCost) {
            $columns[] = 'inventory_balances.last_purchase_cost';
            $columns[] = 'inventory_balances.average_cost';
            $columns[] = 'inventory_balances.total_value';
        }

        $accessibleOutletIds = $this->filters['accessible_outlet_ids'] ?? null;
        if (! is_array($accessibleOutletIds)) {
            $accessibleOutletIds = collect(SelectedOutlet::make($this->user)->getAccessibleOutletsList())
                ->map(fn ($o) => is_array($o) ? ($o['id'] ?? null) : ($o->id ?? null))
                ->filter()
                ->values()
                ->all();
        }

        $stockQuery = InventoryBalance::query()
            ->where('inventory_balances.business_id', $this->businessId)
            ->join('inventory_items', 'inventory_balances.inventory_item_id', '=', 'inventory_items.id')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('uoms', 'inventory_items.uom_id', '=', 'uoms.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->join('outlets', 'inventory_balances.outlet_id', '=', 'outlets.id')
            ->where('outlets.is_active', true)
            ->select($columns);

        if (! empty($this->filters['outlet_id'])) {
            $stockQuery->where('inventory_balances.outlet_id', $this->filters['outlet_id']);
        } elseif ($accessibleOutletIds !== []) {
            $stockQuery->whereIn('inventory_balances.outlet_id', $accessibleOutletIds);
        }

        if (! empty($this->filters['search'])) {
            $search = $this->filters['search'];
            $stockQuery->where(function ($q) use ($search): void {
                $q->whereLike('inventory_items.name', "%{$search}%")
                    ->orWhereLike('product_items.name', "%{$search}%")
                    ->orWhereLike('product_items.sku', "%{$search}%")
                    ->orWhereLike('product_items.barcode', "%{$search}%");
            });
        }

        if (! empty($this->filters['item_type'])) {
            $stockQuery->where('product_items.item_type', $this->filters['item_type']);
        }

        if (! empty($this->filters['category_id'])) {
            $stockQuery->where('products.product_category_id', $this->filters['category_id']);
        }

        if (! empty($this->filters['stock_status'])) {
            $status = $this->filters['stock_status'];
            if ($status === 'aman') {
                $stockQuery->whereRaw('inventory_balances.current_stock > inventory_balances.minimum_stock');
            } elseif ($status === 'menipis') {
                $stockQuery->where('inventory_balances.current_stock', '>', 0)
                    ->whereRaw('inventory_balances.current_stock <= inventory_balances.minimum_stock');
            } elseif ($status === 'habis') {
                $stockQuery->where('inventory_balances.current_stock', '<=', 0);
            }
        }

        $trackingStatus = (string) ($this->filters['tracking_status'] ?? '');
        $stockQuery->whereNull('product_items.deleted_at');

        if ($trackingStatus === 'untracked') {
            $stockQuery->where(function ($q): void {
                $q->where('inventory_items.is_active', false)
                    ->orWhere('product_items.track_inventory', false)
                    ->orWhere('product_items.is_active', false);
            });
        } else {
            $stockQuery->where('inventory_items.is_active', true)
                ->where('product_items.track_inventory', true)
                ->where('product_items.is_active', true);
        }

        if (! empty($this->filters['in_stock_only'])) {
            $stockQuery->where('inventory_balances.current_stock', '>', 0);
        }

        $allowedSorts = [
            'sku' => 'product_items.sku',
            'item_name' => 'product_items.name',
            'product_items.name' => 'product_items.name',
            'inventory_items.name' => 'product_items.name',
            'name' => 'product_items.name',
            'current_stock' => 'inventory_balances.current_stock',
            'minimum_stock' => 'inventory_balances.minimum_stock',
            'updated_at' => 'inventory_balances.updated_at',
        ];
        if ($this->canViewCost) {
            $allowedSorts['last_purchase_cost'] = 'inventory_balances.last_purchase_cost';
            $allowedSorts['average_cost'] = 'inventory_balances.average_cost';
        }
        $sort = $allowedSorts[$this->filters['sort'] ?? 'item_name'] ?? 'product_items.name';
        $direction = strtolower((string) ($this->filters['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

        return $stockQuery->orderBy($sort, $direction)->orderBy('outlets.name');
    }

    public function getHeaders(): array
    {
        $headers = [
            'Outlet',
            'SKU',
            'Nama Barang',
            'Barcode',
            'Tipe Item',
            'Kategori',
            'Satuan',
            'Minimum Stok',
            'Stok Saat Ini',
            'Status',
        ];

        if ($this->canViewCost) {
            $headers[] = 'Harga Beli Terakhir';
            $headers[] = 'HPP (Rata-rata)';
            $headers[] = 'Total Nilai Stok';
        }

        return $headers;
    }

    public function mapRow($row): array
    {
        $status = 'Aman';
        if ($row->current_stock <= 0) {
            $status = 'Habis';
        } elseif ($row->current_stock <= $row->minimum_stock) {
            $status = 'Menipis';
        }

        $mapped = [
            $row->outlet_name ?? '-',
            $row->sku ?? '-',
            $row->item_name ?? '-',
            $row->barcode ?? '-',
            $row->item_type === 'raw_material' ? 'Bahan Baku' : 'Produk',
            $row->category_name ?? '-',
            $row->uom_name ?? ($row->uom_code ?? '-'),
            (float) $row->minimum_stock,
            (float) $row->current_stock,
            $status,
        ];

        if ($this->canViewCost) {
            $mapped[] = $row->last_purchase_cost !== null ? (float) $row->last_purchase_cost : '-';
            $mapped[] = (float) ($row->average_cost ?? 0);
            $mapped[] = (float) ($row->total_value ?? 0);
        }

        return $mapped;
    }

    public function getModuleName(): string
    {
        return 'Barang Inventori';
    }

    public function getFileName(): string
    {
        return 'barang_inventori_export_'.time().'.csv';
    }
}
