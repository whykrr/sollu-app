<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Reports;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\DatePresetEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Reports\ExportProfitLossReportRequest;
use App\Http\Requests\App\Reports\GetProfitLossReportRequest;
use App\Jobs\Reports\ExportProfitLossReportJob;
use App\Jobs\Reports\Pdf\ExportProfitLossReportPdfJob;
use App\Models\User;
use App\Services\App\Reports\ProfitLossReportService;
use App\Services\App\Reports\ReportOutletResolver;
use App\Services\App\Settings\ReportVisibilityService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ProfitLossReportController extends Controller
{
    public function index(GetProfitLossReportRequest $request, ProfitLossReportService $service, ReportVisibilityService $visibilityService): Response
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

        $validated = $request->validated();
        $tab = $service->resolveTab($validated['tab'] ?? null);
        $channel = $service->resolveChannel($validated['channel'] ?? null);
        $includeCashFlow = $service->resolveIncludeCashFlow($validated['include_cash_flow'] ?? true);

        [$sort, , $direction] = $service->resolveSort(
            $tab,
            $validated['sort'] ?? null,
            $validated['direction'] ?? null
        );

        $showSummary = $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_PROFIT_LOSS_SUMMARY);
        $isHiddenFromMenu = ! $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_PROFIT_LOSS);

        $data = $service->getReport(
            $businessId,
            $outletIds,
            $startDate,
            $endDate,
            [
                ...$validated,
                'tab' => $tab,
                'channel' => $channel,
                'include_cash_flow' => $includeCashFlow,
                'include_summary' => $showSummary,
            ]
        );

        return Inertia::render('Reports/ProfitLoss/Index', [
            'filters' => [
                'period' => $range['preset'],
                'start_date' => $range['start_date'],
                'end_date' => $range['end_date'],
                'outlet' => $request->input('outlet', ''),
                'channel' => $channel,
                'include_cash_flow' => $includeCashFlow,
                'tab' => $tab,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'showSummary' => $showSummary,
            'isHiddenFromMenu' => $isHiddenFromMenu,
            'periodInfo' => $data['period_info'],
            'summary' => $data['summary'],
            'statement' => $data['statement'],
            'dailyBreakdown' => $data['daily_breakdown'],
            'categoryBreakdown' => $data['category_breakdown'],
        ]);
    }

    public function exportPdf(ExportProfitLossReportRequest $request, ProfitLossReportService $service): RedirectResponse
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
        $channel = $service->resolveChannel($request->input('channel'));
        $includeCashFlow = $service->resolveIncludeCashFlow($request->input('include_cash_flow', true));

        ExportProfitLossReportPdfJob::dispatch(
            $user,
            $outletIds,
            $startDate,
            $endDate,
            $channel,
            $includeCashFlow
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EXPORT_PROCESSING
        );
    }

    public function exportCsv(ExportProfitLossReportRequest $request, ProfitLossReportService $service): RedirectResponse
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
        $channel = $service->resolveChannel($request->input('channel'));
        $includeCashFlow = $service->resolveIncludeCashFlow($request->input('include_cash_flow', true));

        ExportProfitLossReportJob::dispatch(
            $user,
            $outletIds,
            $startDate,
            $endDate,
            $channel,
            $includeCashFlow
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EXPORT_PROCESSING
        );
    }
}
