<?php

declare(strict_types=1);

namespace App\Enums;

enum DraftDocumentTypeEnum: string
{
    // Inventory
    case PurchaseOrder = 'purchase_order';
    case PurchaseReturn = 'purchase_return';
    case StockTransfer = 'stock_transfer';
    case StockAdjustment = 'stock_adjustment';
    case StockOpname = 'stock_opname';
    case StockConversion = 'stock_conversion';
    case StockConsumption = 'stock_consumption';
    case LandedCost = 'landed_cost';
    case OpeningBalance = 'opening_balance';

    // Transactions
    case SalesInvoice = 'sales_invoice';
    case SalesReturn = 'sales_return';
    case CashFlow = 'cash_flow';

    // Master & Marketing
    case Product = 'product';
    case Service = 'service';
    case Promotion = 'promotion';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseOrder => 'Purchase Order',
            self::PurchaseReturn => 'Retur Pembelian',
            self::StockTransfer => 'Transfer Stok',
            self::StockAdjustment => 'Penyesuaian Stok',
            self::StockOpname => 'Stok Opname',
            self::StockConversion => 'Konversi Stok',
            self::StockConsumption => 'Pemakaian Stok',
            self::LandedCost => 'Biaya Tambahan (Landed Cost)',
            self::OpeningBalance => 'Saldo Awal Stok',
            self::SalesInvoice => 'Faktur Penjualan',
            self::SalesReturn => 'Retur Penjualan',
            self::CashFlow => 'Kas & Arus Kas',
            self::Product => 'Produk',
            self::Service => 'Jasa / Layanan',
            self::Promotion => 'Promosi',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::PurchaseOrder,
            self::PurchaseReturn,
            self::StockTransfer,
            self::StockAdjustment,
            self::StockOpname,
            self::StockConversion,
            self::StockConsumption,
            self::LandedCost,
            self::OpeningBalance => 'inventory',

            self::SalesInvoice,
            self::SalesReturn,
            self::CashFlow => 'transactions',

            self::Product,
            self::Service => 'master',

