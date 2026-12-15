<?php

namespace App\Enums;

enum InventoryMovementType: string
{
    case Sale = 'sale';
    case SaleReturn = 'sale_return';
    case SalesReturnRestock = 'sales_return_restock';
    case SalesReturnScrap = 'sales_return_scrap';
    case SalesReturnVoid = 'sales_return_void';
    case Purchase = 'purchase';
    case PurchaseVoid = 'purchase_void';
    case PurchaseReturn = 'purchase_return';
    case PurchaseReturnVoid = 'purchase_return_void';
    case LandedCostCapitalization = 'landed_cost_capitalization';
    case LandedCostVariance = 'landed_cost_variance';
    case LandedCostVoid = 'landed_cost_void';
    case OpeningStock = 'opening_stock';
    case OpeningCorrectionIn = 'opening_correction_in';
    case OpeningCorrectionOut = 'opening_correction_out';
    case CostRevaluation = 'cost_revaluation';
    case Adjustment = 'adjustment';
    case AdjustmentIn = 'adjustment_in';
    case AdjustmentOut = 'adjustment_out';
    case AdjustmentVoidIn = 'adjustment_void_in';
    case AdjustmentVoidOut = 'adjustment_void_out';
    case RecipeDeduction = 'recipe_deduction';
    case RecipeReturn = 'recipe_return';
    case BundleDeduction = 'bundle_deduction';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case TransitLoss = 'transit_loss';
    case ConversionIn = 'conversion_in';
    case ConversionOut = 'conversion_out';
    case Waste = 'waste';
    case InternalConsumption = 'internal_consumption';
    case InternalConsumptionVoid = 'internal_consumption_void';
    case Opname = 'opname';
    case OpnameSurplus = 'opname_surplus';
    case OpnameDeficit = 'opname_deficit';
    case OpnameVoidSurplus = 'opname_void_surplus';
    case OpnameVoidDeficit = 'opname_void_deficit';

    /**
     * Get human-readable label in Indonesian.
     */
    public function label(): string
    {
        return match ($this) {
            self::Sale => 'Penjualan',
            self::SaleReturn => 'Retur/Void Penjualan',
            self::SalesReturnRestock => 'Retur Penjualan (Restock)',
            self::SalesReturnScrap => 'Retur Penjualan (Rusak / Scrap)',
            self::SalesReturnVoid => 'Void Retur Penjualan',
            self::Purchase => 'Pembelian',
            self::PurchaseVoid => 'Void Pembelian',
            self::PurchaseReturn => 'Retur Pembelian',
            self::PurchaseReturnVoid => 'Void Retur Pembelian',
            self::LandedCostCapitalization => 'Kapitalisasi Biaya Tambahan',
            self::LandedCostVariance => 'Varians HPP Biaya Tambahan',
            self::LandedCostVoid => 'Void Biaya Tambahan',
            self::OpeningStock => 'Stok Awal',
            self::OpeningCorrectionIn => 'Koreksi Saldo Awal Masuk',
            self::OpeningCorrectionOut => 'Koreksi Saldo Awal Keluar',
            self::CostRevaluation => 'Revaluasi HPP',
            self::Adjustment => 'Penyesuaian Stok',
            self::AdjustmentIn => 'Penyesuaian Masuk',
            self::AdjustmentOut => 'Penyesuaian Keluar',
            self::AdjustmentVoidIn => 'Void Penyesuaian Keluar',
            self::AdjustmentVoidOut => 'Void Penyesuaian Masuk',
            self::RecipeDeduction => 'Pemakaian Resep',
            self::RecipeReturn => 'Pembatalan Resep',
            self::BundleDeduction => 'Deduksi Bundle',
            self::TransferIn => 'Transfer Masuk',
            self::TransferOut => 'Transfer Keluar',
            self::TransitLoss => 'Susut / Hilang Transit',
            self::ConversionIn => 'Konversi Masuk',
            self::ConversionOut => 'Konversi Keluar',
            self::Waste => 'Kerusakan / Waste',
            self::InternalConsumption => 'Pemakaian Internal',
            self::InternalConsumptionVoid => 'Void Pemakaian Internal',
            self::Opname => 'Penyesuaian Opname',
            self::OpnameSurplus => 'Selisih Lebih Opname',
            self::OpnameDeficit => 'Selisih Kurang Opname',
            self::OpnameVoidSurplus => 'Void Surplus Opname',
            self::OpnameVoidDeficit => 'Void Defisit Opname',
        };
    }

