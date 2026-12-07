<?php

declare(strict_types=1);

namespace Tests\Feature\App\Settings;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\ReceiptLogoSourceEnum;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\User;
use App\Services\Pos\PosSettingsPayloadBuilder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OutletLogoAndReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.page_paths' => [resource_path('js/Pages/App')]]);
        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Outlet Logo Test Business',
            'owner_name' => 'Owner',
            'email' => 'biz_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner User',
            'email' => 'owner_'.uniqid().'@test.test',
            'password' => bcrypt('password123'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);

        setPermissionsTeamId($this->business->id);
        $this->user->givePermissionTo([
            PermissionEnum::OUTLET_VIEW->value,
            PermissionEnum::OUTLET_UPDATE->value,
            PermissionEnum::SETTING_RECEIPT->value,
            PermissionEnum::SETTING_SALES->value,
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Utama',
            'address' => 'Jl. Merdeka No. 10',
            'phone' => '0811111111',
            'email' => 'utama@test.test',
            'is_active' => true,
            'is_main_outlet' => true,
        ]);
    }

    public function test_user_can_upload_replace_and_remove_outlet_logo(): void
    {
        Storage::fake('public');

        $file1 = UploadedFile::fake()->image('outlet1.png', 300, 300);

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/{$this->outlet->id}", [
                '_method' => 'PUT',
                'name' => $this->outlet->name,
                'logo' => $file1,
            ]);

        $response->assertRedirect();
        $this->outlet->refresh();

        $this->assertNotNull($this->outlet->logo_url);
        $firstRelativePath = ltrim(str_replace('/storage/', '', (string) $this->outlet->logo_url), '/');
        Storage::disk('public')->assertExists($firstRelativePath);

        // Replace with a second logo and ensure old file is deleted
        $file2 = UploadedFile::fake()->image('outlet2.png', 300, 300);

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/{$this->outlet->id}", [
                '_method' => 'PUT',
                'name' => $this->outlet->name,
                'logo' => $file2,
            ])
            ->assertRedirect();

        $this->outlet->refresh();
        $secondRelativePath = ltrim(str_replace('/storage/', '', (string) $this->outlet->logo_url), '/');
        $this->assertNotEquals($firstRelativePath, $secondRelativePath);
        Storage::disk('public')->assertMissing($firstRelativePath);
        Storage::disk('public')->assertExists($secondRelativePath);

        // Remove outlet logo
        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/{$this->outlet->id}", [
                '_method' => 'PUT',
                'name' => $this->outlet->name,
                'remove_logo' => true,
            ])
            ->assertRedirect();

        $this->outlet->refresh();
        $this->assertNull($this->outlet->logo_url);
        Storage::disk('public')->assertMissing($secondRelativePath);
    }

    public function test_outlet_logo_upload_rejects_non_image_file(): void
    {
        Storage::fake('public');

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/{$this->outlet->id}", [
                '_method' => 'PUT',
                'name' => $this->outlet->name,
                'logo' => UploadedFile::fake()->create('not-an-image.pdf', 100),
            ]);

        $response->assertSessionHasErrors('logo');
    }

    public function test_user_cannot_update_outlet_belonging_to_another_business(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Business',
            'owner_name' => 'Other Owner',
            'email' => 'other_'.uniqid().'@test.test',
            'phone' => '08199999999',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->business->business_type_id,
        ]);

        $otherOutlet = Outlet::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Outlet',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/{$otherOutlet->id}", [
                '_method' => 'PUT',
                'name' => 'Hacked Name',
            ]);

        $response->assertStatus(403);
    }

    public function test_receipt_setting_saves_logo_source_and_preserves_auto_print(): void
    {
        OutletSetting::create([
            'outlet_id' => $this->outlet->id,
            'category' => 'receipt',
            'key' => 'layout_config',
            'value' => [
                'paper_size' => '58mm',
                'auto_print' => false,
                'show_logo' => true,
            ],
        ]);

        $payload = [
            'outlet_id' => $this->outlet->id,
            'paper_size' => '80mm',
            'show_logo' => true,
            'logo_source' => ReceiptLogoSourceEnum::Business->value,
            'show_address' => true,
            'show_phone' => true,
            'show_email' => false,
            'show_cashier_name' => true,
            'show_customer_name' => true,
            'show_order_type' => true,
            'show_modifiers' => true,
            'show_item_notes' => true,
            'show_tax_detail' => true,
            'show_service_charge' => false,
            'show_qr_code' => false,
        ];

        $this->actingAs($this->user, 'business')
            ->put("http://{$this->appDomain}/settings/receipt", $payload)
            ->assertRedirect();

        $saved = OutletSetting::where('outlet_id', $this->outlet->id)
            ->where('category', 'receipt')
            ->where('key', 'layout_config')
            ->firstOrFail();

        $this->assertEquals(ReceiptLogoSourceEnum::Business->value, $saved->value['logo_source']);
        $this->assertFalse($saved->value['auto_print']);
    }

    public function test_pos_settings_payload_builder_resolves_logo_levels_correctly(): void
    {
        $builder = app(PosSettingsPayloadBuilder::class);

        $this->business->update(['logo' => 'business/image/biz-logo.webp']);
        $this->outlet->update(['logo_url' => '/storage/outlets/image/outlet-logo.webp']);
        $this->outlet->refresh();

        // 1. logo_source = 'outlet' & both logos set -> Outlet overrides Business
        $settingOutletMode = OutletSetting::create([
            'outlet_id' => $this->outlet->id,
            'category' => 'receipt',
            'key' => 'layout_config',
            'value' => [
                'paper_size' => '58mm',
                'show_logo' => true,
                'logo_source' => ReceiptLogoSourceEnum::Outlet->value,
            ],
        ]);

        $structured1 = $builder->buildStructuredSettings($this->outlet, collect([$settingOutletMode]));
        $this->assertEquals('outlet', $structured1['receipt']['logo_source']);
        $this->assertEquals('outlet', $structured1['receipt']['resolved_logo_source']);
        $this->assertStringEndsWith('/storage/outlets/image/outlet-logo.webp', $structured1['receipt']['logo_url']);

        // 2. logo_source = 'business' & both logos set -> Forces Business logo
        $settingOutletMode->update([
            'value' => [
                'paper_size' => '58mm',
                'show_logo' => true,
                'logo_source' => ReceiptLogoSourceEnum::Business->value,
            ],
        ]);
        $structured2 = $builder->buildStructuredSettings($this->outlet, collect([$settingOutletMode->fresh()]));
        $this->assertEquals('business', $structured2['receipt']['logo_source']);
        $this->assertEquals('business', $structured2['receipt']['resolved_logo_source']);
        $this->assertStringEndsWith('/storage/business/image/biz-logo.webp', $structured2['receipt']['logo_url']);

        // 3. logo_source = 'outlet' & outlet has NO logo -> Fallbacks to Business logo
        $this->outlet->update(['logo_url' => null]);
        $this->outlet->refresh();
        $settingOutletMode->update([
            'value' => [
                'paper_size' => '58mm',
                'show_logo' => true,
                'logo_source' => ReceiptLogoSourceEnum::Outlet->value,
            ],
        ]);
        $structured3 = $builder->buildStructuredSettings($this->outlet, collect([$settingOutletMode->fresh()]));
        $this->assertEquals('outlet', $structured3['receipt']['logo_source']);
        $this->assertEquals('business', $structured3['receipt']['resolved_logo_source']);
        $this->assertStringEndsWith('/storage/business/image/biz-logo.webp', $structured3['receipt']['logo_url']);

        // 4. logo_source = 'business' & business has NO logo (even if outlet has logo) -> null
        $this->business->update(['logo' => null]);
        $this->outlet->update(['logo_url' => '/storage/outlets/image/outlet-logo.webp']);
        $this->outlet->refresh();
        $settingOutletMode->update([
            'value' => [
                'paper_size' => '58mm',
                'show_logo' => true,
                'logo_source' => ReceiptLogoSourceEnum::Business->value,
            ],
        ]);
        $structured4 = $builder->buildStructuredSettings($this->outlet, collect([$settingOutletMode->fresh()]));
        $this->assertEquals('business', $structured4['receipt']['logo_source']);
        $this->assertNull($structured4['receipt']['resolved_logo_source']);
        $this->assertNull($structured4['receipt']['logo_url']);
    }
}
