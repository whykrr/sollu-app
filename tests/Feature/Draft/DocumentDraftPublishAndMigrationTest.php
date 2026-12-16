<?php

declare(strict_types=1);

namespace Tests\Feature\Draft;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Draft\DocumentDraft;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAdjustmentItem;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Draft\DocumentDraftService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DocumentDraftPublishAndMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );
        $this->business = Business::create([
            'name' => 'Publish Migration Co',
            'owner_name' => 'Owner',
            'email' => 'pm_'.uniqid().'@test.test',
            'phone' => '0812345',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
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
            'name' => 'Outlet Utama',
            'code' => 'OUT1',
            'address' => 'Jl. 1',
            'phone' => '081',
            'is_active' => true,
        ]);
        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner',
            'email' => 'owner_pm_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'is_root_user' => true,
        ]);
    }

    public function test_consume_on_publish_deletes_only_matching_draft(): void
    {
        $draft = DocumentDraft::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'Will Consume',
            'summary_meta' => [],
            'payload' => [],
            'schema_version' => 1,
            'created_by' => $this->owner->id,
            'assigned_to' => $this->owner->id,
            'last_edited_by' => $this->owner->id,
            'last_edited_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        // Wrong expected type must NOT consume
        app(DocumentDraftService::class)->consumeOnPublish($draft->id, $this->owner, DraftDocumentTypeEnum::StockTransfer);
        $this->assertDatabaseHas('document_drafts', ['id' => $draft->id]);

        // Matching type atomically removes
        app(DocumentDraftService::class)->consumeOnPublish($draft->id, $this->owner, DraftDocumentTypeEnum::StockAdjustment);
        $this->assertDatabaseMissing('document_drafts', ['id' => $draft->id]);
    }

    public function test_prune_command_deletes_only_drafts_older_than_retention(): void
    {
        $expired = DocumentDraft::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'Expired Draft',
            'summary_meta' => [],
            'payload' => [],
            'schema_version' => 1,
            'created_by' => $this->owner->id,
            'assigned_to' => $this->owner->id,
            'last_edited_by' => $this->owner->id,
            'last_edited_at' => now()->subDays(95),
            'expires_at' => now()->subDays(5),
        ]);
        $fresh = DocumentDraft::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'Fresh Draft',
            'summary_meta' => [],
            'payload' => [],
            'schema_version' => 1,
            'created_by' => $this->owner->id,
            'assigned_to' => $this->owner->id,
            'last_edited_by' => $this->owner->id,
            'last_edited_at' => now()->subDays(10),
            'expires_at' => now()->addDays(80),
        ]);

        $this->artisan('drafts:prune --days=90')->assertSuccessful();
        $this->assertDatabaseMissing('document_drafts', ['id' => $expired->id]);
        $this->assertDatabaseHas('document_drafts', ['id' => $fresh->id]);
    }

    public function test_migrate_legacy_command_migrates_legacy_draft_stock_adjustment_idempotently(): void
    {
        $uom = Uom::first() ?? Uom::create(['code' => 'Pcs', 'name' => 'Pcs']);
        $adj = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-LEGACY-001',
            'status' => AdjustmentStatus::Draft,
            'notes' => 'Catatan legacy',
            'created_by' => $this->owner->id,
        ]);
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Gula',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'item_type' => 'variant_sku',
            'name' => 'Gula 1kg',
            'sku' => 'GULA-1',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $inv = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'uom_id' => $uom->id,
            'name' => 'Gula 1kg',
            'is_active' => true,
        ]);
        StockAdjustmentItem::create([
            'stock_adjustment_id' => $adj->id,
            'inventory_item_id' => $inv->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => 'adjustment',
            'qty_change' => 5,
            'unit_cost' => 12000,
            'description' => 'Temuan rak',
        ]);

        // First run migrates and removes legacy row
        $this->artisan('drafts:migrate-legacy --business='.$this->business->id)->assertSuccessful();
        $this->assertDatabaseMissing('stock_adjustments', ['id' => $adj->id]);

        $migrated = DocumentDraft::query()
            ->where('business_id', $this->business->id)
            ->where('document_type', DraftDocumentTypeEnum::StockAdjustment->value)
            ->firstOrFail();

        $this->assertSame($adj->id, $migrated->summary_meta['legacy_id']);
        $this->assertSame(5.0, (float) $migrated->payload['items'][0]['qty_delta']);
        $this->assertSame(5.0, (float) $migrated->payload['items'][0]['qty_change']);
        $this->assertSame('Temuan rak', $migrated->payload['items'][0]['description']);

        // Second run is a clean no-op
        $this->artisan('drafts:migrate-legacy --business='.$this->business->id)->assertSuccessful();
        $this->assertSame(1, DocumentDraft::where('business_id', $this->business->id)->count());
    }
}
