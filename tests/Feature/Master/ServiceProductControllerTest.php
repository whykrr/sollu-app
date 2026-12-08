<?php

namespace Tests\Feature\Master;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Jobs\Master\ExportProductJob;
use App\Jobs\Master\ImportProductJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Master\ProductTransferLockService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ServiceProductControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'service_business'],
            ['name' => 'Service Business', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Barber & Spa Salon',
            'owner_name' => 'Salon Owner',
            'email' => 'salon_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
            ],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $proPlan->id,
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Service Manager',
            'email' => 'manager_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        setPermissionsTeamId($this->business->id);

        foreach ([
            PermissionEnum::PRODUCT_VIEW->value,
            PermissionEnum::PRODUCT_CREATE->value,
            PermissionEnum::PRODUCT_UPDATE->value,
            PermissionEnum::PRODUCT_DELETE->value,
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
            $this->user->givePermissionTo($perm);
        }
    }

    public function test_guest_cannot_access_services(): void
    {
        $response = $this->get("http://{$this->appDomain}/master/services");

        $response->assertStatus(302);
        $response->assertRedirect(route('login'));
    }

    public function test_user_without_permission_cannot_view_services(): void
    {
        $unauthorizedUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'No Perm Staff',
            'email' => 'noperm_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($unauthorizedUser, 'business')
            ->get("http://{$this->appDomain}/master/services");

        $response->assertStatus(302);
        $response->assertSessionHas(FlashDataVariable::FAILED->value, AuthorizationMessage::CANT_ACCESS_PAGE);
    }

    public function test_tenant_without_service_catalog_feature_cannot_access_services(): void
    {
        $typeNoService = BusinessType::firstOrCreate(
            ['code' => 'no_service'],
            ['name' => 'No Service Plan', 'sort_order' => 2, 'is_visible' => true, 'features' => []]
        );

        $businessNoFeature = Business::create([
            'name' => 'No Service Business',
            'owner_name' => 'Owner',
            'email' => 'nofeature_'.uniqid().'@test.test',
            'phone' => '081234567891',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $typeNoService->id,
            'settings' => [
                'active_features' => ['product_catalog'],
            ],
        ]);

        $userNoFeature = User::create([
            'business_id' => $businessNoFeature->id,
            'name' => 'User No Feature',
            'email' => 'user_nofeature_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        setPermissionsTeamId($businessNoFeature->id);
        Permission::firstOrCreate(['name' => PermissionEnum::PRODUCT_VIEW->value, 'guard_name' => 'business']);
        $userNoFeature->givePermissionTo(PermissionEnum::PRODUCT_VIEW->value);

        $response = $this->actingAs($userNoFeature, 'business')
            ->get("http://{$this->appDomain}/master/services");

        $response->assertStatus(302);
        $response->assertSessionHas('feature_locked');

        $jsonResponse = $this->actingAs($userNoFeature, 'business')
            ->getJson("http://{$this->appDomain}/master/services");

        $jsonResponse->assertStatus(403)
            ->assertJsonPath('is_feature_locked', true)
            ->assertJsonPath('feature', FeatureEnum::SERVICE_CATALOG->value);
    }

    public function test_authorized_user_can_view_services_page_scoped_to_services(): void
    {
        $service = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Cuci Rambut Relaksasi',
            'code' => 'SRV-001',
            'product_type' => ProductTypeEnum::SERVICE,
            'is_show' => true,
            'sellable' => true,
        ]);

        $basicGood = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Shampoo Botol 250ml',
            'code' => 'PRD-001',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/services");

        $response->assertStatus(200);
        $response->assertInertia(
            fn (Assert $page) => $page
                ->component('Master/Service/Index')
                ->has('services.data', 1)
                ->where('services.data.0.id', $service->id)
                ->where('services.data.0.name', 'Cuci Rambut Relaksasi')
        );
    }

    public function test_form_options_returns_categories_and_active_outlets(): void
    {
        $category = ProductCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Perawatan Rambut',
            'is_active' => true,
        ]);

        $activeOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Sudirman',
            'is_active' => true,
        ]);

        $inactiveOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Nonaktif',
            'is_active' => false,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/master/services/form-options");

        $response->assertStatus(200)
            ->assertJsonStructure(['categories', 'outlets'])
            ->assertJsonFragment(['name' => 'Perawatan Rambut'])
            ->assertJsonFragment(['name' => 'Cabang Sudirman'])
            ->assertJsonMissing(['name' => 'Cabang Nonaktif']);
    }

    public function test_user_can_view_service_detail_via_show_endpoint(): void
    {
        $service = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Pijat Refleksi',
            'code' => 'SRV-002',
            'product_type' => ProductTypeEnum::SERVICE,
            'is_show' => true,
            'sellable' => true,
        ]);
        $service->prices()->create([
            'outlet_id' => null,
            'amount' => 50000,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/master/services/{$service->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $service->id)
            ->assertJsonPath('data.name', 'Pijat Refleksi');
    }

    public function test_show_endpoint_fails_if_product_is_not_service(): void
    {
        $good = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Pomade Rambut',
            'code' => 'PRD-002',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/master/services/{$good->id}");

        $response->assertStatus(404);
    }

    public function test_multi_tenant_isolation_cannot_view_other_tenant_service(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Merchant',
            'owner_name' => 'Other Owner',
            'email' => 'other_'.uniqid().'@test.test',
            'phone' => '089876543210',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->business->business_type_id,
        ]);

        $otherService = Product::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Layanan Rahasia',
            'code' => 'SRV-SECRET',
            'product_type' => ProductTypeEnum::SERVICE,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/master/services/{$otherService->id}");

        $response->assertStatus(403);
    }

    public function test_user_can_create_service_with_prices_and_outlets(): void
    {
        $category = ProductCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Hair Styling',
            'is_active' => true,
        ]);

        $outlet1 = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Pusat',
            'is_active' => true,
        ]);

        $outlet2 = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Mall',
            'is_active' => true,
        ]);

        $payload = [
            'name' => 'Coloring & Bleaching Premium',
            'code' => 'SRV-CLR',
            'description' => 'Pewarnaan rambut lengkap dengan vitamin rambut',
            'product_category_id' => $category->id,
            'base_price' => 250000,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $outlet1->id, 'is_enabled' => true, 'is_available' => true],
                ['outlet_id' => $outlet2->id, 'is_enabled' => true, 'is_available' => false],
            ],
            'outlet_prices' => [
                ['outlet_id' => $outlet2->id, 'amount' => 275000],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", $payload);

        $response->assertRedirect(route('master.services.index'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::CREATE_SUCCESS);

        $this->assertDatabaseHas('products', [
            'business_id' => $this->business->id,
            'name' => 'Coloring & Bleaching Premium',
            'code' => 'SRV-CLR',
            'product_type' => 'service',
            'track_inventory' => false,
            'has_variant' => false,
        ]);

        $created = Product::where('code', 'SRV-CLR')->first();
        $this->assertNotNull($created);
        $this->assertEquals(250000, $created->prices()->whereNull('outlet_id')->first()->amount);
        $this->assertEquals(275000, $created->prices()->where('outlet_id', $outlet2->id)->first()->amount);
        $this->assertCount(2, $created->outlets);
    }

    public function test_validation_errors_when_creating_service_without_required_fields(): void
    {
        $payload = [
            'name' => '',
            'base_price' => -5000,
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", $payload);

        $response->assertSessionHasErrors(['name', 'base_price']);
    }

    public function test_user_can_update_service_details_and_prices(): void
    {
        $service = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Creambath Tradisional',
            'code' => 'SRV-CRM',
            'product_type' => ProductTypeEnum::SERVICE,
            'is_show' => true,
            'sellable' => true,
        ]);
        $service->prices()->create([
            'outlet_id' => null,
            'amount' => 60000,
        ]);

        $updatePayload = [
            'name' => 'Creambath Tradisional Plus Pijat Bahu',
            'code' => 'SRV-CRM-PLUS',
            'description' => 'Layanan perawatan rambut dan pijat bahu relaksasi',
            'base_price' => 75000,
            'is_show' => true,
            'sellable' => true,
        ];

        $response = $this->actingAs($this->user, 'business')
            ->put("http://{$this->appDomain}/master/services/{$service->id}", $updatePayload);

        $response->assertRedirect(route('master.services.index'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::UPDATE_SUCCESS);

        $service->refresh();
        $this->assertEquals('Creambath Tradisional Plus Pijat Bahu', $service->name);
        $this->assertEquals('SRV-CRM-PLUS', $service->code);
        $this->assertEquals(75000, $service->prices()->whereNull('outlet_id')->first()->amount);
    }

    public function test_user_can_update_service_with_custom_outlet_prices_and_clear_them(): void
    {
        $outlet1 = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Utama',
            'is_active' => true,
        ]);
        $outlet2 = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Kedua',
            'is_active' => true,
        ]);

        $service = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Hair Spa Aromatherapy',
            'code' => 'SRV-SPA',
            'product_type' => ProductTypeEnum::SERVICE,
            'is_show' => true,
            'sellable' => true,
        ]);
        $service->prices()->create([
            'outlet_id' => null,
            'amount' => 100000,
        ]);

        // 1. Update with custom outlet price for outlet2
        $updatePayload = [
            'name' => 'Hair Spa Aromatherapy Premium',
            'base_price' => 120000,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $outlet1->id, 'is_enabled' => true, 'is_available' => true],
                ['outlet_id' => $outlet2->id, 'is_enabled' => true, 'is_available' => true],
            ],
            'outlet_prices' => [
                ['outlet_id' => $outlet2->id, 'amount' => 140000],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->put("http://{$this->appDomain}/master/services/{$service->id}", $updatePayload);

        $response->assertRedirect(route('master.services.index'));
        $this->assertEquals(140000, $service->prices()->where('outlet_id', $outlet2->id)->first()->amount);

        // 2. Clear custom outlet prices (switch turned off)
        $clearPayload = [
            'name' => 'Hair Spa Aromatherapy Premium',
            'base_price' => 120000,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $outlet1->id, 'is_enabled' => true, 'is_available' => true],
                ['outlet_id' => $outlet2->id, 'is_enabled' => true, 'is_available' => true],
            ],
            'outlet_prices' => [],
        ];

        $responseClear = $this->actingAs($this->user, 'business')
            ->put("http://{$this->appDomain}/master/services/{$service->id}", $clearPayload);

        $responseClear->assertRedirect(route('master.services.index'));
        $this->assertNull($service->prices()->where('outlet_id', $outlet2->id)->first());
        $this->assertCount(1, $service->prices()->get());
    }

    public function test_validation_errors_when_outlet_price_amount_is_negative(): void
    {
        $outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Error Test',
            'is_active' => true,
        ]);

        $payload = [
            'name' => 'Service with invalid rate',
            'base_price' => 50000,
            'outlet_prices' => [
                ['outlet_id' => $outlet->id, 'amount' => -10000],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", $payload);

        $response->assertSessionHasErrors(['outlet_prices.0.amount']);
    }

    public function test_user_can_soft_delete_service(): void
    {
        $service = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Layanan Akan Dihapus',
            'code' => 'SRV-DEL',
            'product_type' => ProductTypeEnum::SERVICE,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->delete("http://{$this->appDomain}/master/services/{$service->id}");

        $response->assertStatus(302);
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::DELETE_SUCCESS);

        $this->assertSoftDeleted('products', [
            'id' => $service->id,
        ]);
    }

    public function test_export_services_dispatches_export_job(): void
    {
        Queue::fake();

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/services/export");

        $response->assertStatus(302);
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::EXPORT_PROCESSING);

        Queue::assertPushed(ExportProductJob::class, function ($job) {
            return $job->businessId === $this->business->id;
        });
    }

    public function test_rejects_duplicate_service_sku_in_same_business(): void
    {
        ProductItem::create([
            'business_id' => $this->business->id,
            'name' => 'Haircut Biasa',
            'sku' => 'SRV-DUPLICATE-01',
            'item_type' => 'variant_sku',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Haircut Khusus',
                'code' => 'SRV-DUPLICATE-01',
                'base_price' => 50000,
            ]);

        $response->assertSessionHasErrors(['code']);
    }

    public function test_rejects_duplicate_service_barcode_in_same_business(): void
    {
        ProductItem::create([
            'business_id' => $this->business->id,
            'name' => 'Haircut Biasa',
            'sku' => 'SRV-BC-01',
            'barcode' => '899123456789',
            'item_type' => 'variant_sku',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Haircut Khusus',
                'code' => 'SRV-BC-02',
                'barcode' => '899123456789',
                'base_price' => 50000,
            ]);

        $response->assertSessionHasErrors(['barcode']);
    }

    public function test_rejects_cross_field_collision_where_service_barcode_equals_existing_sku(): void
    {
        ProductItem::create([
            'business_id' => $this->business->id,
            'name' => 'Shampoo Premium',
            'sku' => 'BARANG-SKU-999',
            'barcode' => '111222333444',
            'item_type' => 'variant_sku',
            'is_active' => true,
        ]);

        // Attempt to create a service where barcode equals existing product SKU
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Cuci Rambut Spesial',
                'code' => 'SRV-WSH-01',
                'barcode' => 'BARANG-SKU-999',
                'base_price' => 30000,
            ]);

        $response->assertSessionHasErrors(['barcode']);
    }

    public function test_rejects_cross_field_collision_where_service_sku_equals_existing_barcode(): void
    {
        ProductItem::create([
            'business_id' => $this->business->id,
            'name' => 'Shampoo Premium',
            'sku' => 'BARANG-SKU-888',
            'barcode' => '899999888111',
            'item_type' => 'variant_sku',
            'is_active' => true,
        ]);

        // Attempt to create a service where code (SKU) equals existing product barcode
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Cuci Rambut Spesial',
                'code' => '899999888111',
                'base_price' => 30000,
            ]);

        $response->assertSessionHasErrors(['code']);
    }

    public function test_rejects_intra_payload_collision_between_service_code_and_barcode(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Creambath Herbal',
                'code' => 'SAME-CODE-777',
                'barcode' => 'SAME-CODE-777',
                'base_price' => 70000,
            ]);

        $response->assertSessionHasErrors(['barcode']);
    }

    public function test_allows_same_service_code_and_barcode_in_different_business(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Salon',
            'owner_name' => 'Other Owner',
            'email' => 'other_salon_'.uniqid().'@test.test',
            'phone' => '081234567888',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->business->business_type_id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
        ]);

        ProductItem::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Layanan Toko Lain',
            'sku' => 'SHARED-SRV-CODE',
            'barcode' => 'SHARED-SRV-BARCODE',
            'item_type' => 'variant_sku',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Layanan Toko Saya',
                'code' => 'SHARED-SRV-CODE',
                'barcode' => 'SHARED-SRV-BARCODE',
                'base_price' => 40000,
            ]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('product_items', [
            'business_id' => $this->business->id,
            'sku' => 'SHARED-SRV-CODE',
            'barcode' => 'SHARED-SRV-BARCODE',
        ]);
    }

    public function test_update_service_allows_preserving_its_own_code_and_barcode(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Pijat Bahu',
                'code' => 'SRV-PIJAT-01',
                'barcode' => '899555111001',
                'base_price' => 60000,
            ]);
        $response->assertSessionHasNoErrors();

        $service = Product::where('code', 'SRV-PIJAT-01')->firstOrFail();

        $updateResponse = $this->actingAs($this->user, 'business')
            ->put("http://{$this->appDomain}/master/services/{$service->id}", [
                'name' => 'Pijat Bahu & Punggung Relaksasi',
                'code' => 'SRV-PIJAT-01',
                'barcode' => '899555111001',
                'base_price' => 85000,
            ]);

        $updateResponse->assertSessionHasNoErrors();
        $this->assertEquals('Pijat Bahu & Punggung Relaksasi', $service->fresh()->name);
    }

    public function test_redirect_preserves_query_parameters_via_redirect_back(): void
    {
        $category = ProductCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Refleksi Tubuh',
        ]);

        $filterUrl = "http://{$this->appDomain}/master/services?category={$category->id}&search=relaksasi&page=2";

        $response = $this->actingAs($this->user, 'business')
            ->from($filterUrl)
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Pijat Relaksasi Seluruh Tubuh',
                'code' => 'SRV-RLX-01',
                'product_category_id' => $category->id,
                'base_price' => 150000,
            ]);

        $response->assertRedirect($filterUrl);
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);
    }

    public function test_service_sellable_and_is_show_can_be_toggled_independently(): void
    {
        $createResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services", [
                'name' => 'Potong Rambut Khusus Kasir',
                'code' => 'SRV-IND-01',
                'base_price' => 45000,
                'sellable' => false,
                'is_show' => true,
            ]);

        $createResponse->assertSessionHasNoErrors();

        $service = Product::where('code', 'SRV-IND-01')->firstOrFail();
        $this->assertFalse((bool) $service->sellable);
        $this->assertTrue((bool) $service->is_show);

        $updateResponse = $this->actingAs($this->user, 'business')
            ->put("http://{$this->appDomain}/master/services/{$service->id}", [
                'name' => 'Potong Rambut Khusus Kasir',
                'code' => 'SRV-IND-01',
                'base_price' => 45000,
                'sellable' => true,
                'is_show' => false,
            ]);

        $updateResponse->assertSessionHasNoErrors();

        $service->refresh();
        $this->assertTrue((bool) $service->sellable);
        $this->assertFalse((bool) $service->is_show);
    }

    public function test_import_template_endpoint_returns_binary_excel_download(): void
    {
        Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Zeta',
            'is_active' => true,
        ]);
        Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Alpha',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/services/import-template");

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $templatePath = $response->getFile()->getPathname();
        $sheets = Excel::toArray(new class {}, $templatePath);
        $headers = $sheets[0][0] ?? [];

        $spreadsheet = IOFactory::load($templatePath);
        foreach ($spreadsheet->getAllSheets() as $worksheet) {
            $this->assertTrue($worksheet->getStyle('A1')->getFont()->getBold());
            $this->assertTrue($worksheet->getColumnDimension('A')->getWidth() > 0);
        }

        $this->assertEquals([
            'Kode Layanan',
            'Barcode',
            'Nama Layanan',
            'Kategori',
            'Deskripsi',
            'Tarif Layanan',
            'Status Tampil',
            'Outlet: Cabang Alpha',
            'Outlet: Cabang Zeta',
        ], $headers);
        $this->assertNotContains('Tarif Dasar', $headers);
        $this->assertNotContains('Tipe Produk', $headers);
    }

    public function test_import_job_imports_service_product_using_service_template_headers(): void
    {
        Storage::fake('local');
        $outletAlpha = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Alpha',
            'is_active' => true,
        ]);
        $outletBeta = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Beta',
            'is_active' => true,
        ]);

        $csvContent = implode("\n", [
            'Kode Layanan,Barcode,Nama Layanan,Kategori,Deskripsi,Tarif Layanan,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'SRV-BARBER-99,899888999,Potong Rambut Pompadour,Grooming,Potong rambut model pompadour klimis,45000,Ya,Ya,Tidak',
        ]);
        $filePath = 'imports/test_service_import.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        $job = new ImportProductJob(
            user: $this->user,
            filePath: $filePath,
            businessId: $this->business->id
        );

        $job->handle();

        $service = Product::where('business_id', $this->business->id)
            ->where('code', 'SRV-BARBER-99')
            ->firstOrFail();

        $this->assertEquals('Potong Rambut Pompadour', $service->name);
        $this->assertEquals(ProductTypeEnum::SERVICE, $service->product_type);
        $this->assertEquals(45000, $service->prices()->whereNull('outlet_id')->firstOrFail()->amount);

        $this->assertDatabaseHas('product_items', [
            'business_id' => $this->business->id,
            'sku' => 'SRV-BARBER-99',
            'barcode' => '899888999',
            'name' => 'Potong Rambut Pompadour',
        ]);

        $this->assertDatabaseHas('outlet_product', [
            'product_id' => $service->id,
            'outlet_id' => $outletAlpha->id,
            'is_enabled' => true,
        ]);
        $this->assertDatabaseHas('outlet_product', [
            'product_id' => $service->id,
            'outlet_id' => $outletBeta->id,
            'is_enabled' => false,
        ]);
    }

    public function test_import_job_accepts_legacy_tarif_dasar_header_and_export_matches_service_template(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $csvContent = implode("\n", [
            'Kode Layanan,Barcode,Nama Layanan,Kategori,Deskripsi,Tarif Dasar,Status Tampil',
            'SRV-LEGACY-01,899777666,Creambath Legacy,Perawatan,Creambath kulit kepala,85000,Tidak',
        ]);
        $filePath = 'imports/test_service_legacy.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        $importJob = new ImportProductJob(
            user: $this->user,
            filePath: $filePath,
            businessId: $this->business->id
        );
        $importJob->handle();

        $service = Product::where('business_id', $this->business->id)
            ->where('code', 'SRV-LEGACY-01')
            ->firstOrFail();
        $this->assertEquals(85000, $service->prices()->whereNull('outlet_id')->firstOrFail()->amount);
        $this->assertFalse((bool) $service->is_show);

        $exportJob = new ExportProductJob($this->user, $this->business->id, ['product_type' => 'service']);
        $exportJob->handle();

        $exportedFiles = Storage::disk('public')->files('exports');
        $this->assertCount(1, $exportedFiles);

        $sheets = Excel::toArray(new class {}, Storage::disk('public')->path($exportedFiles[0]));
        $rows = $sheets[0] ?? [];

        $this->assertEquals([
            'Kode Layanan',
            'Barcode',
            'Nama Layanan',
            'Kategori',
            'Deskripsi',
            'Tarif Layanan',
            'Status Tampil',
        ], $rows[0] ?? []);
        $this->assertEquals([
            'SRV-LEGACY-01',
            '899777666',
            'Creambath Legacy',
            'Perawatan',
            'Creambath kulit kepala',
            85000,
            'Tidak',
        ], $rows[1] ?? []);
    }

    public function test_service_import_and_export_are_locked_while_transfer_job_is_running(): void
    {
        Queue::fake();
        Storage::fake('local');

        $lockService = app(ProductTransferLockService::class);

        $exportResponse = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/services/export");
        $exportResponse->assertSessionHas(FlashDataVariable::SUCCESS->value);
        Queue::assertPushed(ExportProductJob::class, 1);

        $indexResponse = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/services");
        $indexResponse->assertStatus(200);
        $indexResponse->assertInertia(fn (Assert $page) => $page
            ->where('activeTransferJob.type', 'export')
            ->where('activeTransferJob.module', 'Produk Layanan')
        );

        $blockedImport = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/services/import", [
                'file' => UploadedFile::fake()->create('services.csv', 10, 'text/csv'),
            ]);
        $blockedImport->assertSessionHas(FlashDataVariable::FAILED->value);
        Queue::assertNotPushed(ImportProductJob::class);

        $lockService->release($this->business->id);
        $this->assertNull($lockService->getActiveJob($this->business->id));
    }

    public function test_show_endpoint_returns_service_details_with_bounded_queries(): void
    {
        $category = ProductCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Perawatan Rambut',
        ]);
        $outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Salon Cabang A',
            'is_active' => true,
        ]);

        $service = Product::create([
            'business_id' => $this->business->id,
            'product_category_id' => $category->id,
            'product_type' => ProductTypeEnum::SERVICE->value,
            'name' => 'Potong & Cuci',
            'code' => 'SRV-SHW-01',
            'is_show' => true,
            'sellable' => true,
        ]);
        $service->prices()->create(['amount' => 65000]);
        $service->outlets()->attach($outlet->id, ['is_enabled' => true, 'is_available' => true]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/master/services/{$service->id}");

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $service->id)
            ->assertJsonPath('data.name', 'Potong & Cuci')
            ->assertJsonPath('data.category.name', 'Perawatan Rambut')
            ->assertJsonPath('data.prices.0.amount', 65000)
            ->assertJsonPath('data.outlets.0.id', $outlet->id);

        $movementSelects = $queries->filter(
            fn ($sql) => str_contains($sql, 'from "inventory_movements"')
        );
        $this->assertCount(0, $movementSelects);
    }
}
