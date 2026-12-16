<?php

namespace App\Http\Controllers\App\Master;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Exports\Master\AutoSizedArraySheet;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Master\Product\GetProductRequest;
use App\Http\Requests\App\Master\Product\StoreProductRequest;
use App\Http\Requests\App\Master\Product\UpdateProductRequest;
use App\Http\Resources\Master\ProductResource;
use App\Jobs\Master\ExportProductJob;
use App\Jobs\Master\ImportProductJob;
use App\Models\Business;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\ModifierGroup;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Uom;
use App\Services\App\Master\ProductService;
use App\Services\App\Master\ProductTransferLockService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ProductController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        protected ProductService $productService,
        protected ProductTransferLockService $transferLockService,
    ) {}

    public function index(GetProductRequest $request): Response
    {
        $params = $request->validated();
        $outletId = SelectedOutlet::resolveEffectiveOutletId($request->user(), $params['outlet'] ?? $params['outlet_id'] ?? null);
        $params['outlet'] = $outletId;

        $products = Product::currentBusiness()
            ->goods()
            ->select([
                'id',
                'business_id',
                'product_category_id',
                'product_type',
                'name',
                'code',
                'image_url',
                'is_show',
                'sellable',
                'has_variant',
                'created_at',
            ])
            ->with([
                'category:id,name',
                'prices' => function ($q) use ($outletId) {
                    $q->select('id', 'product_id', 'outlet_id', 'amount');
                    if ($outletId) {
                        $q->where(function ($sub) use ($outletId) {
                            $sub->where('outlet_id', $outletId)->orWhereNull('outlet_id');
                        });
                    }
                },
            ])
            ->filters($params)
            ->sortable($request->validated('sort', 'created_at'), $request->validated('direction', 'desc'))
            ->paginate($request->validated('perpage', 15))
            ->appends($request->query());

        return Inertia::render('Master/Product/Index', [
            'products' => $products,
            'params' => $params,
            'filters' => $params,
            'categories' => ProductCategory::currentBusiness()
                ->select('id', 'name')
                ->get()
                ->map(fn ($row) => [
                    'value' => $row->id,
                    'label' => $row->name,
                ]),
            'activeTransferJob' => $this->transferLockService->getActiveJob((string) auth()->user()->business_id),
        ]);
    }

    public function formOptions(Request $request): JsonResponse
    {
        $this->authorize(PermissionEnum::PRODUCT_VIEW->value);

        $rawMaterialItems = ProductItem::currentBusiness()
            ->where('item_type', 'raw_material')
            ->where('is_active', true)
            ->select(['id', 'name', 'uom_id'])
            ->with('uom:id,name')
            ->orderBy('name')
            ->get();

        $avgCostsByProductItem = collect();
        if ($rawMaterialItems->isNotEmpty()) {
            $avgCostsByProductItem = DB::table('inventory_balances')
                ->join('inventory_items', 'inventory_items.id', '=', 'inventory_balances.inventory_item_id')
                ->where('inventory_balances.business_id', auth()->user()->business_id)
                ->whereIn('inventory_items.product_item_id', $rawMaterialItems->pluck('id')->all())
                ->groupBy('inventory_items.product_item_id')
                ->select('inventory_items.product_item_id', DB::raw('AVG(inventory_balances.average_cost) as avg_cost'))
                ->pluck('avg_cost', 'product_item_id');
        }

        $rawMaterials = $rawMaterialItems->map(fn (ProductItem $item) => [
            'id' => $item->id,
            'name' => $item->name,
            'uom_id' => $item->uom_id,
            'uom' => $item->relationLoaded('uom') && $item->uom ? [
                'id' => $item->uom->id,
                'name' => $item->uom->name,
            ] : null,
            'avg_cost' => (float) ($avgCostsByProductItem->get($item->id) ?? 0),
        ])->values();

        return response()->json([
            'categories' => ProductCategory::currentBusiness()->select('id', 'name')->orderBy('name')->get(),
            'outlets' => Outlet::currentBusiness()->active()->select('id', 'name')->orderBy('name')->get(),
            'modifierGroups' => ModifierGroup::currentBusiness()
                ->with('options:id,modifier_group_id,name,additional_price,is_default')
                ->select('id', 'name', 'selection_type', 'max_select', 'is_required')
                ->get(),
            'inventoryItems' => [],
            'baseProducts' => [],
            'uoms' => Uom::where('status', 'active')->orderBy('name')->select('id', 'name', 'code')->get(),
            'rawMaterials' => $rawMaterials,
        ]);
    }

    public function show(Product $product): ProductResource
    {
        $this->authorize(PermissionEnum::PRODUCT_VIEW->value);

        if ($product->business_id !== auth()->user()->business_id) {
            abort(403);
        }

        if (! $product->isBasic()) {
            abort(404);
        }

        // Load all detailed relationships for the PopUp form
        $product->load([
            'category:id,name',
            'prices:id,product_id,product_item_id,outlet_id,amount',
            'outlets:id,name',
            'productItems' => function ($q) {
                $q->select([
                    'id',
                    'business_id',
                    'product_id',
                    'uom_id',
                    'item_type',
                    'name',
                    'variant_combination',
                    'sku',
                    'barcode',
                    'track_inventory',
                    'is_show',
                    'sellable',
                    'is_active',
                ])->with([
                    'uom:id,name',
                    'inventoryItem' => fn ($invQ) => $invQ
                        ->without('productItem')
                        ->select(['id', 'product_item_id', 'business_id', 'minimum_stock']),
                ]);
            },
            'images:id,product_id,product_item_id,image_url,sort_order',
            'variantGroups' => function ($q) {
                $q->select(['id', 'product_id', 'name', 'sort_order'])
                    ->with('options:id,variant_group_id,name,sort_order');
            },
            'activeRecipe.items.productItem.uom:id,name',
            'modifierGroups:id,name',
        ]);

        return new ProductResource($product);
    }

    public function create(): Response
    {
        $this->authorize(PermissionEnum::PRODUCT_CREATE->value);

        return Inertia::render('Master/Product/Form', [
            'categories' => ProductCategory::currentBusiness()->select('id', 'name')->orderBy('name')->get(),
            'outlets' => Outlet::currentBusiness()->active()->select('id', 'name')->orderBy('name')->get(),
            'modifierGroups' => ModifierGroup::currentBusiness()->select('id', 'name')->with('options:id,modifier_group_id,name,additional_price,is_default')->get(),
            'inventoryItems' => InventoryItem::currentBusiness()->select('id', 'product_item_id', 'name', 'uom_id', 'minimum_stock', 'is_active')->get(),
            'products' => Product::currentBusiness()->where('product_type', '!=', 'bundle')->select('id', 'name', 'code', 'product_type')->get(),
            'uoms' => Uom::where('status', 'active')->select('id', 'name', 'code')->orderBy('name')->get(),
        ]);
    }

    public function store(StoreProductRequest $request): RedirectResponse
    {
        try {
            $data = $request->validated();
            $data['business_id'] = auth()->user()->business_id;

            $this->productService->createProduct($data);
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::Product);

            return redirect()->back(fallback: route('master.products.index'))->with(
                FlashDataVariable::SUCCESS->value,
                ResourceMessage::CREATE_SUCCESS
            );
        } catch (Exception $e) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Gagal membuat produk: '.$e->getMessage()
            );
        }
    }

    public function edit(Product $product): Response
    {
        $this->authorize(PermissionEnum::PRODUCT_UPDATE->value);

        if ($product->business_id !== auth()->user()->business_id) {
            abort(403);
        }

        if (! $product->isBasic()) {
            abort(404);
        }

        $product->load([
            'category',
            'variantGroups.options',
            'modifierGroups',
            'recipeVersions.items',
            'bundleItems',
            'prices',
            'outlets',
            'productItems.inventoryItem.balances',
            'productItems.inventoryItem.uom',
            'inventoryItems.balances',
            'images',
        ]);

        return Inertia::render('Master/Product/Form', [
            'product' => $product,
            'categories' => ProductCategory::currentBusiness()->select('id', 'name')->orderBy('name')->get(),
            'outlets' => Outlet::currentBusiness()->active()->select('id', 'name')->orderBy('name')->get(),
            'modifierGroups' => ModifierGroup::currentBusiness()->select('id', 'name')->with('options:id,modifier_group_id,name,additional_price,is_default')->get(),
            'inventoryItems' => InventoryItem::currentBusiness()->select('id', 'product_item_id', 'name', 'uom_id', 'minimum_stock', 'is_active')->get(),
            'products' => Product::currentBusiness()->where('product_type', '!=', 'bundle')->select('id', 'name', 'code', 'product_type')->get(),
            'uoms' => Uom::where('status', 'active')->select('id', 'name', 'code')->orderBy('name')->get(),
        ]);
    }

    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        if ($product->business_id !== auth()->user()->business_id) {
            abort(403);
        }

        if (! $product->isBasic()) {
            abort(404);
        }

        try {
            $data = $request->validated();
            $this->productService->updateProduct($product, $data);

            return redirect()->back(fallback: route('master.products.index'))->with(
                FlashDataVariable::SUCCESS->value,
                ResourceMessage::UPDATE_SUCCESS
            );
        } catch (Exception $e) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Gagal update produk: '.$e->getMessage()
            );
        }
    }

    public function destroy(Product $product): RedirectResponse
    {
        $this->authorize(PermissionEnum::PRODUCT_DELETE->value);

        if ($product->business_id !== auth()->user()->business_id) {
            abort(403);
        }

        if (! $product->isBasic()) {
            abort(404);
        }

        $this->productService->deleteProduct($product);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::DELETE_SUCCESS
        );
    }

    public function export(Request $request): RedirectResponse
    {
        $this->authorize(PermissionEnum::PRODUCT_VIEW->value);

        $user = auth()->user();
        $businessId = (string) $user->business_id;

        if (! $this->transferLockService->acquire($businessId, 'export', 'Produk', (string) $user->id)) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Proses impor atau ekspor produk masih berjalan. Harap tunggu hingga selesai.'
            );
        }

        try {
            $filters = array_merge($request->all(), ['product_type' => 'basic']);
            ExportProductJob::dispatch($user, $businessId, $filters);
        } catch (Throwable $e) {
            $this->transferLockService->release($businessId);

            throw $e;
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Ekspor CSV sedang diproses di latar belakang.'
        );
    }

    public function importTemplate(): BinaryFileResponse
    {
        $user = auth()->user();
        $business = $user->relationLoaded('business') ? $user->business : ($user->business_id ? Business::findCached($user->business_id) : null);

        $hasVariant = $business ? $business->hasFeature(FeatureEnum::PRODUCT_VARIANT) : true;
        $hasMultiOutlet = $business ? $business->hasFeature(FeatureEnum::MULTI_OUTLET) : true;

        $outlets = Outlet::currentBusiness()->active()->orderBy('name')->get(['id', 'name']);
        $useMultiOutletColumns = $hasMultiOutlet && $outlets->count() > 1;

        $headers = [
            'SKU', 'Barcode', 'Nama Produk', 'Kategori', 'Deskripsi',
        ];

        if ($hasVariant) {
            $headers = array_merge($headers, [
                'Nama Varian 1', 'Opsi Varian 1', 'Nama Varian 2', 'Opsi Varian 2',
            ]);
        }

        $headers = array_merge($headers, [
            'Harga Jual', 'Satuan', 'Lacak Stok', 'Minimum Stok',
        ]);

        if ($useMultiOutletColumns) {
            foreach ($outlets as $outlet) {
                $headers[] = 'Stok Awal: '.$outlet->name;
            }
        } else {
            $headers[] = 'Stok Awal';
        }

        $headers = array_merge($headers, [
            'Harga Beli', 'Status Tampil',
        ]);

        if ($useMultiOutletColumns) {
            foreach ($outlets as $outlet) {
                $headers[] = 'Outlet: '.$outlet->name;
            }
        }

        $dummyData = [];
        if ($hasVariant) {
            $d1 = ['PRD-001', '899123456001', 'Kopi Susu', 'Minuman', 'Kopi susu gula aren', '', '', '', '', '15000', 'Pcs', 'Ya', '10'];
            $d2 = ['PRD-002', '', 'Kaos Polos', 'Pakaian', 'Kaos katun premium', '', '', '', '', '50000', 'Pcs', 'Ya', ''];
            $d3 = ['PRD-002-S-M', '899123456002', '', '', '', 'Ukuran', 'S', 'Warna', 'Merah', '50000', '', '', '5'];
            $d4 = ['PRD-002-M-M', '899123456003', '', '', '', 'Ukuran', 'M', 'Warna', 'Merah', '55000', '', '', '5'];
            $d5 = ['PRD-002-L-B', '899123456004', '', '', '', 'Ukuran', 'L', 'Warna', 'Biru', '60000', '', '', '5'];

            if ($useMultiOutletColumns) {
                foreach ($outlets->values() as $idx => $outlet) {
                    $d1[] = (string) max(10, 50 - ($idx * 20));
                    $d2[] = '';
                    $d3[] = (string) max(5, 20 - ($idx * 5));
                    $d4[] = (string) max(5, 18 - ($idx * 4));
                    $d5[] = (string) max(5, 15 - ($idx * 5));
                }
            } else {
                $d1[] = '50';
                $d2[] = '';
                $d3[] = '20';
                $d4[] = '20';
                $d5[] = '15';
            }

            $d1 = array_merge($d1, ['8000', 'Ya']);
            $d2 = array_merge($d2, ['', 'Ya']);
            $d3 = array_merge($d3, ['30000', '']);
            $d4 = array_merge($d4, ['30000', '']);
            $d5 = array_merge($d5, ['32000', '']);

            if ($useMultiOutletColumns) {
                foreach ($outlets as $outlet) {
                    $d1[] = 'Ya';
                    $d2[] = 'Ya';
                    $d3[] = '';
                    $d4[] = '';
                    $d5[] = '';
                }
            }
            $dummyData = [$d1, $d2, $d3, $d4, $d5];
        } else {
            $d1 = ['PRD-001', '899123456001', 'Kopi Susu', 'Minuman', 'Kopi susu gula aren', '15000', 'Pcs', 'Ya', '10'];
            $d2 = ['PRD-002', '899123456002', 'Roti Bakar', 'Makanan', 'Roti bakar coklat', '20000', 'Pcs', 'Ya', '5'];

            if ($useMultiOutletColumns) {
                foreach ($outlets->values() as $idx => $outlet) {
                    $d1[] = (string) max(10, 50 - ($idx * 20));
                    $d2[] = (string) max(5, 25 - ($idx * 10));
                }
            } else {
                $d1[] = '50';
                $d2[] = '25';
            }

            $d1 = array_merge($d1, ['8000', 'Ya']);
            $d2 = array_merge($d2, ['10000', 'Ya']);

            if ($useMultiOutletColumns) {
                foreach ($outlets as $outlet) {
                    $d1[] = 'Ya';
                    $d2[] = 'Ya';
                }
            }
            $dummyData = [$d1, $d2];
        }

        $instructions = [
            ['KOLOM', 'TIPE / WAJIB', 'DESKRIPSI & KETENTUAN STANDAR'],
            ['SKU', 'Teks (Opsional)', 'Kode unik produk. Harus unik di seluruh merchant dan tidak boleh sama dengan Barcode manapun.'],
            ['Barcode', 'Teks (Opsional)', 'Kode barcode unik. Harus unik di seluruh merchant dan tidak boleh sama dengan SKU manapun.'],
            ['Nama Produk', 'Teks (Wajib utk Induk)', 'Nama barang produk. Pada baris varian anak, kosongkan kolom ini.'],
            ['Kategori', 'Teks (Opsional)', 'Nama kategori produk. Jika belum terdaftar, sistem akan otomatis menambahkannya.'],
            ['Deskripsi', 'Teks (Opsional)', 'Keterangan detail atau deskripsi produk.'],
        ];

        if ($hasVariant) {
            $instructions[] = ['Nama Varian 1', 'Teks (Khusus Varian)', 'Nama grup varian 1 (contoh: Ukuran, Rasa).'];
            $instructions[] = ['Opsi Varian 1', 'Teks (Khusus Varian)', 'Nilai opsi varian 1 (contoh: S, M, L).'];
            $instructions[] = ['Nama Varian 2', 'Teks (Khusus Varian)', 'Nama grup varian 2 (contoh: Warna, Level).'];
            $instructions[] = ['Opsi Varian 2', 'Teks (Khusus Varian)', 'Nilai opsi varian 2 (contoh: Merah, Pedas).'];
        }

        $instructions[] = ['Harga Jual', 'Angka (Wajib)', 'Harga jual produk dalam format angka tanpa titik/koma (contoh: 15000).'];
        $instructions[] = ['Satuan', 'Teks (Opsional)', 'Satuan produk menggunakan nama atau simbol (contoh: Pieces, Pcs, Kilogram, Kg). Harus terdaftar pada menu Satuan master.'];
        $instructions[] = ['Lacak Stok', 'Teks (Ya / Tidak)', 'Ketik Ya untuk mengaktifkan pelacakan inventori, atau Tidak.'];
        $instructions[] = ['Minimum Stok', 'Angka (Opsional)', 'Batas minimum stok untuk memicu peringatan persediaan menipis.'];

        if ($useMultiOutletColumns) {
            $instructions[] = ['Stok Awal: [Nama Outlet]', 'Angka (Opsional)', 'Jumlah stok awal di masing-masing outlet saat pertama kali dibuat (berlaku jika Lacak Stok = Ya dan outlet berstatus Ya). Untuk produk varian, isi pada baris varian. Diabaikan otomatis saat impor ulang jika produk sudah memiliki stok di outlet tersebut.'];
        } else {
            $instructions[] = ['Stok Awal', 'Angka (Opsional)', 'Jumlah stok awal saat pertama kali dibuat (berlaku jika Lacak Stok = Ya). Untuk produk varian, isi pada baris varian. Diabaikan otomatis saat impor ulang jika produk sudah memiliki stok.'];
        }

        $instructions[] = ['Harga Beli', 'Angka (Opsional)', 'Harga beli / modal per satuan (HPP) untuk stok awal dalam format angka tanpa titik/koma (contoh: 8000). Diabaikan saat impor ulang jika produk sudah memiliki stok.'];
        $instructions[] = ['Status Tampil', 'Teks (Ya / Tidak)', 'Ketik Ya agar produk muncul di katalog kasir, atau Tidak untuk menyembunyikannya.'];

        if ($useMultiOutletColumns) {
            $instructions[] = ['Outlet: [Nama Outlet]', 'Teks (Ya / Tidak)', 'Ketik Ya jika produk aktif & tersedia di outlet tersebut, atau Tidak untuk menonaktifkannya.'];
        }

        $export = new class($headers, $dummyData, $instructions) implements WithMultipleSheets
        {
            public function __construct(
                private array $headers,
                private array $dummyData,
                private array $instructions
            ) {}

            public function sheets(): array
            {
                return [
                    new AutoSizedArraySheet($this->dummyData, 'Template Impor Produk', $this->headers),
                    new AutoSizedArraySheet($this->instructions, 'Petunjuk & Kamus Data'),
                ];
            }
        };

        $filename = 'template_impor_produk.xlsx';

        return Excel::download($export, $filename);
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorize(PermissionEnum::PRODUCT_CREATE->value);

        $request->validate(['file' => 'required|mimes:xlsx,xls,csv|max:10240']);

        $user = auth()->user();
        $businessId = (string) $user->business_id;

        if (! $this->transferLockService->acquire($businessId, 'import', 'Produk', (string) $user->id)) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Proses impor atau ekspor produk masih berjalan. Harap tunggu hingga selesai.'
            );
        }

        $path = $request->file('file')->store('imports', 'local');

        try {
            ImportProductJob::dispatch($user, $path, $businessId);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            $this->transferLockService->release($businessId);

            throw $e;
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Proses impor data sedang berjalan di latar belakang.'
        );
    }
}
