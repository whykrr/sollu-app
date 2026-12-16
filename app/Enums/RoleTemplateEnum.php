<?php

namespace App\Enums;

enum RoleTemplateEnum: string
{
    // F&B Templates
    case CASHIER_FNB = 'cashier_fnb';
    case WAITER = 'waiter';
    case KITCHEN_BARISTA = 'kitchen_barista';
    case MANAGER_FNB = 'manager_fnb';
    case SUPERVISOR_FNB = 'supervisor_fnb';

    // Retail Templates
    case CASHIER_RETAIL = 'cashier_retail';
    case INVENTORY_STAFF = 'inventory_staff';
    case SHOP_ASSISTANT = 'shop_assistant';
    case STORE_MANAGER_RETAIL = 'store_manager_retail';

    // Service / Jasa Templates
    case FRONT_DESK_SERVICE = 'front_desk_service';
    case SERVICE_STAFF = 'service_staff';
    case SERVICE_MANAGER = 'service_manager';

    // General / Lintas Industri
    case OWNER = 'owner';
    case FINANCE_ACCOUNTING = 'finance_accounting';

    public function label(): string
    {
        return match ($this) {
            self::CASHIER_FNB => 'Kasir Resto & Kafe',
            self::WAITER => 'Pelayan / Waiter',
            self::KITCHEN_BARISTA => 'Dapur & Barista',
            self::MANAGER_FNB => 'Manajer Outlet F&B',
            self::SUPERVISOR_FNB => 'Supervisor Shift F&B',

            self::CASHIER_RETAIL => 'Kasir Toko & Retail',
            self::INVENTORY_STAFF => 'Admin Gudang & Stok',
            self::SHOP_ASSISTANT => 'Pramuniaga / Sales',
            self::STORE_MANAGER_RETAIL => 'Manajer Toko Retail',

            self::FRONT_DESK_SERVICE => 'Resepsionis & Kasir Jasa',
            self::SERVICE_STAFF => 'Terapis / Stylist / Teknisi',
            self::SERVICE_MANAGER => 'Manajer Operasional Jasa',

            self::OWNER => 'Pemilik Usaha',
            self::FINANCE_ACCOUNTING => 'Staf Keuangan & Akunting',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::CASHIER_FNB => 'Transaksi kasir, pembayaran pesanan meja, cetak struk, dan buka/tutup shift kasir.',
            self::WAITER => 'Mencatat pesanan meja pelanggan (dine-in/takeaway), tambah pesanan, dan hold pesanan ke dapur.',
            self::KITCHEN_BARISTA => 'Memantau antrean pesanan masuk (KDS), melihat resep menu, dan cek ketersediaan bahan baku.',
            self::MANAGER_FNB => 'Pengawasan penuh operasional outlet, otorisasi void & diskon, stock opname, dan laporan penjualan.',
            self::SUPERVISOR_FNB => 'Pengawas shift operasional, wewenang void transaksi meja dan diskon khusus saat shift berjalan.',

            self::CASHIER_RETAIL => 'Scan barcode produk, pencatatan transaksi cepat, penerbitan nota, dan buka/tutup shift.',
            self::INVENTORY_STAFF => 'Kelola stok masuk/keluar, stock opname, purchase order ke supplier, dan terima barang vendor.',
            self::SHOP_ASSISTANT => 'Pengecekan ketersediaan stok produk & varian serta pendaftaran pelanggan baru tanpa akses kasir.',
            self::STORE_MANAGER_RETAIL => 'Kelola produk/promo, otorisasi transfer stok cabang, dan laporan audit penjualan.',

            self::FRONT_DESK_SERVICE => 'Reservasi & pembayaran layanan jasa, pencatatan member pelanggan, dan cetak nota transaksi.',
            self::SERVICE_STAFF => 'Melihat daftar antrean pelanggan, input status pengerjaan servis selesai, dan cek bahan layanan.',
            self::SERVICE_MANAGER => 'Kelola paket layanan, komisi staf, serta laporan performa shift dan kepuasan pelanggan.',

            self::OWNER => 'Hak akses manajerial penuh seluruh modul dan pengaturan bisnis untuk pemilik atau perwakilan usaha.',
            self::FINANCE_ACCOUNTING => 'Audit seluruh laporan penjualan, arus kas kasir, laba kotor, dan ekspor berkas keuangan.',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::CASHIER_FNB,
            self::WAITER,
            self::KITCHEN_BARISTA,
            self::MANAGER_FNB,
            self::SUPERVISOR_FNB => 'fnb',

            self::CASHIER_RETAIL,
            self::INVENTORY_STAFF,
            self::SHOP_ASSISTANT,
            self::STORE_MANAGER_RETAIL => 'retail',

            self::FRONT_DESK_SERVICE,
            self::SERVICE_STAFF,
            self::SERVICE_MANAGER => 'service',

            self::OWNER,
            self::FINANCE_ACCOUNTING => 'general',
        };
    }