            self::Promotion => 'marketing',
        };
    }

    public function categoryLabel(): string
    {
        return match ($this->category()) {
            'inventory' => 'Inventori',
            'transactions' => 'Transaksi',
            'master' => 'Master Data',
            'marketing' => 'Pemasaran',
            default => 'Lainnya',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::PurchaseOrder, self::PurchaseReturn => 'badge-primary',
            self::StockTransfer => 'badge-purple',
            self::StockAdjustment, self::StockConsumption => 'badge-warning',
            self::StockOpname => 'badge-info',
            self::StockConversion => 'badge-info',
            self::LandedCost, self::OpeningBalance => 'badge-neutral',
            self::SalesInvoice => 'badge-success',
            self::SalesReturn => 'badge-danger',
            self::CashFlow => 'badge-info',
            self::Product, self::Service => 'badge-primary',
            self::Promotion => 'badge-purple',
        };
    }

    public function indexRoute(): string
    {
        return match ($this) {
            self::PurchaseOrder, self::PurchaseReturn => 'inventory.purchases.index',
            self::StockTransfer => 'inventory.transfers.index',
            self::StockAdjustment => 'inventory.adjustments.index',
            self::StockOpname => 'inventory.opnames.index',
            self::StockConversion => 'inventory.conversions.index',
            self::StockConsumption => 'inventory.consumptions.index',
            self::LandedCost => 'inventory.landed-costs.index',
            self::OpeningBalance => 'inventory.opening-balances.index',
            self::SalesInvoice => 'transactions.invoices.index',
            self::SalesReturn => 'transactions.sales-returns.index',
            self::CashFlow => 'transactions.cash-flows.index',
            self::Product => 'master.products.index',
            self::Service => 'master.services.index',
            self::Promotion => 'promotions.index',
        };
    }

    /**
     * Permissions required to create/resume/publish this document type (any-of).
     *
     * @return array<int, string>
     */
    public function createPermissions(): array
    {
        return match ($this) {
            self::PurchaseOrder => [
                PermissionEnum::PURCHASE_CREATE->value,
                PermissionEnum::PURCHASE_CREATE_DIRECT->value,
            ],
            self::PurchaseReturn => [
                PermissionEnum::PURCHASE_UPDATE->value,
                PermissionEnum::PURCHASE_CREATE->value,
            ],
            self::StockTransfer => [PermissionEnum::INVENTORY_TRANSFER_CREATE->value],
            self::StockAdjustment => [PermissionEnum::INVENTORY_ADJUST_CREATE->value],
            self::StockOpname => [PermissionEnum::INVENTORY_OPNAME_CREATE->value],
            self::StockConversion => [PermissionEnum::INVENTORY_CONVERSION_CREATE->value],
            self::StockConsumption => [PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value],
            self::LandedCost => [PermissionEnum::PURCHASE_LANDED_COST_CREATE->value],
            self::OpeningBalance => [PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value],
            self::SalesInvoice => [PermissionEnum::SALES_INVOICE_CREATE->value],
            self::SalesReturn => [PermissionEnum::SALES_RETURN_CREATE->value],
            self::CashFlow => [PermissionEnum::CASH_FLOW_CREATE->value],
            self::Product => [PermissionEnum::PRODUCT_CREATE->value],
            self::Service => [PermissionEnum::PRODUCT_CREATE->value],
            self::Promotion => [PermissionEnum::PROMO_CREATE->value],
        };
    }

    public function feature(): FeatureEnum
    {
        return match ($this) {
            self::PurchaseOrder, self::PurchaseReturn => FeatureEnum::PURCHASE_ORDER,
            self::StockTransfer => FeatureEnum::STOCK_TRANSFERS,
            self::StockAdjustment => FeatureEnum::STOCK_ADJUSTMENTS,
            self::StockOpname => FeatureEnum::STOCK_OPNAME,
            self::StockConversion => FeatureEnum::STOCK_CONVERSIONS,
            self::StockConsumption => FeatureEnum::INTERNAL_CONSUMPTION,
            self::LandedCost => FeatureEnum::LANDED_COST,
            self::OpeningBalance => FeatureEnum::INVENTORY_MANAGEMENT,
            self::SalesInvoice => FeatureEnum::SALES_INVOICE,
            self::SalesReturn => FeatureEnum::SALES_RETURN,
            self::CashFlow => FeatureEnum::CASH_FLOW,
            self::Product => FeatureEnum::PRODUCT_CATALOG,
            self::Service => FeatureEnum::SERVICE_CATALOG,
            self::Promotion => FeatureEnum::PROMO_MANAGEMENT,
        };
    }

    public function isOutletScoped(): bool
    {
        return ! in_array($this, [self::Product, self::Service, self::Promotion], true);
    }

    public function hasBinaryFields(): bool
    {
        return in_array($this, [self::Product, self::Service, self::CashFlow], true);
    }

    public function supportsPos(): bool
    {
        return in_array($this, [
            self::StockAdjustment,
            self::StockConversion,
            self::StockTransfer,
        ], true);
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return array<int, string>
     */
    public static function posValues(): array
    {
        return array_values(array_map(
            fn (self $case) => $case->value,
            array_filter(self::cases(), fn (self $case) => $case->supportsPos()),
        ));
    }

    /**
     * @return array<int, array{value: string, label: string, category: string, category_label: string, color: string, index_route: string, is_outlet_scoped: bool, has_binary_fields: bool, supports_pos: bool}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case) => [
            'value' => $case->value,
            'label' => $case->label(),
            'category' => $case->category(),
            'category_label' => $case->categoryLabel(),
            'color' => $case->color(),
            'index_route' => $case->indexRoute(),
            'is_outlet_scoped' => $case->isOutletScoped(),
            'has_binary_fields' => $case->hasBinaryFields(),
            'supports_pos' => $case->supportsPos(),
        ], self::cases());
    }
}
