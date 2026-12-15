<?php

namespace Database\Seeders\Production;

use App\Models\Feature;
use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $featuresByCode = Feature::all()->keyBy('code');

        $plans = [
            'micro' => [
                'name' => 'Paket Mikro',
                'price_per_outlet' => 59000,
                'yearly_discount_percent' => 20,
                'max_outlets' => 1,
                'has_trial' => true,
                'is_active' => true,
                'is_public' => true,
                'ui_features' => [
                    ['title' => 'Aplikasi Kasir (POS) Dasar', 'detail' => 'Penjualan cepat, shift, dan laci kas'],
                    ['title' => 'Katalog Produk', 'detail' => 'Kategori dan data produk standar'],
                    ['title' => 'Single Outlet & Single User', 'detail' => '1 cabang dan 1 pengguna kasir'],
                    ['title' => 'Promosi Dasar & Laporan', 'detail' => 'Diskon standar dan ringkasan omzet harian'],
                ],
                'system_features' => [
                    'pos',
                    'shift_cashier',
                    'cash_drawer',
                    'product_catalog',
                    'service_catalog',
                    'promo_management',
                ],
            ],
            'basic' => [
                'name' => 'Paket Basic',
                'price_per_outlet' => 129000,
                'yearly_discount_percent' => 20,
                'max_outlets' => 5,
                'has_trial' => true,
                'is_active' => true,
                'is_public' => true,
                'ui_features' => [
                    ['title' => 'Semua Fitur Mikro', 'detail' => 'Termasuk POS dasar dan laporan'],
                    ['title' => 'Varian Produk', 'detail' => 'Ukuran, warna, rasa, dan multi SKU'],
                    ['title' => 'Multi Outlet & Multi User', 'detail' => 'Maksimal 5 cabang dan banyak staf per outlet'],
                    ['title' => 'Integrasi Inventori Dasar', 'detail' => 'Stok real-time, opname, mutasi, supplier & PO'],
                    ['title' => 'Advance Promo & CRM Basic', 'detail' => 'Voucher diskon dan database pelanggan'],
                    ['title' => 'Laporan Penjualan & Produk Lanjutan', 'detail' => 'Analisis tren omzet dan produk terlaris'],
                ],
                'system_features' => [
                    // Micro features
                    'pos',
                    'shift_cashier',
                    'cash_drawer',
                    'cash_flow',
                    'product_catalog',
                    'service_catalog',
                    'promo_management',
                    // Basic features
                    'product_variant',
                    'multi_outlet',
                    'employee_management',
                    'custom_role',
                    'inventory_management',
                    'stock_movements',
                    'stock_adjustments',
                    'stock_opname',
                    'stock_conversions',
                    'purchase_supplier',
                    'purchase_order',
                    'crm',
                    'advanced_reports',
                    'report_sales',
                    'report_product',
                    'feature_personalization',
                ],
            ],
            'pro' => [
                'name' => 'Paket Pro',
                'price_per_outlet' => 299000,
                'yearly_discount_percent' => 20,
                'max_outlets' => null,
                'has_trial' => false,
                'is_active' => true,
                'is_public' => true,
                'ui_features' => [
                    ['title' => 'Semua Fitur Basic', 'detail' => 'Termasuk varian, inventori, dan unlimited outlet'],
                    ['title' => 'Multi Perangkat POS (Paralel)', 'detail' => 'Hubungkan banyak tablet waiter dan kasir'],
                    ['title' => 'Resep & HPP Otomatis', 'detail' => 'Bahan baku dapur dan kalkulasi HPP otomatis'],
                    ['title' => 'Transfer & Pembekuan Stok', 'detail' => 'Distribusi stok antar cabang dan freeze audit'],
                    ['title' => 'Program Loyalitas & Poin', 'detail' => 'Membership tier dan reward pelanggan'],
                    ['title' => 'Kasir Lanjutan (Split Bill, Void, Piutang)', 'detail' => 'Fleksibilitas transaksi komprehensif'],
                    ['title' => 'Laporan Keuangan, Valuasi & Kasir Lengkap', 'detail' => 'Audit shift, margin, dan FIFO asset'],
                ],
                'system_features' => [
                    // Micro features
                    'pos',
                    'shift_cashier',
                    'cash_drawer',
                    'cash_flow',
                    'product_catalog',
                    'service_catalog',
                    'promo_management',
                    // Basic features
                    'product_variant',
                    'multi_outlet',
                    'employee_management',
                    'custom_role',
                    'inventory_management',
                    'stock_movements',
                    'stock_adjustments',
                    'stock_opname',
                    'stock_conversions',
                    'purchase_supplier',
                    'purchase_order',
                    'crm',
                    'advanced_reports',
                    'report_sales',
                    'report_product',
                    'feature_personalization',
                    // Pro features
                    'multi_device',
                    'split_payment',
                    'sales_invoice',
                    'sales_return',
                    'product_price_matrix',
                    'product_modifier',
                    'product_bom',
                    'raw_materials',
                    'internal_consumption',
                    'stock_transfers',
                    'landed_cost',
                    'crm_loyalty',
                    'report_inventory',
                    'report_shift',
                    'promo_reports',
                    'audit_log',
                    'double_authorization',
                ],
            ],
        ];

        foreach ($plans as $code => $data) {
            $plan = SubscriptionPlan::updateOrCreate(
                ['code' => $code],
                [
                    'name' => $data['name'],
                    'price_per_outlet' => $data['price_per_outlet'],
                    'yearly_discount_percent' => $data['yearly_discount_percent'],
                    'max_outlets' => $data['max_outlets'],
                    'has_trial' => $data['has_trial'],
                    'features' => $data['ui_features'],
                    'is_active' => $data['is_active'],
                    'is_public' => $data['is_public'],
                ]
            );

            // Sync features to plan_features
            $featureIds = [];
            foreach ($data['system_features'] as $featureCode) {
                if (isset($featuresByCode[$featureCode])) {
                    $featureIds[] = $featuresByCode[$featureCode]->id;
                }
            }

            $plan->systemFeatures()->sync($featureIds);
            $plan->clearFeatureCache();
        }

        // Deactivate ultimate plan if it exists
        $ultimatePlan = SubscriptionPlan::where('code', 'ultimate')->first();
        if ($ultimatePlan) {
            $ultimatePlan->update([
                'is_active' => false,
                'is_public' => false,
            ]);
            // Give it pro features for legacy compatibility
            if (isset($plans['pro'])) {
                $proFeatureIds = [];
                foreach ($plans['pro']['system_features'] as $fCode) {
                    if (isset($featuresByCode[$fCode])) {
                        $proFeatureIds[] = $featuresByCode[$fCode]->id;
                    }
                }
                $ultimatePlan->systemFeatures()->sync($proFeatureIds);
                $ultimatePlan->clearFeatureCache();
            }
        }
    }
}
