<?php

namespace App\Enums;

enum PermissionEnum: string
{
    /*
    |--------------------------------------------------------------------------
    | Business
    |--------------------------------------------------------------------------
    */

    case BUSINESS_VIEW = 'business.view';
    case BUSINESS_BILLING = 'business.billing';
    case BUSINESS_SUBSCRIPTION = 'business.subscription';

    /*
    |--------------------------------------------------------------------------
    | Outlet
    |--------------------------------------------------------------------------
    */

    case OUTLET_VIEW = 'outlet.view';
    case OUTLET_CREATE = 'outlet.create';
    case OUTLET_UPDATE = 'outlet.update';
    case OUTLET_DELETE = 'outlet.delete';

    /*
    |--------------------------------------------------------------------------
    | User & Role
    |--------------------------------------------------------------------------
    */

    case USER_VIEW = 'user.view';
    case USER_CREATE = 'user.create';
    case USER_UPDATE = 'user.update';
    case USER_DELETE = 'user.delete';

    case ROLE_VIEW = 'role.view';
    case ROLE_CREATE = 'role.create';
    case ROLE_UPDATE = 'role.update';
    case ROLE_DELETE = 'role.delete';

    /*
    |--------------------------------------------------------------------------
    | Transaction / POS
    |--------------------------------------------------------------------------
    */

    case TRANSACTION_VIEW = 'transaction.view';
    case TRANSACTION_CREATE = 'transaction.create';
    case TRANSACTION_HOLD = 'transaction.hold';
    case TRANSACTION_REPRINT = 'transaction.reprint';
    case TRANSACTION_OPEN_SHIFT = 'transaction.open_shift';
    case TRANSACTION_CLOSE_SHIFT = 'transaction.close_shift';
    case TRANSACTION_OVERRIDE_PRICE = 'transaction.override_price';
    case TRANSACTION_VALIDATION_SUPERVISION = 'transaction.validation_supervision';
    case TRANSACTION_OPEN_DRAWER = 'transaction.open_drawer';
    case TRANSACTION_VOID = 'transaction.void';
    case TRANSACTION_REFUND = 'transaction.refund';

    /*
    |--------------------------------------------------------------------------
    | Sales Invoice (Faktur Penjualan)
    |--------------------------------------------------------------------------
    */

    case SALES_INVOICE_VIEW = 'sales_invoice.view';
    case SALES_INVOICE_CREATE = 'sales_invoice.create';
    case SALES_INVOICE_UPDATE = 'sales_invoice.update';
    case SALES_INVOICE_DELETE = 'sales_invoice.delete';
    case SALES_INVOICE_ISSUE = 'sales_invoice.issue';
    case SALES_INVOICE_RECORD_PAYMENT = 'sales_invoice.record_payment';
    case SALES_INVOICE_EDIT_DUE_DATE = 'sales_invoice.edit_due_date';
    case SALES_INVOICE_OVERRIDE_PRICE = 'sales_invoice.override_price';
    case SALES_INVOICE_APPROVE = 'sales_invoice.approve';
    case SALES_INVOICE_VOID = 'sales_invoice.void';

    /*
    |--------------------------------------------------------------------------
    | Sales Return / Credit Note (Retur Penjualan)
    |--------------------------------------------------------------------------
    */

    case SALES_RETURN_VIEW = 'sales_return.view';
    case SALES_RETURN_CREATE = 'sales_return.create';
    case SALES_RETURN_UPDATE = 'sales_return.update';
    case SALES_RETURN_VALIDATE = 'sales_return.validate';
    case SALES_RETURN_DELETE = 'sales_return.delete';
    case SALES_RETURN_VOID = 'sales_return.void';

    /*
    |--------------------------------------------------------------------------
    | Cash Flow (Kas & Arus Kas)
    |--------------------------------------------------------------------------
    */

    case CASH_FLOW_VIEW = 'cash_flow.view';
    case CASH_FLOW_CREATE = 'cash_flow.create';
    case CASH_FLOW_UPDATE = 'cash_flow.update';
    case CASH_FLOW_DELETE = 'cash_flow.delete';
    case CASH_FLOW_APPROVE = 'cash_flow.approve';
    case CASH_FLOW_VOID = 'cash_flow.void';
    case CASH_FLOW_CATEGORY_MANAGE = 'cash_flow.category.manage';

    /*
    |--------------------------------------------------------------------------
    | Product & Menu
    |--------------------------------------------------------------------------
    */

