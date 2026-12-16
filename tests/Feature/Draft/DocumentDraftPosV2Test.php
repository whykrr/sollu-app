<?php

declare(strict_types=1);

namespace Tests\Feature\Draft;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\DeviceTypeEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Draft\DocumentDraft;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockAdjustment;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\Pos\PosDeviceAuthCacheService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentDraftPosV2Test extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private OutletDevice $device;

    private User $cashier;

    private User $otherCashier;

    private InventoryItem $inventoryItem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );
        $this->business = Business::create([
            'name' => 'POS Draft Merchant',
            'owner_name' => 'Owner POS',
            'email' => 'pos_draft_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
                'inventory_sod' => ['enabled' => false, 'allow_owner_bypass' => true, 'rules' => ['stock_adjustment' => false]],
            ],
        ]);
        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $proPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
            $this->business->clearMemoizedFeatures();
        }
        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet POS',
            'code' => 'POS1',
            'address' => 'Jl. 1',
            'phone' => '081',
            'is_active' => true,
        ]);
        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir 1',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-draft-dev-001',
            'hardware_fingerprint' => 'pos-draft-sig-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        setPermissionsTeamId($this->business->id);
        $role = Role::firstOrCreate(['name' => 'pos_draft_cashier', 'guard_name' => 'business', 'business_id' => $this->business->id], ['label' => 'Kasir']);
        foreach ([PermissionEnum::INVENTORY_ADJUST_VIEW->value, PermissionEnum::INVENTORY_ADJUST_CREATE->value] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'business']);
        }
        $role->syncPermissions([PermissionEnum::INVENTORY_ADJUST_VIEW->value, PermissionEnum::INVENTORY_ADJUST_CREATE->value]);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Satu',
            'email' => 'k1_'.uniqid().'@t.test',
            'password' => Hash::make('secret123'),
        ]);
        $this->cashier->assignRole($role);
        $this->outlet->users()->attach($this->cashier->id);

        $this->otherCashier = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Dua',
            'email' => 'k2_'.uniqid().'@t.test',
            'password' => Hash::make('secret123'),
        ]);
        $this->otherCashier->assignRole($role);
        $this->outlet->users()->attach($this->otherCashier->id);

        $uom = Uom::first() ?? Uom::create(['code' => 'Pcs', 'name' => 'Pcs']);
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Teh',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'item_type' => 'variant_sku',
            'name' => 'Teh Kotak',
            'sku' => 'TEH-1',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'uom_id' => $uom->id,
            'name' => 'Teh Kotak',
            'is_active' => true,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->inventoryItem->id,
            'current_stock' => 10,
            'average_cost' => 5000,
            'last_cost' => 5000,
            'total_value' => 50000,
        ]);

        Sanctum::actingAs($this->device);
        $this->withHeaders([
            'X-DEVICE-UUID' => 'pos-draft-dev-001',
            'X-HARDWARE-SIGNATURE' => 'pos-draft-sig-001',
        ]);
    }

    public function test_pos_v2_draft_crud_and_sync_push_upsert_delete(): void
    {
        $draftId = (string) Str::uuid();

        // Sync V2 push upsert
        $push = $this->postJson('http://api.sollu.test/v2/pos/sync/push', [
            'batch_id' => (string) Str::uuid(),
            'operations' => [
                [
                    'idempotency_key' => (string) Str::uuid(),
                    'type' => 'document_draft.upsert',
                    'entity_id' => $draftId,
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => [
                        'id' => $draftId,
                        'actor_id' => $this->cashier->id,
                        'document_type' => DraftDocumentTypeEnum::StockAdjustment->value,
                        'payload' => ['notes' => 'Draft offline POS', 'items' => []],
                    ],
                ],
            ],
        ]);
        $push->assertOk();
        $this->assertSame('applied', $push->json('data.results.0.status'), json_encode($push->json()));

        // Cashier sees draft in counts & index; otherCashier does not
        $this->getJson('http://api.sollu.test/v2/pos/drafts/counts?actor_id='.$this->cashier->id)
            ->assertOk()
            ->assertJsonPath('data.total_mine', 1);
        $this->getJson('http://api.sollu.test/v2/pos/drafts/counts?actor_id='.$this->otherCashier->id)
            ->assertOk()
            ->assertJsonPath('data.total_mine', 0);

        // Sync V2 push delete
        $this->postJson('http://api.sollu.test/v2/pos/sync/push', [
            'batch_id' => (string) Str::uuid(),
            'operations' => [
                [
                    'idempotency_key' => (string) Str::uuid(),
                    'type' => 'document_draft.delete',
                    'entity_id' => $draftId,
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => ['id' => $draftId, 'actor_id' => $this->cashier->id],
                ],
            ],
        ])->assertOk()->assertJsonPath('data.results.0.status', 'applied');

        $this->assertDatabaseMissing('document_drafts', ['id' => $draftId]);
    }

    public function test_pos_v2_publish_consumes_draft_and_exclude_drafts_preserves_legacy_compatibility(): void
    {
        // Legacy draft record in main table
        StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-OLD-DRAFT',
            'status' => AdjustmentStatus::Draft,
            'created_by' => $this->cashier->id,
        ]);

        // Old POS client (without exclude_drafts) still sees legacy draft
        $legacyList = $this->getJson('http://api.sollu.test/v2/pos/stock-adjustments?actor_id='.$this->cashier->id)->assertOk();
        $this->assertCount(1, $legacyList->json('data.adjustments'));

        // New POS client (exclude_drafts=1) hides legacy drafts
        $newList = $this->getJson('http://api.sollu.test/v2/pos/stock-adjustments?actor_id='.$this->cashier->id.'&exclude_drafts=1')->assertOk();
        $this->assertCount(0, $newList->json('data.adjustments'));

        // Draft in document_drafts consumed atomically on publish
        $draft = DocumentDraft::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'POS Resume Adj',
            'summary_meta' => [],
            'payload' => [],
            'schema_version' => 1,
            'created_by' => $this->cashier->id,
            'assigned_to' => $this->cashier->id,
            'last_edited_by' => $this->cashier->id,
            'last_edited_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        $this->postJson('http://api.sollu.test/v2/pos/stock-adjustments', [
            'id' => (string) Str::uuid(),
            'draft_id' => $draft->id,
            'actor_id' => $this->cashier->id,
            'is_draft' => false,
            'notes' => 'Dipublish dari draf POS',
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 2,
                    'unit_cost' => 5000,
                ],
            ],
        ])->assertSuccessful();

        $this->assertDatabaseMissing('document_drafts', ['id' => $draft->id]);
    }
}
