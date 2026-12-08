<?php

declare(strict_types=1);

namespace Tests\Feature\Transaction;

use App\Enums\FeatureEnum;
use App\Enums\ProductTypeEnum;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WholesaleProductCatalogFilterTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [FeatureEnum::POS->value, FeatureEnum::SALES_INVOICE->value],
            ]
        );

        $this->business = Business::create([
            'name' => 'Wholesale Catalog Test Merchant',
            'owner_name' => 'Merchant Owner',
            'email' => 'catalog_'.uniqid().'@test.com',
            'phone' => '081234567890',
            'status' => 'active',
            'business_type_id' => $type->id,
            'settings' => [],
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Wholesale Catalog Outlet',
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff Catalog',
            'email' => 'catalog_staff_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->user->outlets()->attach($this->outlet->id);
    }

    public function test_wholesale_catalog_only_returns_sellable_and_active_products(): void
    {
        // Product A: Sellable = true, is_show = false (Khusus B2B Wholesale / tidak tampil di kasir POS)
        $productA = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Barang Grosir B2B (Product A)',
            'code' => 'B2B-PROD-A',
            'product_type' => ProductTypeEnum::BASIC,
            'has_variant' => false,
            'is_show' => false,
            'sellable' => true,
        ]);
        ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $productA->id,
            'name' => 'Barang Grosir B2B (Product A)',
            'sku' => 'B2B-PROD-A',
            'item_type' => 'variant_sku',
            'is_show' => false,
            'sellable' => true,
            'is_active' => true,
        ]);

        // Product B: Sellable = false, is_show = true (Item display/tidak untuk dijual)
        $productB = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Barang Display POS (Product B)',
            'code' => 'DISP-PROD-B',
            'product_type' => ProductTypeEnum::BASIC,
            'has_variant' => false,
            'is_show' => true,
            'sellable' => false,
        ]);
        ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $productB->id,
            'name' => 'Barang Display POS (Product B)',
            'sku' => 'DISP-PROD-B',
            'item_type' => 'variant_sku',
            'is_show' => true,
            'sellable' => false,
            'is_active' => true,
        ]);

        // Product C: Sellable = true, is_show = true, tapi item tidak aktif (is_active = false)
        $productC = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Barang Non-Aktif (Product C)',
            'code' => 'INACT-PROD-C',
            'product_type' => ProductTypeEnum::BASIC,
            'has_variant' => false,
            'is_show' => true,
            'sellable' => true,
        ]);
        ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $productC->id,
            'name' => 'Barang Non-Aktif (Product C)',
            'sku' => 'INACT-PROD-C',
            'item_type' => 'variant_sku',
            'is_show' => true,
            'sellable' => true,
            'is_active' => false,
        ]);

        // Panggil endpoint internal katalog produk wholesale dengan parameter sellable=true
        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/api/internal/products/items?sellable=true");

        $response->assertOk();

        $data = $response->json();
        $returnedProductIds = array_column($data, 'product_id');

        // Memverifikasi Product A ada
        $this->assertContains($productA->id, $returnedProductIds, 'Product A (sellable=true, is_show=false) must be returned in wholesale catalog');

        // Memverifikasi Product B (sellable=false) TIDAK ada
        $this->assertNotContains($productB->id, $returnedProductIds, 'Product B (sellable=false) must NOT be returned in wholesale catalog');

        // Memverifikasi Product C (is_active=false) TIDAK ada
        $this->assertNotContains($productC->id, $returnedProductIds, 'Product C (is_active=false) must NOT be returned in wholesale catalog');

        // Panggil endpoint katalog POS (tanpa parameter sellable=true / wholesale)
        $posResponse = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/api/internal/products/items");

        $posResponse->assertOk();
        $posProductIds = array_column($posResponse->json(), 'product_id');

        $this->assertContains($productB->id, $posProductIds, 'Product B (is_show=true, sellable=false) MUST be returned in cashier/POS catalog');
        $this->assertNotContains($productA->id, $posProductIds, 'Product A (is_show=false, sellable=true) must NOT be returned in cashier/POS catalog');
    }
}