    case PRODUCT_VIEW = 'product.view';
    case PRODUCT_CREATE = 'product.create';
    case PRODUCT_UPDATE = 'product.update';
    case PRODUCT_DELETE = 'product.delete';

    case PRODUCT_CATEGORY_VIEW = 'product.category.view';
    case PRODUCT_CATEGORY_CREATE = 'product.category.create';
    case PRODUCT_CATEGORY_UPDATE = 'product.category.update';
    case PRODUCT_CATEGORY_DELETE = 'product.category.delete';

    case PRODUCT_MODIFIER_VIEW = 'product.modifier.view';
    case PRODUCT_MODIFIER_CREATE = 'product.modifier.create';
    case PRODUCT_MODIFIER_UPDATE = 'product.modifier.update';
    case PRODUCT_MODIFIER_DELETE = 'product.modifier.delete';

    case PRODUCT_BOM_VIEW = 'product.bom.view';
    case PRODUCT_BOM_CREATE = 'product.bom.create';
    case PRODUCT_BOM_UPDATE = 'product.bom.update';
    case PRODUCT_BOM_DELETE = 'product.bom.delete';

    /*
    |--------------------------------------------------------------------------
    | Inventory, Material & Warehouse
    |--------------------------------------------------------------------------
    */

    case INVENTORY_VIEW = 'inventory.view';
    case INVENTORY_VIEW_COST = 'inventory.view_cost';
    case INVENTORY_UPDATE = 'inventory.update';

    case MATERIAL_VIEW = 'material.view';
    case MATERIAL_CREATE = 'material.create';
    case MATERIAL_UPDATE = 'material.update';
    case MATERIAL_DELETE = 'material.delete';

    case INVENTORY_ADJUST_VIEW = 'inventory.adjust.view';
    case INVENTORY_ADJUST_CREATE = 'inventory.adjust.create';
    case INVENTORY_ADJUST_UPDATE = 'inventory.adjust.update';
    case INVENTORY_ADJUST_VALIDATE = 'inventory.adjust.validate';
    case INVENTORY_ADJUST_DELETE = 'inventory.adjust.delete';

    case INVENTORY_OPNAME_VIEW = 'inventory.opname.view';
    case INVENTORY_OPNAME_CREATE = 'inventory.opname.create';
    case INVENTORY_OPNAME_UPDATE = 'inventory.opname.update';
    case INVENTORY_OPNAME_VALIDATE = 'inventory.opname.validate';
    case INVENTORY_OPNAME_DELETE = 'inventory.opname.delete';

    case INVENTORY_TRANSFER_VIEW = 'inventory.transfer.view';
    case INVENTORY_TRANSFER_CREATE = 'inventory.transfer.create';
    case INVENTORY_TRANSFER_UPDATE = 'inventory.transfer.update';
    case INVENTORY_TRANSFER_VALIDATE = 'inventory.transfer.validate';
    case INVENTORY_TRANSFER_DELETE = 'inventory.transfer.delete';
    case INVENTORY_TRANSFER_RECEIVE = 'inventory.transfer.receive';

    case INVENTORY_CONVERSION_VIEW = 'inventory.conversion.view';
    case INVENTORY_CONVERSION_CREATE = 'inventory.conversion.create';
    case INVENTORY_CONVERSION_UPDATE = 'inventory.conversion.update';
    case INVENTORY_CONVERSION_DELETE = 'inventory.conversion.delete';
    case INVENTORY_CONVERSION_VALIDATE = 'inventory.conversion.validate';
    case INVENTORY_CONVERSION_RECEIVE = 'inventory.conversion.receive';

    case INVENTORY_OPENING_BALANCE_VIEW = 'inventory.opening_balance.view';
    case INVENTORY_OPENING_BALANCE_CREATE = 'inventory.opening_balance.create';
    case INVENTORY_OPENING_BALANCE_UPDATE = 'inventory.opening_balance.update';
    case INVENTORY_OPENING_BALANCE_VALIDATE = 'inventory.opening_balance.validate';
    case INVENTORY_OPENING_BALANCE_DELETE = 'inventory.opening_balance.delete';
    case INVENTORY_OPENING_BALANCE_LOCK = 'inventory.opening_balance.lock';

    case INVENTORY_CONSUMPTION_VIEW = 'inventory.consumption.view';
    case INVENTORY_CONSUMPTION_CREATE = 'inventory.consumption.create';
    case INVENTORY_CONSUMPTION_UPDATE = 'inventory.consumption.update';
    case INVENTORY_CONSUMPTION_VALIDATE = 'inventory.consumption.validate';
    case INVENTORY_CONSUMPTION_DELETE = 'inventory.consumption.delete';

