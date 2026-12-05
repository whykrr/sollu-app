<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $guard = 'business';

        // 1. Ensure purchase.create.direct permission exists
        $directId = DB::table('permissions')
            ->where('name', 'purchase.create.direct')
            ->where('guard_name', $guard)
            ->value('id');

        if (! $directId) {
            $directId = DB::table('permissions')->insertGetId([
                'name' => 'purchase.create.direct',
                'guard_name' => $guard,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 2. Ensure roles that previously had purchase.receive or purchase.return also have purchase.update
        $updateId = DB::table('permissions')
            ->where('name', 'purchase.update')
            ->where('guard_name', $guard)
            ->value('id');

        $deprecatedIds = DB::table('permissions')
            ->whereIn('name', ['purchase.receive', 'purchase.return'])
            ->where('guard_name', $guard)
            ->pluck('id');

        if ($updateId && $deprecatedIds->isNotEmpty()) {
            $roleIds = DB::table('role_has_permissions')
                ->whereIn('permission_id', $deprecatedIds)
                ->distinct()
                ->pluck('role_id');

            foreach ($roleIds as $roleId) {
                $exists = DB::table('role_has_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $updateId)
                    ->exists();

                if (! $exists) {
                    DB::table('role_has_permissions')->insert([
                        'permission_id' => $updateId,
                        'role_id' => $roleId,
                    ]);
                }
            }
        }

        // 3. Grant purchase.create.direct to roles that already hold both purchase.create and purchase.validate
        $createId = DB::table('permissions')->where('name', 'purchase.create')->where('guard_name', $guard)->value('id');
        $validateId = DB::table('permissions')->where('name', 'purchase.validate')->where('guard_name', $guard)->value('id');

        if ($createId && $validateId && $directId) {
            $managerRoleIds = DB::table('role_has_permissions')
                ->where('permission_id', $createId)
                ->whereIn('role_id', function ($query) use ($validateId) {
                    $query->select('role_id')
                        ->from('role_has_permissions')
                        ->where('permission_id', $validateId);
                })
                ->distinct()
                ->pluck('role_id');

            foreach ($managerRoleIds as $roleId) {
                $exists = DB::table('role_has_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $directId)
                    ->exists();

                if (! $exists) {
                    DB::table('role_has_permissions')->insert([
                        'permission_id' => $directId,
                        'role_id' => $roleId,
                    ]);
                }
            }
        }

        // 4. Remove consolidated deprecated purchase permissions (across all guards)
        $allDeprecatedIds = DB::table('permissions')
            ->whereIn('name', ['purchase.receive', 'purchase.return', 'purchase.return.validate'])
            ->pluck('id');

        if ($allDeprecatedIds->isNotEmpty()) {
            DB::table('role_has_permissions')->whereIn('permission_id', $allDeprecatedIds)->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $allDeprecatedIds)->delete();
            DB::table('permissions')->whereIn('id', $allDeprecatedIds)->delete();
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        $now = now();
        $guard = 'business';

        $directIds = DB::table('permissions')
            ->where('name', 'purchase.create.direct')
            ->where('guard_name', $guard)
            ->pluck('id');

        if ($directIds->isNotEmpty()) {
            DB::table('role_has_permissions')->whereIn('permission_id', $directIds)->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $directIds)->delete();
            DB::table('permissions')->whereIn('id', $directIds)->delete();
        }

        foreach (['purchase.receive', 'purchase.return', 'purchase.return.validate'] as $name) {
            $exists = DB::table('permissions')
                ->where('name', $name)
                ->where('guard_name', $guard)
                ->exists();

            if (! $exists) {
                DB::table('permissions')->insert([
                    'name' => $name,
                    'guard_name' => $guard,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