    /**
     * Get badge color CSS class.
     */
    public function color(): string
    {
        return match ($this) {
            self::Purchase, self::PurchaseReturnVoid, self::OpeningStock, self::OpeningCorrectionIn, self::TransferIn, self::ConversionIn, self::AdjustmentIn, self::AdjustmentVoidIn, self::OpnameSurplus, self::OpnameVoidDeficit, self::RecipeReturn, self::SaleReturn, self::SalesReturnRestock, self::InternalConsumptionVoid => 'badge-success',
            self::Sale, self::RecipeDeduction, self::BundleDeduction, self::CostRevaluation, self::LandedCostCapitalization, self::LandedCostVoid => 'badge-info',
            self::TransferOut, self::ConversionOut, self::PurchaseReturn, self::OpeningCorrectionOut, self::InternalConsumption, self::SalesReturnVoid => 'badge-warning',
            self::Waste, self::OpnameDeficit, self::OpnameVoidSurplus, self::PurchaseVoid, self::AdjustmentOut, self::AdjustmentVoidOut, self::TransitLoss, self::SalesReturnScrap, self::LandedCostVariance => 'badge-danger',
            self::Adjustment, self::Opname => 'badge-gray',
        };
    }

    /**
     * Group key for categorization.
     */
    public function group(): string
    {
        return match ($this) {
            self::OpeningStock, self::OpeningCorrectionIn, self::OpeningCorrectionOut, self::CostRevaluation => 'opening',
            self::Purchase, self::PurchaseVoid, self::PurchaseReturn, self::PurchaseReturnVoid, self::LandedCostCapitalization, self::LandedCostVariance, self::LandedCostVoid => 'purchase',
            self::Sale, self::SaleReturn, self::SalesReturnRestock, self::SalesReturnScrap, self::SalesReturnVoid, self::RecipeDeduction, self::RecipeReturn, self::BundleDeduction => 'sales',
            self::InternalConsumption, self::InternalConsumptionVoid => 'consumption',
            self::Adjustment, self::AdjustmentIn, self::AdjustmentOut, self::AdjustmentVoidIn, self::AdjustmentVoidOut, self::Opname, self::OpnameSurplus, self::OpnameDeficit, self::OpnameVoidSurplus, self::OpnameVoidDeficit, self::Waste => 'adjustment',
            self::TransferIn, self::TransferOut, self::TransitLoss => 'transfer',
            self::ConversionIn, self::ConversionOut => 'conversion',
        };
    }

    /**
     * Group label for categorization in UI.
     */
    public function groupLabel(): string
    {
        return match ($this->group()) {
            'opening' => 'Saldo Awal & Revaluasi',
            'purchase' => 'Pembelian & Pengadaan',
            'sales' => 'Penjualan & Resep',
            'adjustment' => 'Penyesuaian & Opname',
            'transfer' => 'Transfer Stok',
            'conversion' => 'Konversi Stok',
            'consumption' => 'Pemakaian Internal',
            default => 'Lainnya',
        };
    }

    /**
     * Determine if movement generally adds to inventory stock.
     */
    public function isIncrease(): bool
    {
        return match ($this) {
            self::Purchase,
            self::PurchaseReturnVoid,
            self::OpeningStock,
            self::OpeningCorrectionIn,
            self::TransferIn,
            self::ConversionIn,
            self::AdjustmentIn,
            self::AdjustmentVoidIn,
            self::OpnameSurplus,
            self::OpnameVoidDeficit,
            self::RecipeReturn,
            self::SaleReturn,
            self::SalesReturnRestock,
            self::InternalConsumptionVoid => true,
            default => false,
        };
    }