    /*
    |--------------------------------------------------------------------------
    | Supplier & Purchase
    |--------------------------------------------------------------------------
    */

    case PURCHASE_SUPPLIER_VIEW = 'purchase.supplier.view';
    case PURCHASE_SUPPLIER_CREATE = 'purchase.supplier.create';
    case PURCHASE_SUPPLIER_UPDATE = 'purchase.supplier.update';
    case PURCHASE_SUPPLIER_DELETE = 'purchase.supplier.delete';

    case PURCHASE_VIEW = 'purchase.view';
    case PURCHASE_CREATE = 'purchase.create';
    case PURCHASE_CREATE_DIRECT = 'purchase.create.direct';
    case PURCHASE_UPDATE = 'purchase.update';
    case PURCHASE_VALIDATE = 'purchase.validate';
    case PURCHASE_DELETE = 'purchase.delete';

    case PURCHASE_LANDED_COST_VIEW = 'purchase.landed_cost.view';
    case PURCHASE_LANDED_COST_CREATE = 'purchase.landed_cost.create';
    case PURCHASE_LANDED_COST_UPDATE = 'purchase.landed_cost.update';
    case PURCHASE_LANDED_COST_VALIDATE = 'purchase.landed_cost.validate';
    case PURCHASE_LANDED_COST_DELETE = 'purchase.landed_cost.delete';

    /*
    |--------------------------------------------------------------------------
    | Promo
    |--------------------------------------------------------------------------
    */

    case PROMO_VIEW = 'promo.view';
    case PROMO_CREATE = 'promo.create';
    case PROMO_UPDATE = 'promo.update';
    case PROMO_DELETE = 'promo.delete';
    case PROMO_PUBLISH = 'promo.publish';

    /*
    |--------------------------------------------------------------------------
    | Customer
    |--------------------------------------------------------------------------
    */

    case CUSTOMER_VIEW = 'customer.view';
    case CUSTOMER_CREATE = 'customer.create';
    case CUSTOMER_UPDATE = 'customer.update';
    case CUSTOMER_DELETE = 'customer.delete';
    case CUSTOMER_LOYALTY = 'customer.loyalty';

    /*
    |--------------------------------------------------------------------------
    | Report & Analytics
    |--------------------------------------------------------------------------
    */

    case REPORT_SALES = 'report.sales';
    case REPORT_INVENTORY = 'report.inventory';
    case REPORT_SHIFT = 'report.shift';
    case REPORT_PRODUCT = 'report.product';
    case REPORT_PROFIT_LOSS = 'report.profit_loss';
    case REPORT_EXPORT = 'report.export';

    /*
    |--------------------------------------------------------------------------
    | Settings
    |--------------------------------------------------------------------------
    */

    case SETTING_SALES = 'setting.sales';
    case SETTING_TAX = 'setting.tax';
    case SETTING_RECEIPT = 'setting.receipt';
    case SETTING_PAYMENT = 'setting.payment';
    case SETTING_DEVICE = 'setting.device';
    case SETTING_PRINTER = 'setting.printer';
    case SETTING_AUDIT = 'setting.audit';

    /*
    |--------------------------------------------------------------------------
    | Document Draft Center (Pusat Draf)
    |--------------------------------------------------------------------------
    */

    case DRAFTS_MANAGE_ALL = 'drafts.manage_all';