    public function categoryLabel(): string
    {
        return match ($this->category()) {
            'fnb' => 'F&B / Kuliner',
            'retail' => 'Retail & Toko',
            'service' => 'Jasa & Layanan',
            'general' => 'Umum / Keuangan',
            default => 'Lainnya',
        };
    }

    /**
     * @return array<string>
     */
    public function businessTypes(): array
    {
        return match ($this) {
            self::CASHIER_FNB,
            self::WAITER,
            self::KITCHEN_BARISTA,
            self::MANAGER_FNB,
            self::SUPERVISOR_FNB => ['fnb', 'restaurant', 'cafe', 'bakery', 'coffee_shop'],

            self::CASHIER_RETAIL,
            self::INVENTORY_STAFF,
            self::SHOP_ASSISTANT,
            self::STORE_MANAGER_RETAIL => ['retail', 'minimarket', 'grocery', 'boutique', 'pharmacy', 'electronic'],

            self::FRONT_DESK_SERVICE,
            self::SERVICE_STAFF,
            self::SERVICE_MANAGER => ['service', 'barbershop', 'salon', 'spa', 'laundry', 'workshop'],

            self::OWNER,
            self::FINANCE_ACCOUNTING => ['fnb', 'retail', 'service', 'general'],
        };
    }

    /**
     * @return array<string>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::CASHIER_FNB => [
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::TRANSACTION_REPRINT->value,
                PermissionEnum::TRANSACTION_OPEN_SHIFT->value,
                PermissionEnum::TRANSACTION_CLOSE_SHIFT->value,
                PermissionEnum::TRANSACTION_OPEN_DRAWER->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::CUSTOMER_CREATE->value,
            ],

            self::WAITER => [
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::CUSTOMER_VIEW->value,
            ],

            self::KITCHEN_BARISTA => [
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::PRODUCT_BOM_VIEW->value,
                PermissionEnum::INVENTORY_VIEW->value,
                PermissionEnum::INVENTORY_OPNAME_VIEW->value,
                PermissionEnum::INVENTORY_OPNAME_CREATE->value,
                PermissionEnum::INVENTORY_OPNAME_UPDATE->value,
            ],

            self::MANAGER_FNB => [
                PermissionEnum::OUTLET_VIEW->value,
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::TRANSACTION_VOID->value,
                PermissionEnum::TRANSACTION_REFUND->value,
                PermissionEnum::TRANSACTION_REPRINT->value,
                PermissionEnum::TRANSACTION_OPEN_SHIFT->value,
                PermissionEnum::TRANSACTION_CLOSE_SHIFT->value,
                PermissionEnum::TRANSACTION_OVERRIDE_PRICE->value,
                PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
                PermissionEnum::TRANSACTION_OPEN_DRAWER->value,
                PermissionEnum::SALES_INVOICE_VIEW->value,
                PermissionEnum::SALES_INVOICE_CREATE->value,
                PermissionEnum::SALES_INVOICE_UPDATE->value,
                PermissionEnum::SALES_INVOICE_DELETE->value,
                PermissionEnum::SALES_INVOICE_ISSUE->value,
                PermissionEnum::SALES_INVOICE_RECORD_PAYMENT->value,
                PermissionEnum::SALES_INVOICE_EDIT_DUE_DATE->value,
                PermissionEnum::SALES_INVOICE_OVERRIDE_PRICE->value,
                PermissionEnum::SALES_INVOICE_APPROVE->value,
                PermissionEnum::SALES_INVOICE_VOID->value,
                PermissionEnum::SALES_RETURN_VIEW->value,
                PermissionEnum::SALES_RETURN_CREATE->value,
                PermissionEnum::SALES_RETURN_UPDATE->value,
                PermissionEnum::SALES_RETURN_VALIDATE->value,
                PermissionEnum::SALES_RETURN_DELETE->value,
                PermissionEnum::SALES_RETURN_VOID->value,
                PermissionEnum::CASH_FLOW_VIEW->value,
                PermissionEnum::CASH_FLOW_CREATE->value,
                PermissionEnum::CASH_FLOW_UPDATE->value,
                PermissionEnum::CASH_FLOW_DELETE->value,
                PermissionEnum::CASH_FLOW_APPROVE->value,
                PermissionEnum::CASH_FLOW_VOID->value,
                PermissionEnum::CASH_FLOW_CATEGORY_MANAGE->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::PRODUCT_UPDATE->value,
                PermissionEnum::PRODUCT_CATEGORY_VIEW->value,
                PermissionEnum::PRODUCT_MODIFIER_VIEW->value,
                PermissionEnum::PRODUCT_BOM_VIEW->value,
                PermissionEnum::INVENTORY_VIEW->value,
                PermissionEnum::INVENTORY_VIEW_COST->value,
                PermissionEnum::INVENTORY_UPDATE->value,
                PermissionEnum::MATERIAL_VIEW->value,
                PermissionEnum::INVENTORY_ADJUST_VIEW->value,
                PermissionEnum::INVENTORY_ADJUST_CREATE->value,
                PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_UPDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_VALIDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_DELETE->value,
                PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
                PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
                PermissionEnum::INVENTORY_TRANSFER_UPDATE->value,
                PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value,
                PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value,
                PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
                PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
                PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
                PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
                PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value,
                PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
                PermissionEnum::INVENTORY_OPNAME_VIEW->value,
                PermissionEnum::INVENTORY_OPNAME_CREATE->value,
                PermissionEnum::INVENTORY_OPNAME_UPDATE->value,
                PermissionEnum::INVENTORY_OPNAME_VALIDATE->value,
                PermissionEnum::INVENTORY_OPNAME_DELETE->value,
                PermissionEnum::PURCHASE_SUPPLIER_VIEW->value,
                PermissionEnum::PURCHASE_VIEW->value,
                PermissionEnum::PURCHASE_CREATE->value,
                PermissionEnum::PURCHASE_CREATE_DIRECT->value,
                PermissionEnum::PURCHASE_UPDATE->value,
                PermissionEnum::PURCHASE_VALIDATE->value,
                PermissionEnum::PURCHASE_DELETE->value,
                PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_VALIDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_DELETE->value,
                PermissionEnum::PROMO_VIEW->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::CUSTOMER_CREATE->value,
                PermissionEnum::CUSTOMER_UPDATE->value,
                PermissionEnum::REPORT_SALES->value,
                PermissionEnum::REPORT_INVENTORY->value,
                PermissionEnum::REPORT_SHIFT->value,
                PermissionEnum::REPORT_PRODUCT->value,
                PermissionEnum::REPORT_EXPORT->value,
                PermissionEnum::SETTING_SALES->value,
                PermissionEnum::SETTING_AUDIT->value,
                PermissionEnum::DRAFTS_MANAGE_ALL->value,
            ],

            self::SUPERVISOR_FNB => [
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::TRANSACTION_VOID->value,
                PermissionEnum::TRANSACTION_REFUND->value,
                PermissionEnum::TRANSACTION_REPRINT->value,
                PermissionEnum::TRANSACTION_OPEN_SHIFT->value,
                PermissionEnum::TRANSACTION_CLOSE_SHIFT->value,
                PermissionEnum::TRANSACTION_OVERRIDE_PRICE->value,
                PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
                PermissionEnum::TRANSACTION_OPEN_DRAWER->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::INVENTORY_VIEW->value,
                PermissionEnum::INVENTORY_OPNAME_VIEW->value,
                PermissionEnum::INVENTORY_OPNAME_CREATE->value,
                PermissionEnum::INVENTORY_OPNAME_UPDATE->value,
                PermissionEnum::INVENTORY_OPNAME_VALIDATE->value,
                PermissionEnum::REPORT_SHIFT->value,
            ],

            self::CASHIER_RETAIL => [
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::TRANSACTION_REPRINT->value,
                PermissionEnum::TRANSACTION_OPEN_SHIFT->value,
                PermissionEnum::TRANSACTION_CLOSE_SHIFT->value,
                PermissionEnum::TRANSACTION_OPEN_DRAWER->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::CUSTOMER_CREATE->value,
            ],

            self::INVENTORY_STAFF => [
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::PRODUCT_CATEGORY_VIEW->value,
                PermissionEnum::INVENTORY_VIEW->value,
                PermissionEnum::MATERIAL_VIEW->value,
                PermissionEnum::MATERIAL_CREATE->value,
                PermissionEnum::MATERIAL_UPDATE->value,
                PermissionEnum::INVENTORY_UPDATE->value,
                PermissionEnum::INVENTORY_ADJUST_VIEW->value,
                PermissionEnum::INVENTORY_ADJUST_CREATE->value,
                PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_UPDATE->value,
                PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
                PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
                PermissionEnum::INVENTORY_TRANSFER_UPDATE->value,
                PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value,
                PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value,
                PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
                PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
                PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
                PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
                PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value,
                PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
                PermissionEnum::INVENTORY_OPNAME_VIEW->value,
                PermissionEnum::INVENTORY_OPNAME_CREATE->value,
                PermissionEnum::INVENTORY_OPNAME_UPDATE->value,
                PermissionEnum::INVENTORY_OPNAME_VALIDATE->value,
                PermissionEnum::INVENTORY_OPNAME_DELETE->value,
                PermissionEnum::PURCHASE_SUPPLIER_VIEW->value,
                PermissionEnum::PURCHASE_SUPPLIER_CREATE->value,
                PermissionEnum::PURCHASE_SUPPLIER_UPDATE->value,
                PermissionEnum::PURCHASE_VIEW->value,
                PermissionEnum::PURCHASE_CREATE->value,
                PermissionEnum::PURCHASE_UPDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value,
                PermissionEnum::REPORT_INVENTORY->value,
            ],

            self::SHOP_ASSISTANT => [
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::PRODUCT_CATEGORY_VIEW->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::CUSTOMER_CREATE->value,
            ],

            self::STORE_MANAGER_RETAIL => [
                PermissionEnum::OUTLET_VIEW->value,
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::TRANSACTION_VOID->value,
                PermissionEnum::TRANSACTION_REFUND->value,
                PermissionEnum::TRANSACTION_REPRINT->value,
                PermissionEnum::TRANSACTION_OPEN_SHIFT->value,
                PermissionEnum::TRANSACTION_CLOSE_SHIFT->value,
                PermissionEnum::TRANSACTION_OVERRIDE_PRICE->value,
                PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
                PermissionEnum::TRANSACTION_OPEN_DRAWER->value,
                PermissionEnum::SALES_INVOICE_VIEW->value,
                PermissionEnum::SALES_INVOICE_CREATE->value,
                PermissionEnum::SALES_INVOICE_UPDATE->value,
                PermissionEnum::SALES_INVOICE_DELETE->value,
                PermissionEnum::SALES_INVOICE_ISSUE->value,
                PermissionEnum::SALES_INVOICE_RECORD_PAYMENT->value,
                PermissionEnum::SALES_INVOICE_EDIT_DUE_DATE->value,
                PermissionEnum::SALES_INVOICE_OVERRIDE_PRICE->value,
                PermissionEnum::SALES_INVOICE_APPROVE->value,
                PermissionEnum::SALES_INVOICE_VOID->value,
                PermissionEnum::SALES_RETURN_VIEW->value,
                PermissionEnum::SALES_RETURN_CREATE->value,
                PermissionEnum::SALES_RETURN_UPDATE->value,
                PermissionEnum::SALES_RETURN_VALIDATE->value,
                PermissionEnum::SALES_RETURN_DELETE->value,
                PermissionEnum::SALES_RETURN_VOID->value,
                PermissionEnum::CASH_FLOW_VIEW->value,
                PermissionEnum::CASH_FLOW_CREATE->value,
                PermissionEnum::CASH_FLOW_UPDATE->value,
                PermissionEnum::CASH_FLOW_DELETE->value,
                PermissionEnum::CASH_FLOW_APPROVE->value,
                PermissionEnum::CASH_FLOW_VOID->value,
                PermissionEnum::CASH_FLOW_CATEGORY_MANAGE->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::PRODUCT_CREATE->value,
                PermissionEnum::PRODUCT_UPDATE->value,
                PermissionEnum::PRODUCT_CATEGORY_VIEW->value,
                PermissionEnum::INVENTORY_VIEW->value,
                PermissionEnum::INVENTORY_VIEW_COST->value,
                PermissionEnum::INVENTORY_UPDATE->value,
                PermissionEnum::INVENTORY_ADJUST_VIEW->value,
                PermissionEnum::INVENTORY_ADJUST_CREATE->value,
                PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_UPDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_VALIDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_DELETE->value,
                PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
                PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
                PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value,
                PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value,
                PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
                PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
                PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
                PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
                PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value,
                PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
                PermissionEnum::INVENTORY_OPNAME_VIEW->value,
                PermissionEnum::INVENTORY_OPNAME_CREATE->value,
                PermissionEnum::INVENTORY_OPNAME_UPDATE->value,
                PermissionEnum::INVENTORY_OPNAME_VALIDATE->value,
                PermissionEnum::INVENTORY_OPNAME_DELETE->value,
                PermissionEnum::PURCHASE_SUPPLIER_VIEW->value,
                PermissionEnum::PURCHASE_SUPPLIER_CREATE->value,
                PermissionEnum::PURCHASE_SUPPLIER_UPDATE->value,
                PermissionEnum::PURCHASE_VIEW->value,
                PermissionEnum::PURCHASE_CREATE->value,
                PermissionEnum::PURCHASE_CREATE_DIRECT->value,
                PermissionEnum::PURCHASE_UPDATE->value,
                PermissionEnum::PURCHASE_VALIDATE->value,
                PermissionEnum::PURCHASE_DELETE->value,
                PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_VALIDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_DELETE->value,
                PermissionEnum::PROMO_VIEW->value,
                PermissionEnum::PROMO_CREATE->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::CUSTOMER_CREATE->value,
                PermissionEnum::CUSTOMER_UPDATE->value,
                PermissionEnum::REPORT_SALES->value,
                PermissionEnum::REPORT_INVENTORY->value,
                PermissionEnum::REPORT_SHIFT->value,
                PermissionEnum::REPORT_PRODUCT->value,
                PermissionEnum::REPORT_EXPORT->value,
                PermissionEnum::SETTING_SALES->value,
                PermissionEnum::SETTING_AUDIT->value,
                PermissionEnum::DRAFTS_MANAGE_ALL->value,
            ],

            self::FRONT_DESK_SERVICE => [
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::TRANSACTION_REPRINT->value,
                PermissionEnum::TRANSACTION_OPEN_SHIFT->value,
                PermissionEnum::TRANSACTION_CLOSE_SHIFT->value,
                PermissionEnum::TRANSACTION_OPEN_DRAWER->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::CUSTOMER_CREATE->value,
                PermissionEnum::CUSTOMER_UPDATE->value,
            ],

            self::SERVICE_STAFF => [
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::INVENTORY_VIEW->value,
            ],

            self::SERVICE_MANAGER => [
                PermissionEnum::OUTLET_VIEW->value,
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::TRANSACTION_CREATE->value,
                PermissionEnum::TRANSACTION_HOLD->value,
                PermissionEnum::TRANSACTION_VOID->value,
                PermissionEnum::TRANSACTION_REFUND->value,
                PermissionEnum::TRANSACTION_REPRINT->value,
                PermissionEnum::TRANSACTION_OPEN_SHIFT->value,
                PermissionEnum::TRANSACTION_CLOSE_SHIFT->value,
                PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
                PermissionEnum::TRANSACTION_OPEN_DRAWER->value,
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::PRODUCT_CREATE->value,
                PermissionEnum::PRODUCT_UPDATE->value,
                PermissionEnum::PRODUCT_DELETE->value,
                PermissionEnum::PROMO_VIEW->value,
                PermissionEnum::PROMO_CREATE->value,
                PermissionEnum::CUSTOMER_VIEW->value,
                PermissionEnum::CUSTOMER_CREATE->value,
                PermissionEnum::CUSTOMER_UPDATE->value,
                PermissionEnum::REPORT_SALES->value,
                PermissionEnum::REPORT_SHIFT->value,
                PermissionEnum::REPORT_PRODUCT->value,
                PermissionEnum::REPORT_EXPORT->value,
                PermissionEnum::SETTING_SALES->value,
                PermissionEnum::SETTING_AUDIT->value,
                PermissionEnum::DRAFTS_MANAGE_ALL->value,
            ],

            self::FINANCE_ACCOUNTING => [
                PermissionEnum::REPORT_SALES->value,
                PermissionEnum::REPORT_INVENTORY->value,
                PermissionEnum::REPORT_SHIFT->value,
                PermissionEnum::REPORT_PRODUCT->value,
                PermissionEnum::REPORT_PROFIT_LOSS->value,
                PermissionEnum::REPORT_EXPORT->value,
                PermissionEnum::TRANSACTION_VIEW->value,
                PermissionEnum::SALES_INVOICE_VIEW->value,
                PermissionEnum::SALES_INVOICE_CREATE->value,
                PermissionEnum::SALES_INVOICE_UPDATE->value,
                PermissionEnum::SALES_INVOICE_DELETE->value,
                PermissionEnum::SALES_INVOICE_ISSUE->value,
                PermissionEnum::SALES_INVOICE_RECORD_PAYMENT->value,
                PermissionEnum::SALES_INVOICE_EDIT_DUE_DATE->value,
                PermissionEnum::SALES_INVOICE_APPROVE->value,
                PermissionEnum::SALES_INVOICE_VOID->value,
                PermissionEnum::SALES_RETURN_VIEW->value,
                PermissionEnum::SALES_RETURN_CREATE->value,
                PermissionEnum::SALES_RETURN_UPDATE->value,
                PermissionEnum::SALES_RETURN_VALIDATE->value,
                PermissionEnum::SALES_RETURN_DELETE->value,
                PermissionEnum::SALES_RETURN_VOID->value,
                PermissionEnum::CASH_FLOW_VIEW->value,
                PermissionEnum::CASH_FLOW_CREATE->value,
                PermissionEnum::CASH_FLOW_UPDATE->value,
                PermissionEnum::CASH_FLOW_DELETE->value,
                PermissionEnum::CASH_FLOW_APPROVE->value,
                PermissionEnum::CASH_FLOW_VOID->value,
                PermissionEnum::CASH_FLOW_CATEGORY_MANAGE->value,
                PermissionEnum::PURCHASE_VIEW->value,
                PermissionEnum::INVENTORY_VIEW->value,
                PermissionEnum::INVENTORY_VIEW_COST->value,
                PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value,
                PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value,
                PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE->value,
                PermissionEnum::INVENTORY_OPENING_BALANCE_VALIDATE->value,
                PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
                PermissionEnum::INVENTORY_CONSUMPTION_VALIDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_VALIDATE->value,
                PermissionEnum::PURCHASE_LANDED_COST_DELETE->value,
                PermissionEnum::SETTING_SALES->value,
                PermissionEnum::SETTING_AUDIT->value,
            ],

            self::OWNER => PermissionEnum::values(),
        };
    }

    /**
     * Hitung ringkasan kelompok hak akses aktif untuk template ini.
     *
     * @return array<int, array{key: string, label: string, count: int}>
     */
    public function summaryGroups(): array
    {
        $permissions = $this->permissions();
        $groupCounts = [];

        foreach ($permissions as $permValue) {
            $permEnum = PermissionEnum::tryFrom($permValue);
            if (! $permEnum) {
                continue;
            }

            $grpKey = $permEnum->group();
            $grpLabel = $permEnum->groupLabel();

            if (! isset($groupCounts[$grpKey])) {
                $groupCounts[$grpKey] = [
                    'key' => $grpKey,
                    'label' => $grpLabel,
                    'count' => 0,
                ];
            }

            $groupCounts[$grpKey]['count']++;
        }

        return array_values($groupCounts);
    }

    /**
     * Format array metadata template peran untuk antarmuka pengguna (Frontend).
     *
     * @return array<int, array{key: string, label: string, description: string, category: string, category_label: string, business_types: array<string>, permissions: array<string>, permissions_count: int, summary_groups: array<int, array{key: string, label: string, count: int}>}>
     */
    public static function formattedList(): array
    {
        return collect(self::cases())->map(function (self $case) {
            return [
                'key' => $case->value,
                'label' => $case->label(),
                'description' => $case->description(),
                'category' => $case->category(),
                'category_label' => $case->categoryLabel(),
                'business_types' => $case->businessTypes(),
                'permissions' => $case->permissions(),
                'permissions_count' => count($case->permissions()),
                'summary_groups' => $case->summaryGroups(),
            ];
        })->values()->toArray();
    }
}
