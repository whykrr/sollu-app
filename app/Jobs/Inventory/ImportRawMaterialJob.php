<?php

namespace App\Jobs\Inventory;

use App\Jobs\ImportExport\AbstractExcelImportJob;
use App\Models\Business;
use App\Models\Inventory\InventoryItem;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\RawMaterialService;
use Exception;

class ImportRawMaterialJob extends AbstractExcelImportJob
{
    protected $businessId;

    /**
     * @var array<string, string>
     */
    protected array $uomsCache = [];

    /**
     * @var array<string, string>
     */
    protected array $existingSkusCache = [];

    /**
     * @var array<string, string>
     */
    protected array $existingBarcodesCache = [];

    /**
     * @var array<string, InventoryItem>
     */
    protected array $existingItemsCache = [];

    protected ?Business $businessCache = null;

    protected ?RawMaterialService $rawMaterialService = null;

    public function __construct(User $user, string $filePath, $businessId)
    {
        parent::__construct($user, $filePath);
        $this->businessId = $businessId;
    }

    public function getModuleName(): string
    {
        return 'Bahan Baku';
    }

    protected function beforeImport(): void
    {
        $this->rawMaterialService = app(RawMaterialService::class);
        $this->businessCache = Business::findCached($this->businessId);

        $this->uomsCache = [];
        foreach (Uom::select(['id', 'name', 'code'])->get() as $uom) {
            if (! empty($uom->name)) {
                $this->uomsCache[mb_strtolower(trim($uom->name))] = $uom->id;
            }
            if (! empty($uom->code)) {
                $this->uomsCache[mb_strtolower(trim($uom->code))] = $uom->id;
            }
        }

        $this->existingSkusCache = [];
        $this->existingBarcodesCache = [];
        $this->existingItemsCache = [];

        $existingItems = InventoryItem::where('inventory_items.business_id', $this->businessId)
            ->joinProductItem()
            ->select([
                'inventory_items.*',
                'product_items.sku as pi_sku',
                'product_items.barcode as pi_barcode',
                'product_items.item_type as pi_item_type',
                'product_items.name as pi_name',
            ])
            ->get();

        foreach ($existingItems as $existing) {
            $itemName = (string) $existing->name;
            if (! empty($existing->pi_sku)) {
                $this->existingSkusCache[(string) $existing->pi_sku] = $itemName;
            }
            if (! empty($existing->pi_barcode)) {
                $this->existingBarcodesCache[(string) $existing->pi_barcode] = $itemName;
            }
            if ($existing->pi_item_type === 'raw_material') {
                $this->existingItemsCache[$itemName] = $existing;
                if (! empty($existing->pi_name) && $existing->pi_name !== $itemName) {
                    $this->existingItemsCache[(string) $existing->pi_name] = $existing;
                }
            }
        }
    }

    public function processRow(array $row): void
    {
        $name = trim($row['Nama'] ?? '');
        if (empty($name)) {
            throw new Exception('Nama bahan baku tidak boleh kosong.');
        }

        $uomName = trim($row['Satuan'] ?? '');
        $uomId = null;

        if (! empty($uomName)) {
            $uomId = $this->uomsCache[mb_strtolower($uomName)] ?? null;

            if (! $uomId) {
                throw new Exception("Satuan (UOM) '{$uomName}' tidak ditemukan.");
            }
        } else {
            throw new Exception('Satuan (UOM) wajib diisi.');
        }

        $trackInventory = trim(strtolower($row['Lacak Inventori'] ?? ''));
        $track = in_array($trackInventory, ['ya', 'yes', '1', 'true']) ? true : false;

        $isActive = trim(strtolower($row['Status Aktif'] ?? ''));
        $active = in_array($isActive, ['ya', 'yes', '1', 'true', '']) ? true : false;

        $minStock = floatval($row['Minimum Stok'] ?? 0);
        $sku = trim($row['SKU'] ?? '');
        $barcode = trim($row['Barcode'] ?? '');

        // Check uniqueness of SKU and Barcode via in-memory cache
        if (! empty($sku) && isset($this->existingSkusCache[$sku]) && $this->existingSkusCache[$sku] !== $name) {
            throw new Exception("SKU '{$sku}' sudah digunakan.");
        }

        if (! empty($barcode) && isset($this->existingBarcodesCache[$barcode]) && $this->existingBarcodesCache[$barcode] !== $name) {
            throw new Exception("Barcode '{$barcode}' sudah digunakan.");
        }

        $item = $this->existingItemsCache[$name] ?? null;

        $data = [
            'name' => $name,
            'sku' => $sku,
            'barcode' => $barcode,
            'uom_id' => $uomId,
            'minimum_stock' => $minStock,
            'track_inventory' => $track,
            'is_active' => $active,
        ];

        $service = $this->rawMaterialService ?? app(RawMaterialService::class);
        $business = $this->businessCache ?? Business::find($this->businessId);

        if ($item) {
            $updated = $service->updateRawMaterial($item, $data);
            $this->existingItemsCache[$name] = $updated;
        } else {
            $created = $service->createRawMaterial($data, $business);
            $this->existingItemsCache[$name] = $created;
        }

        if (! empty($sku)) {
            $this->existingSkusCache[$sku] = $name;
        }
        if (! empty($barcode)) {
            $this->existingBarcodesCache[$barcode] = $name;
        }
    }
}
