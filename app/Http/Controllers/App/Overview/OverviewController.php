<?php

namespace App\Http\Controllers\App\Overview;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Helpers\SummaryUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Overview\GetOverviewRequest;
use App\Models\Business;
use App\Models\User;
use App\Services\App\Reports\DashboardService;
use App\Services\App\Reports\ReportOutletResolver;
use App\Services\App\Settings\ReportVisibilityService;
use Inertia\Inertia;
use Inertia\Response;

class OverviewController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService,
        protected ReportVisibilityService $visibilityService
    ) {}

    /**
     * Handle the incoming request for Dashboard Overview.
     */
    public function __invoke(GetOverviewRequest $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $businessId = (string) $user->business_id;

        $filters = $request->validated();
        $accessibleOutletIds = ReportOutletResolver::resolve($user, $request->input('outlet'));
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $capabilities = $this->resolveUserCapabilities($user, $canViewCost);
        $visibility = $this->visibilityService->resolveOverviewMap($user);

        $dashboardData = $this->dashboardService->getDashboardData(
            $businessId,
            $filters,
            $accessibleOutletIds,
            $canViewCost,
            true,
            $capabilities,
            $visibility
        );

        return Inertia::render('Overview/Index', $dashboardData);
    }

    /**
     * Resolve RBAC + SaaS feature capabilities for dashboard sections via cached summary/business.
     *
     * @return array<string, bool>
     */
    private function resolveUserCapabilities(User $user, bool $canViewCost): array
    {
        $summary = SummaryUser::make($user)->cached();
        $userFeatures = (is_array($summary) && array_key_exists('features', $summary))
            ? $summary['features']
            : null;

        $business = null;
        if ($userFeatures === null && $user->business_id) {
            $business = $user->relationLoaded('business')
                ? $user->business
                : Business::findCached($user->business_id);
        }

        $hasFeature = static function (FeatureEnum $feature) use ($userFeatures, $business): bool {
            if ($userFeatures !== null) {
                return in_array($feature, $userFeatures, true)
                    || in_array($feature->value, $userFeatures, true);
            }

            return $business?->hasFeature($feature) ?? false;
        };

        $hasInventory = $hasFeature(FeatureEnum::INVENTORY_MANAGEMENT);

        return [
            'view_cost' => $canViewCost,
            'report_sales' => $hasFeature(FeatureEnum::REPORT_SALES) && $user->can(PermissionEnum::REPORT_SALES->value),
            'report_product' => $hasFeature(FeatureEnum::REPORT_PRODUCT) && $user->can(PermissionEnum::REPORT_PRODUCT->value),
            'pos' => $hasFeature(FeatureEnum::POS) && $user->can(PermissionEnum::TRANSACTION_VIEW->value),
            'sales_invoice' => $hasFeature(FeatureEnum::SALES_INVOICE) && $user->can(PermissionEnum::SALES_INVOICE_VIEW->value),
            'cash_flow' => $hasFeature(FeatureEnum::CASH_FLOW) && $user->can(PermissionEnum::CASH_FLOW_VIEW->value),
            'shift' => $hasFeature(FeatureEnum::SHIFT_CASHIER) && $user->can(PermissionEnum::TRANSACTION_VIEW->value),
            'inventory' => $hasInventory && $user->can(PermissionEnum::INVENTORY_VIEW->value),
            'purchase_order' => $hasInventory && $hasFeature(FeatureEnum::PURCHASE_ORDER) && $user->can(PermissionEnum::PURCHASE_VIEW->value),
            'stock_opname' => $hasInventory && $hasFeature(FeatureEnum::STOCK_OPNAME) && $user->can(PermissionEnum::INVENTORY_OPNAME_VIEW->value),
            'stock_adjustment' => $hasInventory && $hasFeature(FeatureEnum::STOCK_ADJUSTMENTS) && $user->can(PermissionEnum::INVENTORY_ADJUST_VIEW->value),
            'stock_transfer' => $hasInventory && $hasFeature(FeatureEnum::STOCK_TRANSFERS) && $user->can(PermissionEnum::INVENTORY_TRANSFER_VIEW->value),
            'stock_conversion' => $hasInventory && $hasFeature(FeatureEnum::STOCK_CONVERSIONS) && $user->can(PermissionEnum::INVENTORY_CONVERSION_VIEW->value),
            'multi_outlet' => $hasFeature(FeatureEnum::MULTI_OUTLET),
        ];
    }
}