    /**
     * Determine if movement generally reduces inventory stock.
     */
    public function isDecrease(): bool
    {
        return match ($this) {
            self::Sale,
            self::RecipeDeduction,
            self::BundleDeduction,
            self::TransferOut,
            self::ConversionOut,
            self::Waste,
            self::OpnameDeficit,
            self::OpnameVoidSurplus,
            self::PurchaseVoid,
            self::PurchaseReturn,
            self::AdjustmentOut,
            self::AdjustmentVoidOut,
            self::OpeningCorrectionOut,
            self::SalesReturnVoid,
            self::InternalConsumption => true,
            default => false,
        };
    }

    /**
     * Default accounting impact classification for the immutable ledger.
     */
    public function defaultAccountingImpact(): InventoryAccountingImpact
    {
        return match ($this) {
            self::OpeningStock,
            self::OpeningCorrectionIn,
            self::OpeningCorrectionOut,
            self::CostRevaluation => InventoryAccountingImpact::OpeningEquity,

            self::Waste,
            self::AdjustmentOut,
            self::AdjustmentIn,
            self::AdjustmentVoidIn,
            self::AdjustmentVoidOut,
            self::OpnameDeficit,
            self::OpnameSurplus,
            self::OpnameVoidDeficit,
            self::OpnameVoidSurplus,
            self::TransitLoss,
            self::SalesReturnScrap,
            self::InternalConsumption,
            self::InternalConsumptionVoid,
            self::LandedCostVariance => InventoryAccountingImpact::OperatingPnl,

            default => InventoryAccountingImpact::Neutral,
        };
    }

    /**
     * Signed P&L OPEX multiplier (+1 increases expense/loss, -1 reduces expense/recovery, 0 non-P&L).
     */
    public function pnlMultiplier(): int
    {
        return match ($this) {
            self::Waste,
            self::AdjustmentOut,
            self::AdjustmentVoidOut,
            self::OpnameDeficit,
            self::OpnameVoidSurplus,
            self::TransitLoss,
            self::SalesReturnScrap,
            self::InternalConsumption,
            self::LandedCostVariance => 1,

            self::AdjustmentIn,
            self::AdjustmentVoidIn,
            self::OpnameSurplus,
            self::OpnameVoidDeficit,
            self::InternalConsumptionVoid => -1,

            default => 0,
        };
    }

    /**
     * Get grouped array of options for selection UI.
     *
     * @return array<string, array<int, array{value: string, label: string}>>
     */
    public static function grouped(): array
    {
        $result = [];
        foreach (self::cases() as $case) {
            $groupName = $case->groupLabel();
            $result[$groupName][] = [
                'value' => $case->value,
                'label' => $case->label(),
            ];
        }

        return $result;
    }

    /**
     * Movement types belonging to initial/opening balance lifecycle (grace period eligible).
     *
     * @return array<int, string>
     */
    public static function initialStockValues(): array
    {
        return [
            self::OpeningStock->value,
            self::OpeningCorrectionIn->value,
            self::OpeningCorrectionOut->value,
            self::CostRevaluation->value,
            self::Adjustment->value,
        ];
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Whether outgoing reversal unwinds original purchase unit_cost rather than current average_cost.
     */
    public function isOriginalCostUnwind(): bool
    {
        return match ($this) {
            self::PurchaseVoid,
            self::PurchaseReturn => true,
            default => false,
        };
    }

    /**
     * Whether movement represents non-physical landed cost capitalization/void adjusting asset value.
     */
    public function isLandedCostCapitalization(): bool
    {
        return match ($this) {
            self::LandedCostCapitalization,
            self::LandedCostVoid => true,
            default => false,
        };
    }

    /**
     * Whether movement explicitly resets running average_cost without changing physical stock.
     */
    public function isCostRevaluation(): bool
    {
        return $this === self::CostRevaluation;
    }
}
