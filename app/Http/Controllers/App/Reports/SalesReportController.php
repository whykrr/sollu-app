<?php

namespace App\Http\Controllers\App\Reports;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\DatePresetEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Reports\ExportReportRequest;
use App\Http\Requests\App\Reports\GetSalesReportRequest;
use App\Jobs\Reports\ExportSalesReportJob;
use App\Jobs\Reports\Pdf\ExportSalesReportPdfJob;
use App\Models\User;
use App\Services\App\Reports\ReportOutletResolver;
use App\Services\App\Reports\SalesReportService;
use App\Services\App\Settings\ReportVisibilityService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class SalesReportController extends Controller
{
    public function index(GetSalesReportRequest $request, SalesReportService $service, ReportVisibilityService $visibilityService): Response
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
        [$sort, , $direction] = $service->resolveSort(
            $tab,
            $validated['sort'] ?? null,
            $validated['direction'] ?? null
        );

        $showSummary = $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_SALES_SUMMARY);
        $isHiddenFromMenu = ! $visibilityService->isVisible($user, ReportVisibilityKeyEnum::REPORTS_SALES);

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

        return Inertia::render('Reports/Sales/Index', [
            'filters' => [
                'period' => $range['preset'],
                'start_date' => $range['start_date'],
                'end_date' => $range['end_date'],
                'outlet' => $request->input('outlet', ''),
                'tab' => $tab,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'showSummary' => $showSummary,
            'isHiddenFromMenu' => $isHiddenFromMenu,
            'summary' => $data['summary'],
            'dailySales' => $data['daily_sales'],
            'paymentMethods' => $data['payment_methods'],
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

        ExportSalesReportPdfJob::dispatch($user, $outletIds, $startDate, $endDate);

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

        ExportSalesReportJob::dispatch($user, $outletIds, $startDate, $endDate);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EXPORT_PROCESSING
        );
    }
}
