<?php

declare(strict_types=1);

namespace Tests\Feature\Draft;

use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Draft\DocumentDraft;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentDraftCrudTest extends TestCase
{
    use RefreshDatabase;

    private Business $businessA;

    private Business $businessB;

    private Outlet $outletA1;

    private Outlet $outletA2;

    private User $ownerA;

    private User $staffA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );
        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();

        $this->businessA = Business::create([
            'name' => 'Bisnis Draft A',
            'owner_name' => 'Owner A',
            'email' => 'draft_a_'.uniqid().'@test.test',
            'phone' => '08111111111',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
        ]);
        $this->businessB = Business::create([
            'name' => 'Bisnis Draft B',
            'owner_name' => 'Owner B',
            'email' => 'draft_b_'.uniqid().'@test.test',
            'phone' => '08222222222',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
        ]);

        if ($proPlan) {
            foreach ([$this->businessA, $this->businessB] as $b) {
                Subscription::create([
                    'business_id' => $b->id,
                    'plan_id' => $proPlan->id,
                    'status' => SubscriptionStatus::Active,
                    'billing_cycle' => 'monthly',
                    'started_at' => now()->subDay(),
                    'expired_at' => now()->addMonth(),
                ]);
                $b->clearMemoizedFeatures();
            }
        }

        $this->outletA1 = Outlet::create([
            'business_id' => $this->businessA->id,
            'name' => 'Outlet A1',
            'code' => 'A1',
            'address' => 'Jl. 1',
            'phone' => '081111',
            'is_active' => true,
        ]);
        $this->outletA2 = Outlet::create([
            'business_id' => $this->businessA->id,
            'name' => 'Outlet A2',
            'code' => 'A2',
            'address' => 'Jl. 2',
            'phone' => '082222',
            'is_active' => true,
        ]);

        $this->ownerA = User::create([
            'business_id' => $this->businessA->id,
            'name' => 'Owner A',
            'email' => 'owner_a_'.uniqid().'@test.test',
            'email_verified_at' => now(),
            'password' => Hash::make('secret123'),
            'is_root_user' => true,
        ]);
        $this->staffA = User::create([
            'business_id' => $this->businessA->id,
            'name' => 'Staff A',
            'email' => 'staff_a_'.uniqid().'@test.test',
            'email_verified_at' => now(),
            'password' => Hash::make('secret123'),
            'is_root_user' => false,
        ]);
        $this->ownerB = User::create([
            'business_id' => $this->businessB->id,
            'name' => 'Owner B',
            'email' => 'owner_b_'.uniqid().'@test.test',
            'email_verified_at' => now(),
            'password' => Hash::make('secret123'),
            'is_root_user' => true,
        ]);

        setPermissionsTeamId($this->businessA->id);
        Permission::firstOrCreate(['name' => PermissionEnum::INVENTORY_ADJUST_CREATE->value, 'guard_name' => 'business']);
        $role = Role::firstOrCreate([
            'name' => 'staff_draft_a',
            'guard_name' => 'business',
            'business_id' => $this->businessA->id,
        ], ['label' => 'Staff']);
        $role->syncPermissions([PermissionEnum::INVENTORY_ADJUST_CREATE->value]);
        $this->staffA->assignRole($role);
        $this->outletA1->users()->attach($this->staffA->id);
    }

    public function test_saves_completely_empty_and_partial_drafts_without_domain_validation(): void
    {
        $response = $this->actingAs($this->ownerA, 'business')
            ->postJson(route('api.internal.drafts.store'), [
                'document_type' => DraftDocumentTypeEnum::PurchaseOrder->value,
                'outlet_id' => $this->outletA1->id,
                'payload' => ['notes' => 'belum ada supplier atau barang'],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.document_type', 'purchase_order')
            ->assertJsonPath('data.assigned_to', $this->ownerA->id);

        $this->assertDatabaseHas('document_drafts', [
            'business_id' => $this->businessA->id,
            'created_by' => $this->ownerA->id,
            'assigned_to' => $this->ownerA->id,
        ]);
    }

    public function test_rejects_payload_exceeding_1mb_limit(): void
    {
        $hugeText = str_repeat('a', (1024 * 1024) + 50);

        $response = $this->actingAs($this->ownerA, 'business')
            ->postJson(route('api.internal.drafts.store'), [
                'document_type' => DraftDocumentTypeEnum::PurchaseOrder->value,
                'outlet_id' => $this->outletA1->id,
                'payload' => ['notes' => $hugeText],
            ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['payload']);
    }

    public function test_enforces_multi_tenant_and_per_user_privacy(): void
    {
        $draft = DocumentDraft::create([
            'business_id' => $this->businessA->id,
            'outlet_id' => $this->outletA1->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'Draf Privat Owner A',
            'summary_meta' => [],
            'payload' => ['notes' => 'rahasia'],
            'schema_version' => 1,
            'created_by' => $this->ownerA->id,
            'assigned_to' => $this->ownerA->id,
            'last_edited_by' => $this->ownerA->id,
            'last_edited_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        // Another user in same business without drafts.manage_all cannot view or edit
        $this->actingAs($this->staffA, 'business')
            ->getJson(route('api.internal.drafts.show', $draft->id))
            ->assertForbidden();

        // Another tenant gets 404
        $this->actingAs($this->ownerB, 'business')
            ->getJson(route('api.internal.drafts.show', $draft->id))
            ->assertNotFound();
    }

    public function test_counts_endpoint_scopes_module_badges_to_active_outlet_while_keeping_total_cross_outlet(): void
    {
        DocumentDraft::create([
            'business_id' => $this->businessA->id,
            'outlet_id' => $this->outletA1->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'Adj A1',
            'summary_meta' => [],
            'payload' => [],
            'schema_version' => 1,
            'created_by' => $this->ownerA->id,
            'assigned_to' => $this->ownerA->id,
            'last_edited_by' => $this->ownerA->id,
            'last_edited_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);
        DocumentDraft::create([
            'business_id' => $this->businessA->id,
            'outlet_id' => $this->outletA2->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'Adj A2',
            'summary_meta' => [],
            'payload' => [],
            'schema_version' => 1,
            'created_by' => $this->ownerA->id,
            'assigned_to' => $this->ownerA->id,
            'last_edited_by' => $this->ownerA->id,
            'last_edited_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        $response = $this->actingAs($this->ownerA, 'business')
            ->withSession(['selected_outlet_'.$this->ownerA->id => $this->outletA1->id])
            ->getJson(route('api.internal.drafts.counts'));

        $response->assertOk()
            ->assertJsonPath('data.total_mine', 2)
            ->assertJsonPath('data.by_type_all.stock_adjustment', 2)
            ->assertJsonPath('data.by_type_for_active_outlet.stock_adjustment', 1);
    }
}
