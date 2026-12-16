<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Support\Enums\FrontendEnumProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->nullable()->constrained('outlets')->nullOnDelete();

            $table->string('document_type', 64);
            $table->string('title', 180);
            $table->json('summary_meta')->nullable();
            $table->json('payload');
            $table->unsignedSmallInteger('schema_version')->default(1);

            // Ownership & Single-Holder Handover
            $table->foreignUuid('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('assigned_to')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->string('handover_note', 500)->nullable();

            $table->foreignUuid('last_edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_edited_at')->useCurrent();
            $table->timestamp('expires_at')->index();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['business_id', 'assigned_to', 'deleted_at', 'updated_at'], 'idx_drafts_my_list');
            $table->index(['business_id', 'created_by', 'assigned_to', 'deleted_at'], 'idx_drafts_handed_over');
            $table->index(['business_id', 'assigned_to', 'document_type', 'outlet_id', 'deleted_at'], 'idx_drafts_module_badge');
        });

        // Register drafts.manage_all permission & attach to Owner / Manager roles
        if (Schema::hasTable('permissions')) {
            $now = now();
            $permName = PermissionEnum::DRAFTS_MANAGE_ALL->value;
            $existing = DB::table('permissions')
                ->where('name', $permName)
                ->where('guard_name', 'business')
                ->first();

            $permissionId = $existing
                ? $existing->id
                : DB::table('permissions')->insertGetId([
                    'name' => $permName,
                    'guard_name' => 'business',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            if (Schema::hasTable('roles') && Schema::hasTable('role_has_permissions')) {
                $roleIds = DB::table('roles')
                    ->whereIn('name', [RoleEnum::OWNER->value, RoleEnum::MANAGER->value])
                    ->where('guard_name', 'business')
                    ->pluck('id');

                foreach ($roleIds as $roleId) {
                    $attached = DB::table('role_has_permissions')
                        ->where('permission_id', $permissionId)
                        ->where('role_id', $roleId)
                        ->exists();

                    if (! $attached) {
                        DB::table('role_has_permissions')->insert([
                            'permission_id' => $permissionId,
                            'role_id' => $roleId,
                        ]);
                    }
                }
            }
        }

        $this->flushCaches();
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')
                ->where('name', PermissionEnum::DRAFTS_MANAGE_ALL->value)
                ->where('guard_name', 'business')
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                if (Schema::hasTable('role_has_permissions')) {
                    DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
                }
                if (Schema::hasTable('model_has_permissions')) {
                    DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
                }
                DB::table('permissions')->whereIn('id', $ids)->delete();
            }
        }

        Schema::dropIfExists('document_drafts');

        $this->flushCaches();
    }

    private function flushCaches(): void
    {
        if (class_exists(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        Cache::forget('system:frontend_enums');
        if (class_exists(FrontendEnumProvider::class)) {
            FrontendEnumProvider::clearCache();
        }
    }
};
