<?php

declare(strict_types=1);

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\BusinessType;
use App\Support\Enums\FrontendEnumProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSION_NAME = PermissionEnum::REPORT_PROFIT_LOSS->value;

    private const BACKUP_TABLE = 'bt_adv_reports_repair_backup';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $now = now();

        DB::transaction(function () use ($now): void {
            if (Schema::hasTable('permissions')) {
                $permission = DB::table('permissions')
                    ->where('name', self::PERMISSION_NAME)
                    ->where('guard_name', 'business')
                    ->first();

                if (! $permission) {
                    $permissionId = DB::table('permissions')->insertGetId([
                        'name' => self::PERMISSION_NAME,
                        'guard_name' => 'business',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $permissionId = $permission->id;
                }

                if (Schema::hasTable('roles') && Schema::hasTable('role_has_permissions')) {
                    $ownerRoleIds = DB::table('roles')
                        ->where('name', RoleEnum::OWNER->value)
                        ->where('guard_name', 'business')
                        ->pluck('id');

                    foreach ($ownerRoleIds as $roleId) {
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

            if (Schema::hasTable('business_types')) {
                if (! Schema::hasTable(self::BACKUP_TABLE)) {
                    Schema::create(self::BACKUP_TABLE, function (Blueprint $table): void {
                        $table->unsignedBigInteger('business_type_id')->primary();
                    });
                }

                $businessTypes = DB::table('business_types')
                    ->whereNotNull('features')
                    ->get(['id', 'features']);

                foreach ($businessTypes as $bt) {
                    $features = json_decode((string) $bt->features, true);
                    if (! is_array($features)) {
                        continue;
                    }

                    if (
                        in_array(FeatureEnum::REPORT_SALES->value, $features, true)
                        && ! in_array(FeatureEnum::ADVANCED_REPORTS->value, $features, true)
                    ) {
                        $features[] = FeatureEnum::ADVANCED_REPORTS->value;

                        DB::table('business_types')
                            ->where('id', $bt->id)
                            ->update(['features' => json_encode(array_values(array_unique($features)))]);

                        DB::table(self::BACKUP_TABLE)->insertOrIgnore([
                            'business_type_id' => $bt->id,
                        ]);
                    }
                }
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        BusinessType::clearCache();
        FrontendEnumProvider::clearCache();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            if (Schema::hasTable('permissions')) {
                $permission = DB::table('permissions')
                    ->where('name', self::PERMISSION_NAME)
                    ->where('guard_name', 'business')
                    ->first();

                if ($permission) {
                    if (Schema::hasTable('role_has_permissions')) {
                        DB::table('role_has_permissions')->where('permission_id', $permission->id)->delete();
                    }
                    if (Schema::hasTable('model_has_permissions')) {
                        DB::table('model_has_permissions')->where('permission_id', $permission->id)->delete();
                    }
                    DB::table('permissions')->where('id', $permission->id)->delete();
                }
            }

            if (Schema::hasTable(self::BACKUP_TABLE) && Schema::hasTable('business_types')) {
                $repairedIds = DB::table(self::BACKUP_TABLE)->pluck('business_type_id');
                if ($repairedIds->isNotEmpty()) {
                    $businessTypes = DB::table('business_types')
                        ->whereIn('id', $repairedIds)
                        ->whereNotNull('features')
                        ->get(['id', 'features']);

                    foreach ($businessTypes as $bt) {
                        $features = json_decode((string) $bt->features, true);
                        if (! is_array($features)) {
                            continue;
                        }

                        $reverted = array_values(array_diff($features, [FeatureEnum::ADVANCED_REPORTS->value]));
                        DB::table('business_types')
                            ->where('id', $bt->id)
                            ->update(['features' => json_encode($reverted)]);
                    }
                }
            }

            Schema::dropIfExists(self::BACKUP_TABLE);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        BusinessType::clearCache();
        FrontendEnumProvider::clearCache();
    }
};
