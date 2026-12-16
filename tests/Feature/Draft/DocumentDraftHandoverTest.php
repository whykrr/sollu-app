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
use App\Notifications\DraftAssignedNotification;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentDraftHandoverTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet1;

    private Outlet $outlet2;

    private User $creator;

    private User $eligibleRecipient;

    private User $noOutletRecipient;

    private User $noPermRecipient;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );
        $this->business = Business::create([
            'name' => 'Handover Co',
            'owner_name' => 'Owner',
            'email' => 'handover_'.uniqid().'@test.test',
            'phone' => '08123456',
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

        $this->outlet1 = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang 1',
            'code' => 'CB1',
            'address' => 'Jl. 1',
            'phone' => '081',
            'is_active' => true,
        ]);
        $this->outlet2 = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang 2',
            'code' => 'CB2',
            'address' => 'Jl. 2',
            'phone' => '082',
            'is_active' => true,
        ]);

        setPermissionsTeamId($this->business->id);
        foreach ([
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::DRAFTS_MANAGE_ALL->value,
        ] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'business']);
        }

        $creatorRole = Role::firstOrCreate(['name' => 'adj_creator', 'guard_name' => 'business', 'business_id' => $this->business->id], ['label' => 'Creator']);
        $creatorRole->syncPermissions([PermissionEnum::INVENTORY_ADJUST_CREATE->value]);

        $managerRole = Role::firstOrCreate(['name' => 'draft_manager', 'guard_name' => 'business', 'business_id' => $this->business->id], ['label' => 'Manager']);
        $managerRole->syncPermissions([PermissionEnum::DRAFTS_MANAGE_ALL->value]);

        $this->creator = User::create(['business_id' => $this->business->id, 'name' => 'Creator', 'email' => 'cr_'.uniqid().'@t.test', 'email_verified_at' => now(), 'password' => Hash::make('secret123')]);
        $this->creator->assignRole($creatorRole);
        $this->outlet1->users()->attach($this->creator->id);

        $this->eligibleRecipient = User::create(['business_id' => $this->business->id, 'name' => 'Recipient OK', 'email' => 'ok_'.uniqid().'@t.test', 'email_verified_at' => now(), 'password' => Hash::make('secret123')]);
        $this->eligibleRecipient->assignRole($creatorRole);
        $this->outlet1->users()->attach($this->eligibleRecipient->id);

        $this->noOutletRecipient = User::create(['business_id' => $this->business->id, 'name' => 'No Outlet', 'email' => 'noo_'.uniqid().'@t.test', 'email_verified_at' => now(), 'password' => Hash::make('secret123')]);
        $this->noOutletRecipient->assignRole($creatorRole);
        $this->outlet2->users()->attach($this->noOutletRecipient->id);

        $this->noPermRecipient = User::create(['business_id' => $this->business->id, 'name' => 'No Perm', 'email' => 'nop_'.uniqid().'@t.test', 'email_verified_at' => now(), 'password' => Hash::make('secret123')]);
        $this->outlet1->users()->attach($this->noPermRecipient->id);

        $this->manager = User::create(['business_id' => $this->business->id, 'name' => 'Team Manager', 'email' => 'mgr_'.uniqid().'@t.test', 'email_verified_at' => now(), 'password' => Hash::make('secret123')]);
        $this->manager->assignRole($managerRole);
    }

    public function test_assign_handover_validates_eligibility_sends_notification_and_supports_reclaim(): void
    {
        Notification::fake();

        $draft = DocumentDraft::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet1->id,
            'document_type' => DraftDocumentTypeEnum::StockAdjustment,
            'title' => 'Draf Koreksi',
            'summary_meta' => [],
            'payload' => ['notes' => 'tolong lanjutkan'],
            'schema_version' => 1,
            'created_by' => $this->creator->id,
            'assigned_to' => $this->creator->id,
            'last_edited_by' => $this->creator->id,
            'last_edited_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        // Rejects user without outlet access
        $this->actingAs($this->creator, 'business')
            ->postJson(route('api.internal.drafts.assign', $draft->id), [
                'assignee_id' => $this->noOutletRecipient->id,
            ])->assertStatus(422);

        // Rejects user without create permission
        $this->actingAs($this->creator, 'business')
            ->postJson(route('api.internal.drafts.assign', $draft->id), [
                'assignee_id' => $this->noPermRecipient->id,
            ])->assertStatus(422);

        // Assignable users includes only eligibleRecipient
        $assignable = $this->actingAs($this->creator, 'business')
            ->getJson(route('api.internal.drafts.assignable-users', $draft->id))
            ->assertOk()
            ->json('data');
        $this->assertSame([$this->eligibleRecipient->id], array_column($assignable, 'id'));

        // Assign to eligible user succeeds and dispatches DraftAssignedNotification
        $this->actingAs($this->creator, 'business')
            ->postJson(route('api.internal.drafts.assign', $draft->id), [
                'assignee_id' => $this->eligibleRecipient->id,
                'handover_note' => 'Mohon cek fisik dulu',
            ])->assertOk()
            ->assertJsonPath('data.assigned_to', $this->eligibleRecipient->id)
            ->assertJsonPath('data.handover_note', 'Mohon cek fisik dulu');

        Notification::assertSentTo($this->eligibleRecipient, DraftAssignedNotification::class);

        // Former holder (creator) can no longer edit handed-over draft
        $this->actingAs($this->creator, 'business')
            ->putJson(route('api.internal.drafts.update', $draft->id), [
                'payload' => ['notes' => 'diubah tanpa izin'],
            ])->assertForbidden();

        // Creator can reclaim back
        $this->actingAs($this->creator, 'business')
            ->postJson(route('api.internal.drafts.reclaim', $draft->id))
            ->assertOk()
            ->assertJsonPath('data.assigned_to', $this->creator->id);
    }

    public function test_team_tab_requires_manage_all_permission(): void
    {
        $this->actingAs($this->creator, 'business')
            ->get(route('drafts.index', ['tab' => 'team']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.tab', 'mine')
                ->where('canManageTeam', false)
            );

        $this->actingAs($this->manager, 'business')
            ->get(route('drafts.index', ['tab' => 'team']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.tab', 'team')
                ->where('canManageTeam', true)
            );
    }
}
