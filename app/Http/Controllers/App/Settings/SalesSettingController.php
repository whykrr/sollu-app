<?php

namespace App\Http\Controllers\App\Settings;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PosDiscountModeEnum;
use App\Enums\PosIdleLockPolicyEnum;
use App\Enums\RetainedCashPolicyEnum;
use App\Enums\ShiftModeEnum;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Settings\UpdateSalesSettingRequest;
use App\Models\Outlet;
use App\Services\App\CashFlow\CashFlowSettingResolver;
use App\Services\App\Outlet\ManageOutletSettingService;
use App\Services\App\SalesInvoice\SalesInvoiceSettingResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SalesSettingController extends Controller
{
    public function __construct(
        protected ManageOutletSettingService $settingService,
        protected SalesInvoiceSettingResolver $invoiceSettingResolver,
        protected CashFlowSettingResolver $cashFlowSettingResolver,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        if (! $user->can(PermissionEnum::SETTING_SALES->value)
            && ! $user->can(PermissionEnum::SETTING_TAX->value)
            && ! $user->can(PermissionEnum::SETTING_RECEIPT->value)) {
            throw new AuthorizationException;
        }

        $businessId = $request->user()->business_id;
        $outlets = Outlet::where('business_id', $businessId)
            ->where('is_active', true)
            ->select('id', 'name', 'slug', 'address', 'phone', 'email', 'logo_url')
            ->orderBy('name')
            ->get();

        $selectedOutletId = SelectedOutlet::resolveEffectiveOutletId($request->user(), $request->get('outlet_id'))
            ?? $outlets->first()?->id;

        $targetOutlet = $outlets->firstWhere('id', $selectedOutletId) ?? $outlets->first();

        $hasSplitPaymentFeature = (bool) $request->user()->business?->hasFeature(FeatureEnum::SPLIT_PAYMENT);

        $posSettings = [
            'enable_supervisor_pin' => false,
            'allow_negative_stock' => $targetOutlet ? $targetOutlet->isNegativeStockAllowed() : false,
            'pos_order_types' => ['walk_in', 'dine_in', 'take_away'],
            'retained_cash_policy' => RetainedCashPolicyEnum::Zero->value,
            'default_retained_cash_amount' => 0.0,
            'blind_close_shift' => false,
            'pos_discount_mode' => PosDiscountModeEnum::Both->value,
            'enable_split_payment' => $hasSplitPaymentFeature,
            'enable_split_bill' => $hasSplitPaymentFeature,
            'max_split_payments' => 3,
            'shift_mode' => ShiftModeEnum::SharedDrawer->value,
            'idle_lock_policy' => PosIdleLockPolicyEnum::Off->value,
            'idle_lock_timeout_minutes' => 5,
            'require_explicit_payment_method' => false,
        ];

        $taxSettings = [
            'financial_tax' => 0.0,
            'financial_service_fee' => 0.0,
            'tax_included_in_price' => false,
            'rounding_enabled' => false,
            'rounding_mode' => 'nearest',
        ];

        $receiptSetting = null;
        $salesInvoiceSettings = [];
        $cashFlowSettings = [];

        if ($targetOutlet) {
            $allSettings = $targetOutlet->settings()
                ->whereIn('category', ['sales', 'pos', 'financial', 'receipt', 'sales_invoice', 'cash_flow'])
                ->get();

            $targetOutlet->setRelation('settings', $allSettings);
            $salesInvoiceSettings = $this->invoiceSettingResolver->resolve($targetOutlet);
            $cashFlowSettings = $this->cashFlowSettingResolver->resolve($targetOutlet);

            foreach ($allSettings as $setting) {
                if ($setting->category === 'pos') {
                    if ($setting->key === 'enable_supervisor_pin') {
                        $posSettings['enable_supervisor_pin'] = filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
                    } elseif ($setting->key === 'pos_order_types') {
                        $posSettings['pos_order_types'] = is_array($setting->value) ? $setting->value : ['walk_in', 'dine_in', 'take_away'];
                    } elseif ($setting->key === 'retained_cash_policy') {
                        $policy = (string) $setting->value;
                        $posSettings['retained_cash_policy'] = in_array($policy, RetainedCashPolicyEnum::values(), true)
                            ? $policy
                            : RetainedCashPolicyEnum::Zero->value;
                    } elseif ($setting->key === 'default_retained_cash_amount') {
                        $posSettings['default_retained_cash_amount'] = max(0.0, (float) $setting->value);
                    } elseif ($setting->key === 'blind_close_shift') {
                        $posSettings['blind_close_shift'] = filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
                    } elseif ($setting->key === 'pos_discount_mode') {
                        $mode = (string) $setting->value;
                        $posSettings['pos_discount_mode'] = in_array($mode, PosDiscountModeEnum::values(), true)
                            ? $mode
                            : PosDiscountModeEnum::Both->value;
                    } elseif ($setting->key === 'enable_split_payment') {
                        $posSettings['enable_split_payment'] = $hasSplitPaymentFeature
                            && filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
                    } elseif ($setting->key === 'enable_split_bill') {
                        $posSettings['enable_split_bill'] = $hasSplitPaymentFeature
                            && filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
                    } elseif ($setting->key === 'max_split_payments') {
                        $rawMax = $setting->value;
                        $posSettings['max_split_payments'] = ($rawMax === null || $rawMax === '')
                            ? null
                            : max(2, min(10, (int) $rawMax));
                    } elseif ($setting->key === 'shift_mode') {
                        $shiftMode = (string) $setting->value;
                        $posSettings['shift_mode'] = in_array($shiftMode, ShiftModeEnum::values(), true)
                            ? $shiftMode
                            : ShiftModeEnum::SharedDrawer->value;
                    } elseif ($setting->key === 'idle_lock_policy') {
                        $lockPolicy = (string) $setting->value;
                        $posSettings['idle_lock_policy'] = in_array($lockPolicy, PosIdleLockPolicyEnum::values(), true)
                            ? $lockPolicy
                            : PosIdleLockPolicyEnum::Off->value;
                    } elseif ($setting->key === 'idle_lock_timeout_minutes') {
                        $posSettings['idle_lock_timeout_minutes'] = max(1, min(120, (int) $setting->value));
                    } elseif ($setting->key === 'require_explicit_payment_method') {
                        $posSettings['require_explicit_payment_method'] = filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
                    }
                } elseif ($setting->category === 'financial') {
                    if ($setting->key === 'tax') {
                        $taxSettings['financial_tax'] = (float) $setting->value;
                    } elseif ($setting->key === 'service_fee') {
                        $taxSettings['financial_service_fee'] = (float) $setting->value;
                    } elseif ($setting->key === 'tax_included_in_price') {
                        $taxSettings['tax_included_in_price'] = filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
                    } elseif ($setting->key === 'rounding_enabled') {
                        $taxSettings['rounding_enabled'] = filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
                    } elseif ($setting->key === 'rounding_mode') {
                        $taxSettings['rounding_mode'] = (string) ($setting->value ?? 'nearest');
                    }
                } elseif ($setting->category === 'receipt') {
                    if ($setting->key === 'layout_config') {
                        $receiptSetting = $setting->value;
                    }
                }
            }
        }

        $requestedTab = $request->query('tab');
        $initialTab = 'pos';
        if ($requestedTab && in_array($requestedTab, ['pos', 'tax', 'receipt', 'invoices', 'cash_flow'], true)) {
            $initialTab = $requestedTab;
        } elseif (! $user->can(PermissionEnum::SETTING_SALES->value)) {
            if ($user->can(PermissionEnum::SETTING_TAX->value)) {
                $initialTab = 'tax';
            } elseif ($user->can(PermissionEnum::SETTING_RECEIPT->value)) {
                $initialTab = 'receipt';
            }
        }

        return Inertia::render('Settings/Sales/Index', [
            'outlets' => $outlets,
            'selectedOutlet' => $targetOutlet,
            'salesInvoiceSettings' => $salesInvoiceSettings,
            'cashFlowSettings' => $cashFlowSettings,
            'posSettings' => $posSettings,
            'taxSettings' => $taxSettings,
            'receiptSetting' => $receiptSetting,
            'business' => $request->user()->business,
            'initialTab' => $initialTab,
        ]);
    }

    public function update(UpdateSalesSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $outletId = $validated['outlet_id'];

        $outlet = Outlet::with('business')
            ->where('business_id', $request->user()->business_id)
            ->findOrFail($outletId);

        $settingsArray = [];

        // 1. POS settings
        if (array_key_exists('enable_supervisor_pin', $validated)) {
            $isSupervisorPin = (bool) $validated['enable_supervisor_pin'];
            if ($isSupervisorPin && ! $outlet->business?->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)) {
                abort(403, 'Fitur PIN Supervisor memerlukan paket langganan yang mendukung Otorisasi Ganda.');
            }
            $settingsArray[] = ['category' => 'pos', 'key' => 'enable_supervisor_pin', 'value' => $isSupervisorPin];
        }

        if (array_key_exists('pos_order_types', $validated)) {
            $settingsArray[] = ['category' => 'pos', 'key' => 'pos_order_types', 'value' => array_values($validated['pos_order_types'])];
        }

        if (array_key_exists('retained_cash_policy', $validated)) {
            $settingsArray[] = ['category' => 'pos', 'key' => 'retained_cash_policy', 'value' => $validated['retained_cash_policy']];
        }

        if (array_key_exists('default_retained_cash_amount', $validated)) {
            $settingsArray[] = ['category' => 'pos', 'key' => 'default_retained_cash_amount', 'value' => max(0.0, (float) $validated['default_retained_cash_amount'])];
        }

        if (array_key_exists('blind_close_shift', $validated)) {
            $settingsArray[] = ['category' => 'pos', 'key' => 'blind_close_shift', 'value' => (bool) $validated['blind_close_shift']];
        }

        if (array_key_exists('pos_discount_mode', $validated)) {
            $settingsArray[] = ['category' => 'pos', 'key' => 'pos_discount_mode', 'value' => $validated['pos_discount_mode']];
        }

        if (array_key_exists('shift_mode', $validated)) {
            $settingsArray[] = ['category' => 'pos', 'key' => 'shift_mode', 'value' => $validated['shift_mode']];
        }

        if (array_key_exists('idle_lock_policy', $validated)) {
            $settingsArray[] = ['category' => 'pos', 'key' => 'idle_lock_policy', 'value' => $validated['idle_lock_policy']];
        }

        if (array_key_exists('idle_lock_timeout_minutes', $validated)) {
            $settingsArray[] = [
                'category' => 'pos',
                'key' => 'idle_lock_timeout_minutes',
                'value' => max(1, min(120, (int) $validated['idle_lock_timeout_minutes'])),
            ];
        }

        if (array_key_exists('require_explicit_payment_method', $validated)) {
            $settingsArray[] = [
                'category' => 'pos',
                'key' => 'require_explicit_payment_method',
                'value' => (bool) $validated['require_explicit_payment_method'],
            ];
        }

        if (
            array_key_exists('enable_split_payment', $validated)
            || array_key_exists('enable_split_bill', $validated)
            || array_key_exists('max_split_payments', $validated)
        ) {
            $hasSplitFeature = (bool) $outlet->business?->hasFeature(FeatureEnum::SPLIT_PAYMENT);
            $wantsEnableSplit = (bool) ($validated['enable_split_payment'] ?? false);
            $wantsEnableSplitBill = (bool) ($validated['enable_split_bill'] ?? false);

            if (($wantsEnableSplit || $wantsEnableSplitBill) && ! $hasSplitFeature) {
                abort(403, 'Fitur Pembayaran Split memerlukan paket langganan yang mendukung Split & Multi Pembayaran.');
            }

            if (array_key_exists('enable_split_payment', $validated)) {
                $settingsArray[] = [
                    'category' => 'pos',
                    'key' => 'enable_split_payment',
                    'value' => $hasSplitFeature && (bool) $validated['enable_split_payment'],
                ];
            }

            if (array_key_exists('enable_split_bill', $validated)) {
                $settingsArray[] = [
                    'category' => 'pos',
                    'key' => 'enable_split_bill',
                    'value' => $hasSplitFeature && (bool) $validated['enable_split_bill'],
                ];
            }

            if (array_key_exists('max_split_payments', $validated)) {
                $rawMax = $validated['max_split_payments'];
                $normalizedMax = ($rawMax === null || $rawMax === '')
                    ? null
                    : max(2, min(10, (int) $rawMax));
                $settingsArray[] = [
                    'category' => 'pos',
                    'key' => 'max_split_payments',
                    'value' => $normalizedMax,
                ];
            }
        }

        // 2. Sales Invoice settings (Feature Gated: SALES_INVOICE)
        if (isset($validated['sales_invoice']) && is_array($validated['sales_invoice'])) {
            if (! $outlet->business?->hasFeature(FeatureEnum::SALES_INVOICE)) {
                abort(403, 'Fitur Faktur Penjualan tidak aktif pada paket atau personalisasi fitur bisnis ini.');
            }

            foreach ($validated['sales_invoice'] as $key => $val) {
                if ($key === 'allow_negative_stock') {
                    continue;
                }

                if ($key === 'invoice_prefix') {
                    $val = strtoupper(trim((string) ($val ?: 'INV')));
                } elseif (in_array($key, ['require_customer', 'allow_custom_price', 'allow_below_cogs_with_approval', 'auto_apply_outlet_tax', 'require_approval', 'show_signature_block', 'enable_delivery_note'], true)) {
                    $val = (bool) $val;
                } elseif ($key === 'default_due_days') {
                    $val = max(0, (int) $val);
                } elseif ($key === 'approval_threshold_amount') {
                    $val = max(0.0, (float) $val);
                }

                $settingsArray[] = [
                    'category' => 'sales_invoice',
                    'key' => $key,
                    'value' => $val,
                ];
            }
        }

        // 3. Cash Flow settings (Feature Gated: CASH_FLOW)
        if (isset($validated['cash_flow']) && is_array($validated['cash_flow'])) {
            if (! $outlet->business?->hasFeature(FeatureEnum::CASH_FLOW)) {
                abort(403, 'Fitur Kas & Arus Kas tidak aktif pada paket atau personalisasi fitur bisnis ini.');
            }

            foreach ($validated['cash_flow'] as $key => $val) {
                if ($key === 'cash_flow_prefix') {
                    $val = strtoupper(trim((string) ($val ?: 'KAS')));
                } elseif (in_array($key, ['sync_shift_cash_logs', 'sync_shift_deposits', 'allow_link_to_active_shift', 'require_attachment', 'require_approval'], true)) {
                    $val = (bool) $val;
                } elseif (in_array($key, ['attachment_threshold_amount', 'approval_threshold_amount'], true)) {
                    $val = max(0.0, (float) $val);
                }

                $settingsArray[] = [
                    'category' => 'cash_flow',
                    'key' => $key,
                    'value' => $val,
                ];
            }
        }

        if (! empty($settingsArray)) {
            $this->settingService->upsertSettings($outlet, $settingsArray, $request->user());
            SalesInvoiceSettingResolver::clearCache($outlet->id);
            CashFlowSettingResolver::clearCache($outlet->id);
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }
}
