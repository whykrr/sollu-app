<?php

namespace App\Support\Enums;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\AuditModuleEnum;
use App\Enums\BusinessStatus;
use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\CustomerGender;
use App\Enums\DatePresetEnum;
use App\Enums\DeviceTypeEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\LandedCostAllocationMethod;
use App\Enums\LandedCostChargeType;
use App\Enums\LandedCostStatus;
use App\Enums\NotificationCategoryEnum;
use App\Enums\NotificationScopeEnum;
use App\Enums\NotificationTypeEnum;
use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use App\Enums\PaymentManualValidationStatus;
use App\Enums\PaymentMethodType;
use App\Enums\PaymentReferencePolicy;
use App\Enums\PaymentTermEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\PosDiscountModeEnum;
use App\Enums\PosIdleLockPolicyEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\PromotionApplicationMode;
use App\Enums\PromotionDiscountType;
use App\Enums\PromotionStatus;
use App\Enums\PromotionTargetScope;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\ReceiptLogoSourceEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Enums\RetainedCashPolicyEnum;
use App\Enums\RoleEnum;
use App\Enums\RoleTemplateEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SalesInvoiceTaxModeEnum;
use App\Enums\SalesReturnDisposition;
use App\Enums\SalesReturnRefundMethod;
use App\Enums\SalesReturnStatus;
use App\Enums\ShiftCashLogType;
use App\Enums\ShiftModeEnum;
use App\Enums\ShiftStatus;
use App\Enums\StockConsumptionCategory;
use App\Enums\StockConsumptionStatus;
use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionLineRole;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Enums\StockInitiationType;
use App\Enums\StockOpnameMode;
use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use App\Models\Feature;
use Illuminate\Support\Facades\Cache;

class FrontendEnumProvider
{
    /**
     * Cache in-memory hasil serialisasi enum.
     *
     * @var array<string, array<string, mixed>>|null
     */
    protected static ?array $cachedEnums = null;

    /**
     * Daftar Backed Enum yang di-expose ke antarmuka pengguna (Frontend).
     *
     * @var array<class-string>
     */
    protected static array $frontendEnums = [
        AdjustmentReason::class,
        AdjustmentStatus::class,
        AuditModuleEnum::class,
        BusinessStatus::class,
        CashFlowSourceEnum::class,
        CashFlowStatusEnum::class,
        CashFlowTypeEnum::class,
        CustomerGender::class,
        DatePresetEnum::class,
        DeviceTypeEnum::class,
        DraftDocumentTypeEnum::class,
        FeatureEnum::class,
        GoodsReceiptStatus::class,
        InventoryAccountingImpact::class,
        InventoryMovementType::class,
        LandedCostAllocationMethod::class,
        LandedCostChargeType::class,
        LandedCostStatus::class,
        NotificationCategoryEnum::class,
        NotificationScopeEnum::class,
        NotificationTypeEnum::class,
        OpeningBalanceMode::class,
        OpeningBalanceStatus::class,
        PaymentMethodType::class,
        PaymentReferencePolicy::class,
        PaymentTermEnum::class,
        PermissionEnum::class,
        PlanEnum::class,
        PosDiscountModeEnum::class,
        PosIdleLockPolicyEnum::class,
        ProductTypeEnum::class,
        PromotionApplicationMode::class,
        PromotionDiscountType::class,
        PromotionStatus::class,
        PromotionTargetScope::class,
        PurchaseOrderStatus::class,
        PurchaseReturnStatus::class,
        ReceiptLogoSourceEnum::class,
        ReportVisibilityKeyEnum::class,
        RetainedCashPolicyEnum::class,
        RoleEnum::class,
        RoleTemplateEnum::class,
        SalesChannelEnum::class,
        SalesInvoiceTaxModeEnum::class,
        SalesReturnDisposition::class,
        SalesReturnRefundMethod::class,
        SalesReturnStatus::class,
        ShiftModeEnum::class,
        ShiftStatus::class,
        ShiftCashLogType::class,
        StockConsumptionCategory::class,
        StockConsumptionStatus::class,
        StockConversionAllocationMethod::class,
        StockConversionLineRole::class,
        StockConversionMode::class,
        StockConversionStatus::class,
        StockConversionType::class,
        StockInitiationType::class,
        StockOpnameMode::class,
        StockOpnameScope::class,
        StockOpnameStatus::class,
        StockTransferMode::class,
        StockTransferStatus::class,
        TransactionStatus::class,
        TransactionPaymentStatus::class,
        TransactionTypeEnum::class,
        InvoiceStatus::class,
        PaymentManualValidationStatus::class,
        SubscriptionStatus::class,
    ];

    /**
     * Ambil seluruh representasi enum untuk frontend.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        if (static::$cachedEnums !== null) {
            return static::$cachedEnums;
        }

        return static::$cachedEnums = Cache::remember('system:frontend_enums', 86400, function () {
            $result = [];

            foreach (static::$frontendEnums as $enumClass) {
                if (! enum_exists($enumClass)) {
                    continue;
                }

                $shortName = class_basename($enumClass);
                $result[$shortName] = static::transform($enumClass);
            }

            return $result;
        });
    }

    /**
     * Transform Backed Enum class ke representasi array terstruktur.
     *
     * @param  class-string  $enumClass
     * @return array<string, mixed>
     */
    public static function transform(string $enumClass): array
    {
        $data = [];
        $meta = [];
        $options = [];

        // Special handling for FeatureEnum: metadata & grouping come from database
        if ($enumClass === FeatureEnum::class && class_exists(Feature::class)) {
            $features = Feature::getAllCached()->keyBy('code');
            $grouped = [];

            foreach ($enumClass::cases() as $case) {
                $value = $case->value;
                $name = $case->name;

                $data[$name] = $value;
                $upperName = strtoupper($name);
                if ($upperName !== $name) {
                    $data[$upperName] = $value;
                }

                $featureModel = $features->get($value);
                $label = $featureModel?->name ?? $name;
                $description = $featureModel?->description ?? '';
                $groupLabel = $featureModel?->group_label ?? 'Lainnya';

                $meta[$value] = [
                    'label' => $label,
                    'description' => $description,
                    'group' => $featureModel?->group ?? 'other',
                    'group_label' => $groupLabel,
                ];

                $options[] = [
                    'value' => $value,
                    'label' => $label,
                ];

                $grouped[$groupLabel][] = [
                    'value' => $value,
                    'label' => $label,
                    'description' => $description,
                ];
            }

            $data['_meta'] = $meta;
            $data['_options'] = $options;
            $data['_grouped'] = $grouped;

            return $data;
        }

        foreach ($enumClass::cases() as $case) {
            $value = $case->value;
            $name = $case->name;

            // Direct mapping case name ke value (PascalCase & UPPERCASE fallback)
            $data[$name] = $value;
            $upperName = strtoupper($name);
            if ($upperName !== $name) {
                $data[$upperName] = $value;
            }

            $label = method_exists($case, 'label') ? $case->label() : $name;
            $color = method_exists($case, 'color') ? $case->color() : null;

            $meta[$value] = array_filter([
                'label' => $label,
                'color' => $color,
            ], fn ($val) => $val !== null);

            $options[] = [
                'value' => $value,
                'label' => $label,
            ];
        }

        $data['_meta'] = $meta;
        $data['_options'] = $options;

        if (method_exists($enumClass, 'grouped')) {
            $data['_grouped'] = $enumClass::grouped();
        }

        return $data;
    }

    /**
     * Reset cache (berguna saat testing).
     */
    public static function clearCache(): void
    {
        static::$cachedEnums = null;
        Cache::forget('system:frontend_enums');
    }
}
