<?php

namespace App\Http\Controllers\App\Reports;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\DatePresetEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Reports\ExportReportRequest;
use App\Http\Requests\App\Reports\GetPromotionReportRequest;
use App\Jobs\Reports\ExportPromotionReportJob;
use App\Jobs\Reports\Pdf\ExportPromotionReportPdfJob;
use App\Models\User;
use App\Services\App\Reports\PromotionReportService;
use App\Services\App\Reports\ReportOutletResolver;
use App\Services\App\Settings\ReportVisibilityService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class PromotionReportController extends Controller
{
    public function index(GetPromotionReportRequest $request, PromotionReportService $service, ReportVisibilityService $visibilityService): Response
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
        [$sort, , $direction] = $service->resolveSort(
            $validated['sort'] ?? null,
            $validated['direction'] ?? null
        );

        $showSummary = $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_PROMOTIONS_SUMMARY);
        $isHiddenFromMenu = ! $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_PROMOTIONS);

        $data = $service->getReport(
            $businessId,
            $outletIds,
            $startDate,
            $endDate,
            [
                ...$validated,
                'include_summary' => $showSummary,
            ]
        );

        return Inertia::render('Reports/Promotions/Index', [
            'filters' => [
                'period' => $range['preset'],
                'start_date' => $range['start_date'],
                'end_date' => $range['end_date'],
                'outlet' => $request->input('outlet', ''),
                'search' => $request->input('search', ''),
                'sort' => $sort,
                'direction' => $direction,
            ],
            'showSummary' => $showSummary,
            'isHiddenFromMenu' => $isHiddenFromMenu,
            'summary' => $data['summary'],
            'promotions' => $data['promotions'],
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

        ExportPromotionReportPdfJob::dispatch($user, $outletIds, $startDate, $endDate);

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

        ExportPromotionReportJob::dispatch($user, $outletIds, $startDate, $endDate);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EXPORT_PROCESSING
        );
    }
}
