<?php

namespace App\Http\Controllers\App\Settings;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Helpers\SummaryUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Settings\UpdateInventoryConversionSettingRequest;
use App\Http\Requests\App\Settings\UpdateInventoryOpnameSettingRequest;
use App\Http\Requests\App\Settings\UpdateInventorySodSettingRequest;
use App\Http\Requests\App\Settings\UpdateInventoryStockSettingRequest;
use App\Http\Requests\App\Settings\UpdateInventoryTransferSettingRequest;
use App\Models\Business;
use App\Services\App\Inventory\InventorySodService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class InventorySettingController extends Controller
{
    public function __construct(
        protected InventorySodService $sodService,
        protected ActivityLoggerInterface $auditLogger
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize(PermissionEnum::BUSINESS_VIEW->value);

        /** @var Business */
        $business = Auth::user()->business;

        $activeOutletsCount = $business->outlets()->where('is_active', true)->count();
        $outlets = $business->outlets()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'opening_balance_locked_at', 'opening_balance_lock_reason']);

        return Inertia::render('Settings/Inventory/Index', [
            'stockSettings' => $business->getInventoryStockSettings(),
            'sodSettings' => $business->getInventorySodSettings(),
            'conversionSettings' => $business->getInventoryConversionSettings(),
            'transferSettings' => $business->getInventoryTransferSettings(),
            'opnameSettings' => $business->getInventoryOpnameSettings(),
            'activeOutletsCount' => $activeOutletsCount,
            'outlets' => $outlets,
        ]);
    }

    public function updateStock(UpdateInventoryStockSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        /** @var Business $business */
        $business = Auth::user()->business;

        $settings = $business->settings ?? [];
        $oldStock = $settings['inventory'] ?? [];

        $settings['inventory'] = [
            ...$oldStock,
            'allow_negative_stock' => (bool) $validated['allow_negative_stock'],
        ];

        $business->settings = $settings;
        $business->save();

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'inventory_settings.stock_updated',
            description: 'Memperbarui kebijakan stok negatif (minus) persediaan',
            subject: $business,
            causer: $request->user(),
            businessId: $business->id,
            properties: [
                'old' => $oldStock,
                'new' => $settings['inventory'],
            ]
        );

        SummaryUser::cacheDelete($request->user()->id);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function updateSod(UpdateInventorySodSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        /** @var Business */
        $business = Auth::user()->business;

        $hasDoubleAuth = $business->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)
            || in_array(FeatureEnum::DOUBLE_AUTHORIZATION, $business->getAvailablePlanFeatures(), true);

        if (! empty($validated['enabled']) && ! $hasDoubleAuth) {
            abort(403, 'Fitur Pemisahan Tugas (SoD) memerlukan paket langganan yang mendukung Otorisasi Ganda.');
        }

        $settings = $business->settings ?? [];
        $oldSod = $settings['inventory_sod'] ?? [];

        $settings['inventory_sod'] = [
            'enabled' => (bool) $validated['enabled'],
            'allow_owner_bypass' => array_key_exists('allow_owner_bypass', $validated)
                ? (bool) $validated['allow_owner_bypass']
                : (bool) ($oldSod['allow_owner_bypass'] ?? true),
            'allow_non_owner_rejected_edit' => array_key_exists('allow_non_owner_rejected_edit', $validated)
                ? (bool) $validated['allow_non_owner_rejected_edit']
                : (bool) ($oldSod['allow_non_owner_rejected_edit'] ?? false),
            'allow_non_owner_rejected_delete' => array_key_exists('allow_non_owner_rejected_delete', $validated)
                ? (bool) $validated['allow_non_owner_rejected_delete']
                : (bool) ($oldSod['allow_non_owner_rejected_delete'] ?? false),
            'rules' => array_key_exists('rules', $validated)
                ? ($validated['rules'] ?? [])
                : ($oldSod['rules'] ?? []),
        ];

        $business->settings = $settings;
        $business->save();

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'inventory_settings.sod_updated',
            description: 'Memperbarui konfigurasi pemisahan tugas (SoD) persediaan',
            subject: $business,
            causer: $request->user(),
            businessId: $business->id,
            properties: [
                'old' => $oldSod,
                'new' => $settings['inventory_sod'],
            ]
        );

        SummaryUser::cacheDelete($request->user()->id);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function updateConversion(UpdateInventoryConversionSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        /** @var Business */
        $business = Auth::user()->business;

        $hasTransferFeature = $business->hasFeature(FeatureEnum::STOCK_TRANSFERS)
            || in_array(FeatureEnum::STOCK_TRANSFERS, $business->getAvailablePlanFeatures(), true);

        if (! empty($validated['allow_cross_outlet']) && ! $hasTransferFeature) {
            abort(403, 'Konversi stok lintas outlet memerlukan paket langganan yang mendukung Transfer Stok Antar Outlet.');
        }

        $settings = $business->settings ?? [];
        $oldConversion = $settings['inventory_conversion'] ?? [];

        $allowCrossOutlet = $hasTransferFeature && (bool) ($validated['allow_cross_outlet'] ?? false);

        $settings['inventory_conversion'] = [
            'workflow_mode' => $validated['workflow_mode'],
            'allow_cross_outlet' => $allowCrossOutlet,
            'show_hpp' => array_key_exists('show_hpp', $validated)
                ? (bool) $validated['show_hpp']
                : ($oldConversion['show_hpp'] ?? true),
            'allow_stock_request' => $allowCrossOutlet && (array_key_exists('allow_stock_request', $validated)
                ? (bool) $validated['allow_stock_request']
                : (bool) ($oldConversion['allow_stock_request'] ?? false)),
            'allow_partial_fulfillment' => $allowCrossOutlet && (array_key_exists('allow_partial_fulfillment', $validated)
                ? (bool) $validated['allow_partial_fulfillment']
                : (bool) ($oldConversion['allow_partial_fulfillment'] ?? false)),
        ];

        $business->settings = $settings;
        $business->save();

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'inventory_settings.conversion_updated',
            description: 'Memperbarui konfigurasi alur konversi stok',
            subject: $business,
            causer: $request->user(),
            businessId: $business->id,
            properties: [
                'old' => $oldConversion,
                'new' => $settings['inventory_conversion'],
            ]
        );

        SummaryUser::cacheDelete($request->user()->id);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function updateTransfer(UpdateInventoryTransferSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        /** @var Business */
        $business = Auth::user()->business;

        $hasTransferFeature = $business->hasFeature(FeatureEnum::STOCK_TRANSFERS)
            || in_array(FeatureEnum::STOCK_TRANSFERS, $business->getAvailablePlanFeatures(), true);

        if (! $hasTransferFeature) {
            abort(403, 'Fitur Mutasi Stok Antar Outlet tidak tersedia pada paket langganan Anda.');
        }

        $settings = $business->settings ?? [];
        $oldTransfer = $settings['inventory_transfer'] ?? [];

        $settings['inventory_transfer'] = [
            'transfer_mode' => $validated['transfer_mode'],
            'show_hpp' => array_key_exists('show_hpp', $validated)
                ? (bool) $validated['show_hpp']
                : ($oldTransfer['show_hpp'] ?? true),
            'allow_stock_request' => array_key_exists('allow_stock_request', $validated)
                ? (bool) $validated['allow_stock_request']
                : (bool) ($oldTransfer['allow_stock_request'] ?? false),
            'allow_partial_fulfillment' => array_key_exists('allow_partial_fulfillment', $validated)
                ? (bool) $validated['allow_partial_fulfillment']
                : (bool) ($oldTransfer['allow_partial_fulfillment'] ?? false),
        ];

        $business->settings = $settings;
        $business->save();

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'inventory_settings.transfer_updated',
            description: 'Memperbarui konfigurasi metode & visibilitas HPP mutasi stok',
            subject: $business,
            causer: $request->user(),
            businessId: $business->id,
            properties: [
                'old' => $oldTransfer,
                'new' => $settings['inventory_transfer'],
            ]
        );

        SummaryUser::cacheDelete($request->user()->id);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function updateOpname(UpdateInventoryOpnameSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        /** @var Business */
        $business = Auth::user()->business;

        $hasOpnameFeature = $business->hasFeature(FeatureEnum::STOCK_OPNAME)
            || in_array(FeatureEnum::STOCK_OPNAME, $business->getAvailablePlanFeatures(), true);

        if (! $hasOpnameFeature) {
            abort(403, 'Fitur Stok Opname tidak tersedia pada paket langganan Anda.');
        }

        $settings = $business->settings ?? [];
        $oldOpname = $settings['inventory_opname'] ?? [];

        $settings['inventory_opname'] = [
            'mode' => $validated['mode'],
            'default_blind_count' => array_key_exists('default_blind_count', $validated)
                ? (bool) $validated['default_blind_count']
                : (bool) ($oldOpname['default_blind_count'] ?? false),
            'default_auto_freeze' => array_key_exists('default_auto_freeze', $validated)
                ? (bool) $validated['default_auto_freeze']
                : (bool) ($oldOpname['default_auto_freeze'] ?? false),
            'show_hpp' => array_key_exists('show_hpp', $validated)
                ? (bool) $validated['show_hpp']
                : (bool) ($oldOpname['show_hpp'] ?? true),
        ];

        $business->settings = $settings;
        $business->save();

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'inventory_settings.opname_updated',
            description: 'Memperbarui konfigurasi alur & visibilitas HPP stok opname',
            subject: $business,
            causer: $request->user(),
            businessId: $business->id,
            properties: [
                'old' => $oldOpname,
                'new' => $settings['inventory_opname'],
            ]
        );

        SummaryUser::cacheDelete($request->user()->id);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }
}
