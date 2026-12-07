<?php

namespace App\Jobs\Master;

use App\Enums\FeatureEnum;
use App\Exports\Master\AutoSizedArraySheet;
use App\Jobs\ImportExport\AbstractExcelExportJob;
use App\Models\Business;
use App\Models\Master\Product;
use App\Models\Outlet;
use App\Models\User;
use App\Notifications\ExcelExportCompleted;
use App\Services\App\Master\ProductTransferLockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class ExportProductJob extends AbstractExcelExportJob
{
    /**
     * @var array<string, mixed>
     */
    protected array $filters;

    protected ?Business $cachedBusiness = null;

    protected bool $businessResolved = false;

    /**
     * @var EloquentCollection<int, Outlet>|null
     */
    protected ?EloquentCollection $cachedOutlets = null;

    public function __construct(
        $user,
        public string $businessId,
        array $filters = []
    ) {
        parent::__construct($user);
        $this->filters = $filters;
    }

    public function getQuery(): Builder
    {
        return Product::where('business_id', $this->businessId)
            ->select([
                'id',
                'business_id',
                'product_category_id',
                'product_type',
                'has_variant',
                'track_inventory',
                'code',
                'name',
                'description',
                'is_show',
                'sellable',
                'created_at',
            ])
            ->with([
                'category:id,name',
                'variantGroups:id,product_id,name',
                'variantGroups.options:id,variant_group_id,name,sort_order',
                'productItems:id,product_id,item_type,sku,barcode,name,uom_id',
                'productItems.variantGroupOptions:id,name,variant_group_id',
                'productItems.uom:id,name,code',
                'productItems.inventoryItem:id,product_item_id,minimum_stock',
                'prices:id,product_id,product_item_id,outlet_id,amount',
                'outlets:id,name',
            ])
            ->filters($this->filters)
            ->orderByDesc('created_at');
    }

    protected function isServiceExport(): bool
    {
        return ($this->filters['product_type'] ?? null) === 'service';
    }

    protected function resolveBusiness(): ?Business
    {
        if (! $this->businessResolved) {
            $this->cachedBusiness = Business::findCached($this->businessId);
            $this->businessResolved = true;
        }

        return $this->cachedBusiness;
    }

    /**
     * @return EloquentCollection<int, Outlet>
     */
    protected function resolveActiveOutlets(): EloquentCollection
    {
        if ($this->cachedOutlets === null) {
            $this->cachedOutlets = Outlet::where('business_id', $this->businessId)
                ->active()
                ->orderBy('name')
                ->get(['id', 'business_id', 'name']);
        }

        return $this->cachedOutlets;
    }

    public function getHeaders(): array
    {
        $business = $this->resolveBusiness();
        $hasMultiOutlet = $business ? $business->hasFeature(FeatureEnum::MULTI_OUTLET) : true;
        $outlets = $this->resolveActiveOutlets();

        if ($this->isServiceExport()) {
            $headers = [
                'Kode Layanan',
                'Barcode',
                'Nama Layanan',
                'Kategori',
                'Deskripsi',
                'Tarif Layanan',
                'Status Tampil',
            ];
        } else {
            $hasVariant = $business ? $business->hasFeature(FeatureEnum::PRODUCT_VARIANT) : true;

            $headers = [
                'SKU',
                'Barcode',
                'Nama Produk',
                'Kategori',
                'Deskripsi',
            ];

            if ($hasVariant) {
                $headers = array_merge($headers, [
                    'Nama Varian 1',
                    'Opsi Varian 1',
                    'Nama Varian 2',
                    'Opsi Varian 2',
                ]);
            }

            $headers = array_merge($headers, [
                'Harga Jual',
                'Satuan',
                'Lacak Stok',
                'Minimum Stok',
            ]);

            if ($hasMultiOutlet && $outlets->count() > 1) {
                foreach ($outlets as $outlet) {
                    $headers[] = 'Stok Awal: '.$outlet->name;
                }
            } else {
                $headers[] = 'Stok Awal';
            }

            $headers = array_merge($headers, [
                'Harga Beli',
                'Status Tampil',
            ]);
        }

        if ($hasMultiOutlet && $outlets->count() > 1) {
            foreach ($outlets as $outlet) {
                $headers[] = 'Outlet: '.$outlet->name;
            }
        }

        return $headers;
    }

    public function mapRow($row): array
    {
        return [];
    }

    public function handle(): void
    {
        try {
            $this->user = User::find($this->userId);

            if (! $this->user) {
                return;
            }

            Storage::disk('public')->makeDirectory('exports');

            $fileName = $this->getFileName();
            if (! str_ends_with($fileName, '.xlsx')) {
                $fileName = str_replace('.csv', '.xlsx', $fileName);
                if (! str_ends_with($fileName, '.xlsx')) {
                    $fileName .= '.xlsx';
                }
            }
            $filePath = 'exports/'.$fileName;

            $business = $this->resolveBusiness();
            $hasVariant = $business ? $business->hasFeature(FeatureEnum::PRODUCT_VARIANT) : true;
            $hasMultiOutlet = $business ? $business->hasFeature(FeatureEnum::MULTI_OUTLET) : true;

            $outlets = $this->resolveActiveOutlets();
            $headers = $this->getHeaders();

            $rows = [$headers];

            $isServiceExport = $this->isServiceExport();

            $this->getQuery()->chunk(200, function ($products) use (&$rows, $outlets, $hasVariant, $hasMultiOutlet, $isServiceExport) {
                foreach ($products as $product) {
                    $firstItem = $product->productItems->first();
                    $basePrice = $product->prices->firstWhere('outlet_id', null)?->amount ?? 0;
                    $isShow = $product->is_show ? 'Ya' : 'Tidak';

                    if ($isServiceExport) {
                        $serviceRow = [
                            $product->code,
                            $firstItem?->barcode ?? '',
                            $product->name,
                            $product->category ? $product->category->name : '',
                            $product->description,
                            $basePrice,
                            $isShow,
                        ];

                        $rows[] = $this->appendOutletAvailabilityColumns($serviceRow, $product, $outlets, $hasMultiOutlet);

                        continue;
                    }

                    $uomName = $firstItem?->uom?->name ?? '';
                    $trackInventory = $product->track_inventory ? 'Ya' : 'Tidak';

                    $variantItems = $product->productItems->where('item_type', 'variant_sku');
                    $isVariantProduct = $hasVariant && $product->isBasic() && $product->has_variant && $variantItems->count() > 0;

                    // Parent Row
                    $parentRow = [
                        $product->code,
                        $isVariantProduct ? '' : ($firstItem?->barcode ?? ''),
                        $product->name,
                        $product->category ? $product->category->name : '',
                        $product->description,
                    ];

                    if ($hasVariant) {
                        $parentRow[] = ''; // Varian 1 Nama
                        $parentRow[] = ''; // Varian 1 Opsi
                        $parentRow[] = ''; // Varian 2 Nama
                        $parentRow[] = ''; // Varian 2 Opsi
                    }

                    $parentRow[] = $basePrice;
                    $parentRow[] = $uomName;
                    $parentRow[] = $trackInventory;
                    $parentRow[] = $isVariantProduct ? '' : ($firstItem?->inventoryItem?->minimum_stock ?? '');

                    if ($hasMultiOutlet && $outlets->count() > 1) {
                        foreach ($outlets as $outlet) {
                            $parentRow[] = ''; // Stok Awal per outlet selalu kosong pada ekspor
                        }
                    } else {
                        $parentRow[] = ''; // Stok Awal selalu kosong pada ekspor
                    }

                    $parentRow[] = ''; // Harga Beli selalu kosong pada ekspor
                    $parentRow[] = $isShow;

                    $rows[] = $this->appendOutletAvailabilityColumns($parentRow, $product, $outlets, $hasMultiOutlet);

                    if ($isVariantProduct) {
                        $variantGroups = $product->variantGroups;

                        foreach ($variantItems as $variant) {
                            $v1Name = '';
                            $v1Opt = '';
                            $v2Name = '';
                            $v2Opt = '';

                            $opts = $variant->variantGroupOptions;
                            if ($opts->count() > 0) {
                                $vg1 = $variantGroups->firstWhere('id', $opts[0]->variant_group_id);
                                if ($vg1) {
                                    $v1Name = $vg1->name;
                                    $v1Opt = $opts[0]->name;
                                }
                            }
                            if ($opts->count() > 1) {
                                $vg2 = $variantGroups->firstWhere('id', $opts[1]->variant_group_id);
                                if ($vg2) {
                                    $v2Name = $vg2->name;
                                    $v2Opt = $opts[1]->name;
                                }
                            }

                            $childPrice = $product->prices->where('product_item_id', $variant->id)->whereNull('outlet_id')->first()?->amount ?? $basePrice;

                            $childRow = [
                                $variant->sku,
                                $variant->barcode ?? '',
                                '', // Nama Produk Kosong
                                '', // Kategori Kosong
                                '', // Deskripsi Kosong
                                $v1Name,
                                $v1Opt,
                                $v2Name,
                                $v2Opt,
                                $childPrice,
                                '', // Satuan Kosong
                                '', // Lacak Stok Kosong
                                $variant->inventoryItem?->minimum_stock ?? '',
                            ];

                            if ($hasMultiOutlet && $outlets->count() > 1) {
                                foreach ($outlets as $outlet) {
                                    $childRow[] = ''; // Stok Awal per outlet Kosong
                                }
                            } else {
                                $childRow[] = ''; // Stok Awal Kosong
                            }

                            $childRow[] = ''; // Harga Beli Kosong
                            $childRow[] = ''; // Status Tampil Kosong

                            if ($hasMultiOutlet && $outlets->count() > 1) {
                                foreach ($outlets as $outlet) {
                                    $childRow[] = '';
                                }
                            }

                            $rows[] = $childRow;
                        }
                    }
                }
            });

            $export = new AutoSizedArraySheet(
                rows: $rows,
                sheetTitle: $this->getModuleName()
            );

            Excel::store($export, $filePath, 'public', \Maatwebsite\Excel\Excel::XLSX);
            $url = route('exports.download', ['file' => $fileName]);

            $expiresAt = now()->addDays(1);
            $this->user->notify(new ExcelExportCompleted($this->getModuleName(), $fileName, $url, $expiresAt));
        } finally {
            app(ProductTransferLockService::class)->release($this->businessId);
        }
    }

    public function failed(Throwable $exception): void
    {
        app(ProductTransferLockService::class)->release($this->businessId);
    }

    protected function appendOutletAvailabilityColumns(array $row, Product $product, $outlets, bool $hasMultiOutlet): array
    {
        if ($hasMultiOutlet && $outlets->count() > 1) {
            foreach ($outlets as $outlet) {
                $hasOutlet = $product->outlets->contains(
                    fn ($o) => $o->id === $outlet->id && (bool) ($o->pivot?->is_enabled ?? true)
                );
                $row[] = $hasOutlet ? 'Ya' : 'Tidak';
            }
        }

        return $row;
    }

    public function getModuleName(): string
    {
        return $this->isServiceExport() ? 'Produk Layanan' : 'Produk';
    }

    public function getFileName(): string
    {
        return $this->isServiceExport()
            ? 'produk_layanan_export_'.time().'.xlsx'
            : 'produk_export_'.time().'.xlsx';
    }
}