    public function label(): string
    {
        return match ($this) {
            // Business
            self::BUSINESS_VIEW => 'Akses Melihat Bisnis',
            self::BUSINESS_BILLING => 'Akses Penagihan Bisnis',
            self::BUSINESS_SUBSCRIPTION => 'Akses Langganan Bisnis',

            // Outlet
            self::OUTLET_VIEW => 'Akses Melihat Outlet',
            self::OUTLET_CREATE => 'Akses Membuat Outlet',
            self::OUTLET_UPDATE => 'Akses Memperbarui Outlet',
            self::OUTLET_DELETE => 'Akses Menghapus Outlet',

            // User
            self::USER_VIEW => 'Akses Melihat Pegawai',
            self::USER_CREATE => 'Akses Membuat Pegawai',
            self::USER_UPDATE => 'Akses Memperbarui Pegawai',
            self::USER_DELETE => 'Akses Menghapus Pegawai',

            // Role
            self::ROLE_VIEW => 'Akses Melihat Role',
            self::ROLE_CREATE => 'Akses Membuat Role',
            self::ROLE_UPDATE => 'Akses Memperbarui Role',
            self::ROLE_DELETE => 'Akses Menghapus Role',

            // Transaction
            self::TRANSACTION_VIEW => 'Akses Melihat Transaksi',
            self::TRANSACTION_CREATE => 'Akses Membuat Transaksi',
            self::TRANSACTION_HOLD => 'Akses Hold Transaksi',
            self::TRANSACTION_REPRINT => 'Akses Cetak Ulang Transaksi',
            self::TRANSACTION_OPEN_SHIFT => 'Akses Buka Shift',
            self::TRANSACTION_CLOSE_SHIFT => 'Akses Tutup Shift',
            self::TRANSACTION_OVERRIDE_PRICE => 'Akses Override Harga/Diskon',
            self::TRANSACTION_VALIDATION_SUPERVISION => 'Akses Otorisasi Supervisor Kasir',
            self::TRANSACTION_OPEN_DRAWER => 'Akses Buka Laci Kasir Manual',
            self::TRANSACTION_VOID => 'Akses Void Transaksi',
            self::TRANSACTION_REFUND => 'Akses Refund Transaksi',

            // Sales Invoice
            self::SALES_INVOICE_VIEW => 'Akses Melihat Faktur Penjualan',
            self::SALES_INVOICE_CREATE => 'Akses Membuat Faktur Penjualan',
            self::SALES_INVOICE_UPDATE => 'Akses Mengubah Draf Faktur',
            self::SALES_INVOICE_DELETE => 'Akses Menghapus Draf Faktur',
            self::SALES_INVOICE_ISSUE => 'Akses Menerbitkan Faktur',
            self::SALES_INVOICE_RECORD_PAYMENT => 'Akses Mencatat Pembayaran Faktur',
            self::SALES_INVOICE_EDIT_DUE_DATE => 'Akses Mengubah Jatuh Tempo Faktur',
            self::SALES_INVOICE_OVERRIDE_PRICE => 'Akses Override Harga/Diskon Faktur',
            self::SALES_INVOICE_APPROVE => 'Akses Persetujuan Faktur Penjualan',
            self::SALES_INVOICE_VOID => 'Akses Membatalkan (Void) Faktur',

            // Sales Return
            self::SALES_RETURN_VIEW => 'Akses Melihat Retur Penjualan',
            self::SALES_RETURN_CREATE => 'Akses Membuat Retur Penjualan',
            self::SALES_RETURN_UPDATE => 'Akses Mengubah Draf Retur Penjualan',
            self::SALES_RETURN_VALIDATE => 'Akses Persetujuan Retur Penjualan',
            self::SALES_RETURN_DELETE => 'Akses Menghapus Draf Retur Penjualan',
            self::SALES_RETURN_VOID => 'Akses Membatalkan (Void) Retur Penjualan',

            // Cash Flow
            self::CASH_FLOW_VIEW => 'Akses Melihat Kas & Arus Kas',
            self::CASH_FLOW_CREATE => 'Akses Mencatat Kas Masuk/Keluar',
            self::CASH_FLOW_UPDATE => 'Akses Mengubah Draf/Pengajuan Kas',
            self::CASH_FLOW_DELETE => 'Akses Menghapus Draf Kas',
            self::CASH_FLOW_APPROVE => 'Akses Persetujuan Kas & Arus Kas',
            self::CASH_FLOW_VOID => 'Akses Membatalkan (Void) Transaksi Kas',
            self::CASH_FLOW_CATEGORY_MANAGE => 'Akses Mengelola Kategori Kas',

            // Product
            self::PRODUCT_VIEW => 'Akses Melihat Produk',
            self::PRODUCT_CREATE => 'Akses Membuat Produk',
            self::PRODUCT_UPDATE => 'Akses Memperbarui Produk',
            self::PRODUCT_DELETE => 'Akses Menghapus Produk',

            // Product Category
            self::PRODUCT_CATEGORY_VIEW => 'Akses Melihat Kategori',
            self::PRODUCT_CATEGORY_CREATE => 'Akses Membuat Kategori',
            self::PRODUCT_CATEGORY_UPDATE => 'Akses Memperbarui Kategori',
            self::PRODUCT_CATEGORY_DELETE => 'Akses Menghapus Kategori',

            // Product Modifier
            self::PRODUCT_MODIFIER_VIEW => 'Akses Melihat Modifier',
            self::PRODUCT_MODIFIER_CREATE => 'Akses Membuat Modifier',
            self::PRODUCT_MODIFIER_UPDATE => 'Akses Memperbarui Modifier',
            self::PRODUCT_MODIFIER_DELETE => 'Akses Menghapus Modifier',

            // Product BOM
            self::PRODUCT_BOM_VIEW => 'Akses Melihat Resep BOM',
            self::PRODUCT_BOM_CREATE => 'Akses Membuat Resep BOM',
            self::PRODUCT_BOM_UPDATE => 'Akses Memperbarui Resep BOM',
            self::PRODUCT_BOM_DELETE => 'Akses Menghapus Resep BOM',

            // Inventory
            self::INVENTORY_VIEW => 'Akses Melihat Inventori',
            self::INVENTORY_VIEW_COST => 'Akses Melihat HPP & Nilai Stok',
            self::INVENTORY_UPDATE => 'Akses Memperbarui Inventori',

            // Material
            self::MATERIAL_VIEW => 'Akses Melihat Bahan Baku',
            self::MATERIAL_CREATE => 'Akses Membuat Bahan Baku',
            self::MATERIAL_UPDATE => 'Akses Memperbarui Bahan Baku',
            self::MATERIAL_DELETE => 'Akses Menghapus Bahan Baku',

            // Inventory Adjustment
            self::INVENTORY_ADJUST_VIEW => 'Akses Melihat Penyesuaian',
            self::INVENTORY_ADJUST_CREATE => 'Akses Membuat Penyesuaian',
            self::INVENTORY_ADJUST_UPDATE => 'Akses Memperbarui Penyesuaian',
            self::INVENTORY_ADJUST_VALIDATE => 'Akses Validasi Penyesuaian',
            self::INVENTORY_ADJUST_DELETE => 'Akses Menghapus Penyesuaian',

            // Inventory Stock Opname
            self::INVENTORY_OPNAME_VIEW => 'Akses Melihat Stock Opname',
            self::INVENTORY_OPNAME_CREATE => 'Akses Membuat Stock Opname',
            self::INVENTORY_OPNAME_UPDATE => 'Akses Memperbarui Stock Opname',
            self::INVENTORY_OPNAME_VALIDATE => 'Akses Validasi Stock Opname',
            self::INVENTORY_OPNAME_DELETE => 'Akses Menghapus Stock Opname',

            // Inventory Transfer
            self::INVENTORY_TRANSFER_VIEW => 'Akses Melihat Transfer Inventori',
            self::INVENTORY_TRANSFER_CREATE => 'Akses Membuat Transfer Inventori',
            self::INVENTORY_TRANSFER_UPDATE => 'Akses Memperbarui Transfer Inventori',
            self::INVENTORY_TRANSFER_VALIDATE => 'Akses Validasi Transfer Inventori',
            self::INVENTORY_TRANSFER_DELETE => 'Akses Menghapus Transfer Inventori',
            self::INVENTORY_TRANSFER_RECEIVE => 'Akses Terima Transfer Inventori',

            // Inventory Conversion
            self::INVENTORY_CONVERSION_VIEW => 'Akses Melihat Konversi Stok',
            self::INVENTORY_CONVERSION_CREATE => 'Akses Membuat Konversi Stok',
            self::INVENTORY_CONVERSION_UPDATE => 'Akses Memperbarui Konversi Stok',
            self::INVENTORY_CONVERSION_DELETE => 'Akses Menghapus Konversi Stok',
            self::INVENTORY_CONVERSION_VALIDATE => 'Akses Validasi Konversi Stok',
            self::INVENTORY_CONVERSION_RECEIVE => 'Akses Terima Konversi Stok',

            // Inventory Opening Balance & Migration Correction
            self::INVENTORY_OPENING_BALANCE_VIEW => 'Akses Melihat Saldo Awal & Migrasi',
            self::INVENTORY_OPENING_BALANCE_CREATE => 'Akses Membuat Saldo Awal & Migrasi',
            self::INVENTORY_OPENING_BALANCE_UPDATE => 'Akses Memperbarui Saldo Awal & Migrasi',
            self::INVENTORY_OPENING_BALANCE_VALIDATE => 'Akses Validasi Saldo Awal & Migrasi',
            self::INVENTORY_OPENING_BALANCE_DELETE => 'Akses Menghapus/Void Saldo Awal & Migrasi',
            self::INVENTORY_OPENING_BALANCE_LOCK => 'Akses Kunci Saldo Awal & Reklasifikasi Migrasi',

            // Inventory Internal Consumption
            self::INVENTORY_CONSUMPTION_VIEW => 'Akses Melihat Pemakaian Internal',
            self::INVENTORY_CONSUMPTION_CREATE => 'Akses Membuat Pemakaian Internal',
            self::INVENTORY_CONSUMPTION_UPDATE => 'Akses Mengubah Draf Pemakaian Internal',
            self::INVENTORY_CONSUMPTION_VALIDATE => 'Akses Validasi Pemakaian Internal',
            self::INVENTORY_CONSUMPTION_DELETE => 'Akses Menghapus/Void Pemakaian Internal',

            // Supplier
            self::PURCHASE_SUPPLIER_VIEW => 'Akses Melihat Supplier',
            self::PURCHASE_SUPPLIER_CREATE => 'Akses Membuat Supplier',
            self::PURCHASE_SUPPLIER_UPDATE => 'Akses Memperbarui Supplier',
            self::PURCHASE_SUPPLIER_DELETE => 'Akses Menghapus Supplier',

            // Purchase Order
            self::PURCHASE_VIEW => 'Akses Melihat Pembelian',
            self::PURCHASE_CREATE => 'Akses Membuat Pembelian (PO)',
            self::PURCHASE_CREATE_DIRECT => 'Akses Membuat Pembelian Langsung',
            self::PURCHASE_UPDATE => 'Akses Memperbarui, Terima Barang & Retur Pembelian',
            self::PURCHASE_VALIDATE => 'Akses Validasi & Persetujuan Pembelian',
            self::PURCHASE_DELETE => 'Akses Menghapus/Membatalkan Pembelian',

            // Landed Cost
            self::PURCHASE_LANDED_COST_VIEW => 'Akses Melihat Biaya Tambahan Pembelian',
            self::PURCHASE_LANDED_COST_CREATE => 'Akses Membuat Biaya Tambahan Pembelian',
            self::PURCHASE_LANDED_COST_UPDATE => 'Akses Mengubah Draf Biaya Tambahan',
            self::PURCHASE_LANDED_COST_VALIDATE => 'Akses Validasi Biaya Tambahan Pembelian',
            self::PURCHASE_LANDED_COST_DELETE => 'Akses Menghapus/Void Biaya Tambahan Pembelian',

            // Promo
            self::PROMO_VIEW => 'Akses Melihat Promo',
            self::PROMO_CREATE => 'Akses Membuat Promo',
            self::PROMO_UPDATE => 'Akses Memperbarui Promo',
            self::PROMO_DELETE => 'Akses Menghapus Promo',
            self::PROMO_PUBLISH => 'Akses Publish Promo',

            // Customer
            self::CUSTOMER_VIEW => 'Akses Melihat Customer',
            self::CUSTOMER_CREATE => 'Akses Membuat Customer',
            self::CUSTOMER_UPDATE => 'Akses Memperbarui Customer',
            self::CUSTOMER_DELETE => 'Akses Menghapus Customer',
            self::CUSTOMER_LOYALTY => 'Akses Loyalty Customer',

            // Report
            self::REPORT_SALES => 'Akses Laporan Penjualan',
            self::REPORT_INVENTORY => 'Akses Laporan Inventori',
            self::REPORT_SHIFT => 'Akses Laporan Shift & Kas',
            self::REPORT_PRODUCT => 'Akses Laporan Produk',
            self::REPORT_PROFIT_LOSS => 'Akses Laporan Laba Rugi',
            self::REPORT_EXPORT => 'Akses Export Laporan',

            // Setting
            self::SETTING_SALES => 'Akses Pengaturan Transaksi',
            self::SETTING_TAX => 'Akses Pengaturan Pajak',
            self::SETTING_RECEIPT => 'Akses Pengaturan Struk',
            self::SETTING_PAYMENT => 'Akses Pengaturan Pembayaran',
            self::SETTING_DEVICE => 'Akses Pengaturan Device',
            self::SETTING_PRINTER => 'Akses Pengaturan Printer',
            self::SETTING_AUDIT => 'Akses Melihat Log Aktivitas',

            // Document Draft Center
            self::DRAFTS_MANAGE_ALL => 'Akses Kelola Draf Tim (Reassign & Hapus)',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::TRANSACTION_VIEW,
            self::TRANSACTION_CREATE,
            self::TRANSACTION_HOLD,
            self::TRANSACTION_REPRINT,
            self::TRANSACTION_OPEN_SHIFT,
            self::TRANSACTION_CLOSE_SHIFT,
            self::TRANSACTION_OVERRIDE_PRICE,
            self::TRANSACTION_VALIDATION_SUPERVISION,
            self::TRANSACTION_OPEN_DRAWER,
            self::TRANSACTION_VOID,
            self::TRANSACTION_REFUND,
            self::SALES_INVOICE_VIEW,
            self::SALES_INVOICE_CREATE,
            self::SALES_INVOICE_UPDATE,
            self::SALES_INVOICE_DELETE,
            self::SALES_INVOICE_ISSUE,
            self::SALES_INVOICE_RECORD_PAYMENT,
            self::SALES_INVOICE_EDIT_DUE_DATE,
            self::SALES_INVOICE_OVERRIDE_PRICE,
            self::SALES_INVOICE_APPROVE,
            self::SALES_INVOICE_VOID,
            self::SALES_RETURN_VIEW,
            self::SALES_RETURN_CREATE,
            self::SALES_RETURN_UPDATE,
            self::SALES_RETURN_VALIDATE,
            self::SALES_RETURN_DELETE,
            self::SALES_RETURN_VOID,
            self::CASH_FLOW_VIEW,
            self::CASH_FLOW_CREATE,
            self::CASH_FLOW_UPDATE,
            self::CASH_FLOW_DELETE,
            self::CASH_FLOW_APPROVE,
            self::CASH_FLOW_VOID,
            self::CASH_FLOW_CATEGORY_MANAGE => 'pos_and_transactions',

            self::PRODUCT_VIEW,
            self::PRODUCT_CREATE,
            self::PRODUCT_UPDATE,
            self::PRODUCT_DELETE,
            self::PRODUCT_CATEGORY_VIEW,
            self::PRODUCT_CATEGORY_CREATE,
            self::PRODUCT_CATEGORY_UPDATE,
            self::PRODUCT_CATEGORY_DELETE,
            self::PRODUCT_MODIFIER_VIEW,
            self::PRODUCT_MODIFIER_CREATE,
            self::PRODUCT_MODIFIER_UPDATE,
            self::PRODUCT_MODIFIER_DELETE,
            self::PRODUCT_BOM_VIEW,
            self::PRODUCT_BOM_CREATE,
            self::PRODUCT_BOM_UPDATE,
            self::PRODUCT_BOM_DELETE => 'products_and_menu',

            self::INVENTORY_VIEW,
            self::INVENTORY_VIEW_COST,
            self::INVENTORY_UPDATE,
            self::MATERIAL_VIEW,
            self::MATERIAL_CREATE,
            self::MATERIAL_UPDATE,
            self::MATERIAL_DELETE,
            self::INVENTORY_ADJUST_VIEW,
            self::INVENTORY_ADJUST_CREATE,
            self::INVENTORY_ADJUST_UPDATE,
            self::INVENTORY_ADJUST_VALIDATE,
            self::INVENTORY_ADJUST_DELETE,
            self::INVENTORY_OPNAME_VIEW,
            self::INVENTORY_OPNAME_CREATE,
            self::INVENTORY_OPNAME_UPDATE,
            self::INVENTORY_OPNAME_VALIDATE,
            self::INVENTORY_OPNAME_DELETE,
            self::INVENTORY_TRANSFER_VIEW,
            self::INVENTORY_TRANSFER_CREATE,
            self::INVENTORY_TRANSFER_UPDATE,
            self::INVENTORY_TRANSFER_VALIDATE,
            self::INVENTORY_TRANSFER_DELETE,
            self::INVENTORY_TRANSFER_RECEIVE,
            self::INVENTORY_CONVERSION_VIEW,
            self::INVENTORY_CONVERSION_CREATE,
            self::INVENTORY_CONVERSION_UPDATE,
            self::INVENTORY_CONVERSION_DELETE,
            self::INVENTORY_CONVERSION_VALIDATE,
            self::INVENTORY_CONVERSION_RECEIVE,
            self::INVENTORY_OPENING_BALANCE_VIEW,
            self::INVENTORY_OPENING_BALANCE_CREATE,
            self::INVENTORY_OPENING_BALANCE_UPDATE,
            self::INVENTORY_OPENING_BALANCE_VALIDATE,
            self::INVENTORY_OPENING_BALANCE_DELETE,
            self::INVENTORY_OPENING_BALANCE_LOCK,
            self::INVENTORY_CONSUMPTION_VIEW,
            self::INVENTORY_CONSUMPTION_CREATE,
            self::INVENTORY_CONSUMPTION_UPDATE,
            self::INVENTORY_CONSUMPTION_VALIDATE,
            self::INVENTORY_CONSUMPTION_DELETE,
            self::PURCHASE_SUPPLIER_VIEW,
            self::PURCHASE_SUPPLIER_CREATE,
            self::PURCHASE_SUPPLIER_UPDATE,
            self::PURCHASE_SUPPLIER_DELETE,
            self::PURCHASE_VIEW,
            self::PURCHASE_CREATE,
            self::PURCHASE_CREATE_DIRECT,
            self::PURCHASE_UPDATE,
            self::PURCHASE_VALIDATE,
            self::PURCHASE_DELETE,
            self::PURCHASE_LANDED_COST_VIEW,
            self::PURCHASE_LANDED_COST_CREATE,
            self::PURCHASE_LANDED_COST_UPDATE,
            self::PURCHASE_LANDED_COST_VALIDATE,
            self::PURCHASE_LANDED_COST_DELETE => 'inventory_and_supply',

            self::PROMO_VIEW,
            self::PROMO_CREATE,
            self::PROMO_UPDATE,
            self::PROMO_DELETE,
            self::PROMO_PUBLISH,
            self::CUSTOMER_VIEW,
            self::CUSTOMER_CREATE,
            self::CUSTOMER_UPDATE,
            self::CUSTOMER_DELETE,
            self::CUSTOMER_LOYALTY => 'promotions_and_crm',

            self::REPORT_SALES,
            self::REPORT_INVENTORY,
            self::REPORT_SHIFT,
            self::REPORT_PRODUCT,
            self::REPORT_PROFIT_LOSS,
            self::REPORT_EXPORT => 'reports_and_analytics',

            self::BUSINESS_VIEW,
            self::BUSINESS_BILLING,
            self::BUSINESS_SUBSCRIPTION,
            self::OUTLET_VIEW,
            self::OUTLET_CREATE,
            self::OUTLET_UPDATE,
            self::OUTLET_DELETE,
            self::SETTING_SALES,
            self::SETTING_TAX,
            self::SETTING_RECEIPT,
            self::SETTING_PAYMENT,
            self::SETTING_DEVICE,
            self::SETTING_PRINTER,
            self::SETTING_AUDIT => 'settings_and_business',

            self::USER_VIEW,
            self::USER_CREATE,
            self::USER_UPDATE,
            self::USER_DELETE,
            self::ROLE_VIEW,
            self::ROLE_CREATE,
            self::ROLE_UPDATE,
            self::ROLE_DELETE => 'employees_and_roles',

            self::DRAFTS_MANAGE_ALL => 'drafts',
        };
    }

