<?php

namespace App\Http\Controllers\App\Reports;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Reports\ExportReportRequest;
use App\Http\Requests\App\Reports\GetStockReportRequest;
use App\Jobs\Reports\ExportStockReportJob;
use App\Jobs\Reports\Pdf\ExportStockReportPdfJob;
use App\Models\User;
use App\Services\App\Reports\ReportOutletResolver;
use App\Services\App\Reports\StockAssetReportService;
use App\Services\App\Settings\ReportVisibilityService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class StockAssetReportController extends Controller
{
    public function index(GetStockReportRequest $request, StockAssetReportService $service, ReportVisibilityService $visibilityService): Response
    {
        /** @var User $user */
        $user = $request->user();
        $businessId = (string) $user->business_id;

        $range = DatePresetEnum::resolveRange(
            $request->input('period'),
            $request->input('start_date'),
            $request->input('end_date')
        );

        $outletIds = ReportOutletResolver::resolve($user, $request->input('outlet'));
        $startDate = Carbon::parse($range['start_date'])->startOfDay();
        $endDate = Carbon::parse($range['end_date'])->endOfDay();

        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $validated = $request->validated();
        [$sort, , $direction] = $service->resolveSort(
            $validated['sort'] ?? null,
            $validated['direction'] ?? null,
            $canViewCost
        );

        $showSummary = $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_STOCKS_SUMMARY);
        $isHiddenFromMenu = ! $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_STOCKS);

        $data = $service->getReport(
            $businessId,
            $outletIds,
            $startDate,
            $endDate,
            [
                ...$validated,
                'include_summary' => $showSummary,
            ],
            $canViewCost
        );

        return Inertia::render('Reports/Stocks/Index', [
            'filters' => [
                'period' => $range['preset'],
                'start_date' => $range['start_date'],
                'end_date' => $range['end_date'],
                'outlet' => $request->input('outlet', ''),
                'search' => $request->input('search', ''),
                'sort' => $sort,
                'direction' => $direction,
            ],
            'canViewCost' => $canViewCost,
            'showSummary' => $showSummary,
            'isHiddenFromMenu' => $isHiddenFromMenu,
            'summary' => $data['summary'],
            'stocks' => $data['items'],
        ]);
    }

    public function exportPdf(ExportReportRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $range = DatePresetEnum::resolveRange(
            $request->input('period'),
            $request->input('start_date'),
            $request->input('end_date')
        );

        $outletIds = ReportOutletResolver::resolve($user, $request->input('outlet'));
        $startDate = Carbon::parse($range['start_date'])->startOfDay();
        $endDate = Carbon::parse($range['end_date'])->endOfDay();

        ExportStockReportPdfJob::dispatch($user, $outletIds, $startDate, $endDate);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EXPORT_PROCESSING
        );
    }

    public function exportCsv(ExportReportRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $range = DatePresetEnum::resolveRange(
            $request->input('period'),
            $request->input('start_date'),
            $request->input('end_date')
        );

        $outletIds = ReportOutletResolver::resolve($user, $request->input('outlet'));
        $startDate = Carbon::parse($range['start_date'])->startOfDay();
        $endDate = Carbon::parse($range['end_date'])->endOfDay();

        ExportStockReportJob::dispatch($user, $outletIds, $startDate, $endDate);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EXPORT_PROCESSING
        );
    }
}
