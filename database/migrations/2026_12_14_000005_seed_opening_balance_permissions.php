<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Support\Enums\FrontendEnumProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private array $permissions = [
        PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value,
        PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value,
        PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE->value,
        PermissionEnum::INVENTORY_OPENING_BALANCE_VALIDATE->value,
        PermissionEnum::INVENTORY_OPENING_BALANCE_DELETE->value,
        PermissionEnum::INVENTORY_OPENING_BALANCE_LOCK->value,
    ];

    public function up(): void
    {
        $now = now();

        DB::transaction(function () use ($now): void {
            if (! Schema::hasTable('permissions')) {
                return;
            }

            $permissionIds = [];
            foreach ($this->permissions as $name) {
                $existing = DB::table('permissions')
                    ->where('name', $name)
                    ->where('guard_name', 'business')
                    ->first();

                if ($existing) {
                    $permissionIds[] = $existing->id;
                } else {
                    $permissionIds[] = DB::table('permissions')->insertGetId([
                        'name' => $name,
                        'guard_name' => 'business',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            if (Schema::hasTable('roles') && Schema::hasTable('role_has_permissions')) {
                $ownerRoleIds = DB::table('roles')
                    ->where('name', RoleEnum::OWNER->value)
                    ->where('guard_name', 'business')
                    ->pluck('id');

                foreach ($ownerRoleIds as $roleId) {
                    foreach ($permissionIds as $permissionId) {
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
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        FrontendEnumProvider::clearCache();
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (! Schema::hasTable('permissions')) {
                return;
            }

            $ids = DB::table('permissions')
                ->whereIn('name', $this->permissions)
                ->where('guard_name', 'business')
                ->pluck('id');

            if ($ids->isEmpty()) {
                return;
            }

            if (Schema::hasTable('role_has_permissions')) {
                DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            }

            if (Schema::hasTable('model_has_permissions')) {
                DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
            }

            DB::table('permissions')->whereIn('id', $ids)->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        FrontendEnumProvider::clearCache();
    }
};
