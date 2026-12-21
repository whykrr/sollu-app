<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Enums\FeatureEnum;
use App\Enums\PosDiscountModeEnum;
use App\Enums\PosIdleLockPolicyEnum;
use App\Enums\ReceiptLogoSourceEnum;
use App\Enums\RetainedCashPolicyEnum;
use App\Enums\ShiftModeEnum;
use App\Models\Outlet;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Transaction\TransactionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class PosSettingsPayloadBuilder
{
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly InventorySodService $inventorySodService,
    ) {}

    /**
     * @return array{logo_url: ?string, resolved_logo_source: ?string}
     */
    public function resolveLogoDetails(Outlet $outlet, ?string $logoSource = null): array
    {
        $source = in_array($logoSource, ReceiptLogoSourceEnum::values(), true)
            ? $logoSource
            : ReceiptLogoSourceEnum::Outlet->value;

        $business = $outlet->business;
        $outletLogoUrl = $outlet->logo_url
            ? (str_starts_with($outlet->logo_url, 'http') ? $outlet->logo_url : url($outlet->logo_url))
            : null;
        $businessLogoUrl = $business?->logo
            ? url(Storage::url($business->logo))
            : null;

        if ($source === ReceiptLogoSourceEnum::Business->value) {
            return [
                'logo_url' => $businessLogoUrl,
                'resolved_logo_source' => $businessLogoUrl !== null
                    ? ReceiptLogoSourceEnum::Business->value
                    : null,
            ];
        }

        if ($outletLogoUrl !== null) {
            return [
                'logo_url' => $outletLogoUrl,
                'resolved_logo_source' => ReceiptLogoSourceEnum::Outlet->value,
            ];
        }

        return [
            'logo_url' => $businessLogoUrl,
            'resolved_logo_source' => $businessLogoUrl !== null
                ? ReceiptLogoSourceEnum::Business->value
                : null,
        ];
    }

    public function resolveLogoUrl(Outlet $outlet, ?string $logoSource = null): ?string
    {
        return $this->resolveLogoDetails($outlet, $logoSource)['logo_url'];
    }

    public function buildOutletProfile(Outlet $outlet): array
    {
        return [
            'id' => $outlet->id,
            'name' => $outlet->name,
            'initial' => $this->transactionService->resolveOutletInitial($outlet),
            'address' => $outlet->address,
            'phone' => $outlet->phone,
            'email' => $outlet->email,
            'logo_url' => $this->resolveLogoUrl($outlet),
            'is_stock_frozen' => (bool) $outlet->is_stock_frozen,
        ];
    }

    /**
     * @param  Collection<int, mixed>  $outletSettings
     * @return array<string, mixed>
     */
    public function buildStructuredSettings(Outlet $outlet, Collection $outletSettings): array
    {
        $financialTax = (float) ($outletSettings->firstWhere('key', 'tax')?->value ?? 0.0);
        $financialServiceFee = (float) ($outletSettings->firstWhere('key', 'service_fee')?->value ?? 0.0);
        $taxIncluded = filter_var($outletSettings->firstWhere('key', 'tax_included_in_price')?->value ?? false, FILTER_VALIDATE_BOOLEAN);
        $roundingEnabled = filter_var($outletSettings->firstWhere('key', 'rounding_enabled')?->value ?? false, FILTER_VALIDATE_BOOLEAN);
        $roundingMode = (string) ($outletSettings->firstWhere('key', 'rounding_mode')?->value ?? 'nearest');

        $receiptSetting = $outletSettings->where('category', 'receipt')->firstWhere('key', 'layout_config')?->value ?? [
            'paper_size' => '58mm',
            'auto_print' => true,
            'print_kitchen_copy' => false,
            'print_checker_copy' => false,
            'show_logo' => true,
            'logo_source' => ReceiptLogoSourceEnum::Outlet->value,
            'custom_header_title' => null,
            'header_notes' => 'Terima kasih atas kunjungan Anda!',
            'show_address' => true,
            'show_phone' => true,
            'show_email' => false,
            'show_cashier_name' => true,
            'show_customer_name' => true,
            'show_order_type' => true,
            'show_modifiers' => true,
            'show_item_notes' => true,
            'show_tax_detail' => true,
            'show_service_charge' => false,
            'footer_notes' => 'Barang yang sudah dibeli tidak dapat ditukar atau dikembalikan.',
            'social_media_info' => null,
            'wifi_info' => null,
            'show_qr_code' => false,
            'qr_type' => 'invoice',
        ];

        $rawLogoSource = $receiptSetting['logo_source'] ?? ReceiptLogoSourceEnum::Outlet->value;
        $logoSource = in_array($rawLogoSource, ReceiptLogoSourceEnum::values(), true)
            ? $rawLogoSource
            : ReceiptLogoSourceEnum::Outlet->value;

        $logoDetails = $this->resolveLogoDetails($outlet, $logoSource);
        $receiptSetting['logo_source'] = $logoSource;
        $receiptSetting['resolved_logo_source'] = $logoDetails['resolved_logo_source'];
        $receiptSetting['logo_url'] = $logoDetails['logo_url'];

        $posOrderTypes = $outletSettings->where('category', 'pos')->firstWhere('key', 'pos_order_types')?->value ?? ['walk_in', 'dine_in', 'take_away'];
        if (! is_array($posOrderTypes) || empty($posOrderTypes)) {
            $posOrderTypes = ['walk_in', 'dine_in', 'take_away'];
        }

        $rawSupervisorPin = $outletSettings->where('category', 'pos')->firstWhere('key', 'enable_supervisor_pin')?->value;
        $enableSupervisorPin = false;
        if ($outlet->business?->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)) {
            $enableSupervisorPin = filter_var($rawSupervisorPin, FILTER_VALIDATE_BOOLEAN);
        }

        $centralNegative = $outlet->business?->isNegativeStockAllowed();
        if ($centralNegative !== null) {
            $allowNegativeStock = $centralNegative;
        } else {
            $allowNegativeRaw = $outletSettings->first(
                fn ($s) => in_array($s->key ?? null, ['allow_sell_negative_stock', 'allow_negative_stock'], true)
                    && in_array($s->category ?? null, ['pos', 'sales'], true)
            )?->value ?? $outletSettings->firstWhere('key', 'allow_negative_stock')?->value;

            $allowNegativeStock = $allowNegativeRaw === null
                ? $outlet->isNegativeStockAllowed()
                : (is_array($allowNegativeRaw)
                    ? filter_var($allowNegativeRaw[0] ?? false, FILTER_VALIDATE_BOOLEAN)
                    : filter_var($allowNegativeRaw, FILTER_VALIDATE_BOOLEAN));
        }

        $retainedCashPolicyRaw = (string) ($outletSettings->where('category', 'pos')->firstWhere('key', 'retained_cash_policy')?->value ?? RetainedCashPolicyEnum::Zero->value);
        $retainedCashPolicy = in_array($retainedCashPolicyRaw, RetainedCashPolicyEnum::values(), true)
            ? $retainedCashPolicyRaw
            : RetainedCashPolicyEnum::Zero->value;
        $defaultRetainedCashAmount = max(
            0.0,
            (float) ($outletSettings->where('category', 'pos')->firstWhere('key', 'default_retained_cash_amount')?->value ?? 0.0)
        );
        $blindCloseShift = filter_var(
            $outletSettings->where('category', 'pos')->firstWhere('key', 'blind_close_shift')?->value ?? false,
            FILTER_VALIDATE_BOOLEAN
        );
        $shiftModeRaw = (string) ($outletSettings->where('category', 'pos')->firstWhere('key', 'shift_mode')?->value ?? ShiftModeEnum::SharedDrawer->value);
        $shiftMode = in_array($shiftModeRaw, ShiftModeEnum::values(), true)
            ? $shiftModeRaw
            : ShiftModeEnum::SharedDrawer->value;
        $idleLockPolicyRaw = (string) ($outletSettings->where('category', 'pos')->firstWhere('key', 'idle_lock_policy')?->value ?? PosIdleLockPolicyEnum::Off->value);
        $idleLockPolicy = in_array($idleLockPolicyRaw, PosIdleLockPolicyEnum::values(), true)
            ? $idleLockPolicyRaw
            : PosIdleLockPolicyEnum::Off->value;
        $idleLockTimeoutMinutes = max(
            1,
            min(120, (int) ($outletSettings->where('category', 'pos')->firstWhere('key', 'idle_lock_timeout_minutes')?->value ?? 5))
        );
        $requireExplicitPaymentMethod = filter_var(
            $outletSettings->where('category', 'pos')->firstWhere('key', 'require_explicit_payment_method')?->value ?? false,
            FILTER_VALIDATE_BOOLEAN
        );
        $posDiscountModeRaw = (string) ($outletSettings->where('category', 'pos')->firstWhere('key', 'pos_discount_mode')?->value ?? PosDiscountModeEnum::Both->value);
        $posDiscountMode = in_array($posDiscountModeRaw, PosDiscountModeEnum::values(), true)
            ? $posDiscountModeRaw
            : PosDiscountModeEnum::Both->value;

        $hasSplitPaymentFeature = (bool) $outlet->business?->hasFeature(FeatureEnum::SPLIT_PAYMENT);
        $splitPaymentSettingRow = $outletSettings->where('category', 'pos')->firstWhere('key', 'enable_split_payment');
        $splitBillSettingRow = $outletSettings->where('category', 'pos')->firstWhere('key', 'enable_split_bill');
        $maxSplitSettingRow = $outletSettings->where('category', 'pos')->firstWhere('key', 'max_split_payments');

        $enableSplitPayment = $hasSplitPaymentFeature
            && ($splitPaymentSettingRow === null
                ? true
                : filter_var($splitPaymentSettingRow->value, FILTER_VALIDATE_BOOLEAN));
        $enableSplitBill = $enableSplitPayment
            && ($splitBillSettingRow === null
                ? true
                : filter_var($splitBillSettingRow->value, FILTER_VALIDATE_BOOLEAN));
        $maxSplitPayments = $maxSplitSettingRow === null
            ? 3
            : (($maxSplitSettingRow->value === null || $maxSplitSettingRow->value === '')
                ? null
                : max(2, min(10, (int) $maxSplitSettingRow->value)));

        $activeFeatures = $outlet->business
            ? array_values(array_map(
                fn ($f) => $f instanceof FeatureEnum ? $f->value : (string) $f,
                $outlet->business->activePlanFeatures()
            ))
            : [];

        $inventorySod = $this->inventorySodService->getSettings($outlet->business);
        $inventoryConversion = $outlet->business?->getInventoryConversionSettings() ?? [
            'workflow_mode' => 'direct',
            'allow_cross_outlet' => false,
            'show_hpp' => true,
            'allow_stock_request' => false,
            'allow_partial_fulfillment' => false,
        ];
        $inventoryTransfer = $outlet->business?->getInventoryTransferSettings() ?? [
            'transfer_mode' => 'direct',
            'show_hpp' => true,
            'allow_stock_request' => false,
            'allow_partial_fulfillment' => false,
        ];

        return [
            'active_features' => $activeFeatures,
            'enable_supervisor_pin' => $enableSupervisorPin,
            'inventory_sod' => $inventorySod,
            'inventory_conversion' => $inventoryConversion,
            'inventory_transfer' => $inventoryTransfer,
            'tax_percentage' => $financialTax,
            'service_charge_percentage' => $financialServiceFee,
            'tax_included_in_price' => $taxIncluded,
            'rounding_enabled' => $roundingEnabled,
            'rounding_mode' => $roundingMode,
            'allow_negative_stock' => $allowNegativeStock,
            'pos_order_types' => $posOrderTypes,
            'retained_cash_policy' => $retainedCashPolicy,
            'default_retained_cash_amount' => $defaultRetainedCashAmount,
            'blind_close_shift' => $blindCloseShift,
            'shift_mode' => $shiftMode,
            'idle_lock_policy' => $idleLockPolicy,
            'idle_lock_timeout_minutes' => $idleLockTimeoutMinutes,
            'require_explicit_payment_method' => $requireExplicitPaymentMethod,
            'pos_discount_mode' => $posDiscountMode,
            'split_payment' => [
                'enabled' => $enableSplitPayment,
                'allow_split_bill' => $enableSplitBill,
                'max_payments' => $maxSplitPayments,
            ],
            'receipt' => $receiptSetting,
        ];
    }
}
