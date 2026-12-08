<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\BusinessType;
use App\Models\Feature;
use App\Models\SubscriptionPlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // 1. Register or update `sales_invoice` feature (Pro)
        $salesInvoiceId = DB::table('features')->where('code', 'sales_invoice')->value('id');
        if (! $salesInvoiceId) {
            $salesInvoiceId = (string) Str::uuid();
            DB::table('features')->insert([
                'id' => $salesInvoiceId,
                'code' => 'sales_invoice',
                'name' => 'Faktur Penjualan & Piutang',
                'description' => 'Penerbitan faktur penjualan bertermin, pencatatan cicilan/DP & piutang pelanggan, cetak faktur/kwitansi/surat jalan, dan persetujuan supervisi.',
                'module' => 'transactions',
                'group' => 'pos_and_transactions',
                'group_label' => 'Transaksi & Kasir',
                'sort_order' => 40,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 2. Register or update `cash_flow` feature (Basic & Pro)
        $cashFlowId = DB::table('features')->where('code', 'cash_flow')->value('id');
        if (! $cashFlowId) {
            $cashFlowId = (string) Str::uuid();
            DB::table('features')->insert([
                'id' => $cashFlowId,
                'code' => 'cash_flow',
                'name' => 'Kas & Arus Kas Operasional',
                'description' => 'Pencatatan pemasukan dan pengeluaran kas di luar penjualan berbasis kategori, lampiran bukti, voucher PDF, dan sinkronisasi shift kasir.',
                'module' => 'transactions',
                'group' => 'pos_and_transactions',
                'group_label' => 'Transaksi & Kasir',
                'sort_order' => 45,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 3. Migrate plan_features from legacy (`transaction_invoice`, `invoice_debt`) -> `sales_invoice`
        $legacyFeatureIds = DB::table('features')
            ->whereIn('code', ['transaction_invoice', 'invoice_debt'])
            ->pluck('id');

        $proPlanIds = DB::table('subscription_plans')
            ->whereIn('code', ['pro', 'ultimate', 'enterprise'])
            ->pluck('id');

        if ($legacyFeatureIds->isNotEmpty()) {
            $legacyPlanIds = DB::table('plan_features')
                ->whereIn('feature_id', $legacyFeatureIds)
                ->pluck('plan_id');
            $proPlanIds = $proPlanIds->merge($legacyPlanIds)->unique();
        }

        foreach ($proPlanIds as $planId) {
            $exists = DB::table('plan_features')
                ->where('plan_id', $planId)
                ->where('feature_id', $salesInvoiceId)
                ->exists();
            if (! $exists) {
                DB::table('plan_features')->insert([
                    'plan_id' => $planId,
                    'feature_id' => $salesInvoiceId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Attach `cash_flow` to basic, pro, ultimate, enterprise
        $cashFlowPlanIds = DB::table('subscription_plans')
            ->whereIn('code', ['basic', 'pro', 'ultimate', 'enterprise'])
            ->pluck('id');

        foreach ($cashFlowPlanIds as $planId) {
            $exists = DB::table('plan_features')
                ->where('plan_id', $planId)
                ->where('feature_id', $cashFlowId)
                ->exists();
            if (! $exists) {
                DB::table('plan_features')->insert([
                    'plan_id' => $planId,
                    'feature_id' => $cashFlowId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Remove legacy feature rows
        if ($legacyFeatureIds->isNotEmpty()) {
            DB::table('plan_features')->whereIn('feature_id', $legacyFeatureIds)->delete();
            DB::table('features')->whereIn('id', $legacyFeatureIds)->delete();
        }

        // 4. Sync business_types.features
        $businessTypes = DB::table('business_types')->whereNotNull('features')->get();
        foreach ($businessTypes as $bt) {
            $features = json_decode((string) $bt->features, true);
            if (! is_array($features)) {
                continue;
            }

            $hasLegacy = in_array('transaction_invoice', $features, true)
                || in_array('invoice_debt', $features, true)
                || in_array('pos', $features, true);

            $features = array_values(array_diff($features, ['transaction_invoice', 'invoice_debt']));

            if ($hasLegacy) {
                $features[] = 'sales_invoice';
                $features[] = 'cash_flow';
            }

            DB::table('business_types')->where('id', $bt->id)->update([
                'features' => json_encode(array_values(array_unique($features))),
            ]);
        }

        // 5. Migrate businesses.settings['active_features']
        DB::table('businesses')->whereNotNull('settings')->orderBy('id')->chunk(100, function ($businesses) {
            foreach ($businesses as $business) {
                $settings = json_decode((string) $business->settings, true);
                if (! is_array($settings) || ! isset($settings['active_features']) || ! is_array($settings['active_features'])) {
                    continue;
                }

                $active = $settings['active_features'];
                $hadLegacy = in_array('transaction_invoice', $active, true) || in_array('invoice_debt', $active, true);
                $active = array_values(array_diff($active, ['transaction_invoice', 'invoice_debt']));
                if ($hadLegacy) {
                    $active[] = 'sales_invoice';
                }

                $settings['active_features'] = array_values(array_unique($active));
                DB::table('businesses')->where('id', $business->id)->update([
                    'settings' => json_encode($settings),
                ]);
            }
        });

        // 6. Sync permissions table (insert new permissions & remove deprecated ones)
        $permRecords = array_map(fn (PermissionEnum $permission) => [
            'name' => $permission->value,
            'guard_name' => 'business',
            'created_at' => $now,
            'updated_at' => $now,
        ], PermissionEnum::cases());

        foreach (array_chunk($permRecords, 50) as $chunk) {
            DB::table('permissions')->upsert($chunk, ['name', 'guard_name'], ['updated_at']);
        }

        $legacyPermissionMap = [
            'transaction.issue_invoice' => 'sales_invoice.issue',
            'transaction.record_payment' => 'sales_invoice.record_payment',
            'transaction.edit_due_date' => 'sales_invoice.edit_due_date',
        ];

        $newPermIds = DB::table('permissions')
            ->where('guard_name', 'business')
            ->whereIn('name', array_values($legacyPermissionMap))
            ->pluck('id', 'name');

        foreach ($legacyPermissionMap as $oldName => $newName) {
            $oldPermId = DB::table('permissions')->where('name', $oldName)->where('guard_name', 'business')->value('id');
            $newPermId = $newPermIds[$newName] ?? null;
            if ($oldPermId && $newPermId) {
                $roleIds = DB::table('role_has_permissions')->where('permission_id', $oldPermId)->pluck('role_id');
                foreach ($roleIds as $roleId) {
                    $exists = DB::table('role_has_permissions')
                        ->where('role_id', $roleId)
                        ->where('permission_id', $newPermId)
                        ->exists();
                    if (! $exists) {
                        DB::table('role_has_permissions')->insert([
                            'role_id' => $roleId,
                            'permission_id' => $newPermId,
                        ]);
                    }
                }
                DB::table('role_has_permissions')->where('permission_id', $oldPermId)->delete();
                DB::table('model_has_permissions')->where('permission_id', $oldPermId)->delete();
                DB::table('permissions')->where('id', $oldPermId)->delete();
            }
        }

        Feature::clearCache();
        SubscriptionPlan::clearCache();
        BusinessType::clearCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $now = now();

        // Restore legacy features
        foreach (['transaction_invoice' => 'Invoice, Piutang, Void & Refund', 'invoice_debt' => 'Faktur & Piutang Wholesale'] as $code => $name) {
            if (! DB::table('features')->where('code', $code)->exists()) {
                DB::table('features')->insert([
                    'id' => (string) Str::uuid(),
                    'code' => $code,
                    'name' => $name,
                    'description' => $name,
                    'module' => 'sales',
                    'group' => 'pos_and_transactions',
                    'group_label' => 'Penjualan & Kasir',
                    'sort_order' => 40,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $newFeatureIds = DB::table('features')->whereIn('code', ['sales_invoice', 'cash_flow'])->pluck('id');
        if ($newFeatureIds->isNotEmpty()) {
            DB::table('plan_features')->whereIn('feature_id', $newFeatureIds)->delete();
            DB::table('features')->whereIn('id', $newFeatureIds)->delete();
        }

        $businessTypes = DB::table('business_types')->whereNotNull('features')->get();
        foreach ($businessTypes as $bt) {
            $features = json_decode((string) $bt->features, true);
            if (! is_array($features)) {
                continue;
            }

            $hadSalesInvoice = in_array('sales_invoice', $features, true);
            $features = array_values(array_diff($features, ['sales_invoice', 'cash_flow']));
            if ($hadSalesInvoice) {
                $features[] = 'transaction_invoice';
                $features[] = 'invoice_debt';
            }

            DB::table('business_types')->where('id', $bt->id)->update([
                'features' => json_encode(array_values(array_unique($features))),
            ]);
        }

        Feature::clearCache();
        SubscriptionPlan::clearCache();
        BusinessType::clearCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