    public function groupLabel(): string
    {
        return match ($this->group()) {
            'pos_and_transactions' => 'Transaksi & Kasir',
            'products_and_menu' => 'Produk & Menu',
            'inventory_and_supply' => 'Inventori & Rantai Pasok',
            'promotions_and_crm' => 'Promosi & Pelanggan',
            'reports_and_analytics' => 'Laporan & Analitik',
            'settings_and_business' => 'Pengaturan & Bisnis',
            'employees_and_roles' => 'Pegawai & Hak Akses',
            'drafts' => 'Pusat Draf',
            default => 'Lainnya',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $permission) => [
                $permission->value => $permission->label(),
            ])
            ->toArray();
    }

    /**
     * Daftar izin terkelompok berdasarkan grup kategori.
     *
     * @return array<string, array{key: string, label: string, permissions: array<int, array{value: string, label: string}>}>
     */
    public static function grouped(): array
    {
        $order = [
            'pos_and_transactions',
            'products_and_menu',
            'inventory_and_supply',
            'promotions_and_crm',
            'reports_and_analytics',
            'settings_and_business',
            'employees_and_roles',
            'drafts',
        ];

        $groups = [];

        foreach ($order as $groupKey) {
            $groups[$groupKey] = [
                'key' => $groupKey,
                'label' => '',
                'permissions' => [],
            ];
        }

        foreach (self::cases() as $case) {
            $groupKey = $case->group();
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'key' => $groupKey,
                    'label' => $case->groupLabel(),
                    'permissions' => [],
                ];
            } else {
                $groups[$groupKey]['label'] = $case->groupLabel();
            }

            $groups[$groupKey]['permissions'][] = [
                'value' => $case->value,
                'label' => $case->label(),
            ];
        }

        return array_values(array_filter($groups, fn ($g) => ! empty($g['permissions'])));
    }
}
