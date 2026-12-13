<?php

declare(strict_types=1);

namespace App\Jobs\Reports\Pdf;

use App\Enums\SalesChannelEnum;
use App\Models\User;
use App\Notifications\DocumentExportCompleted;
use App\Services\App\Reports\ProfitLossReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class ExportProfitLossReportPdfJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected string $userId;

    protected ?User $user = null;

    /**
     * @param  array<string>  $outletIds
     */
    public function __construct(
        User $user,
        public array $outletIds,
        public Carbon $startDate,
        public Carbon $endDate,
        public string $channel = '',
        public bool $includeCashFlow = true
    ) {
        $this->userId = (string) $user->id;
        $this->outletIds = array_values(array_filter($this->outletIds));
        $this->onQueue('exports');
    }

    public function handle(ProfitLossReportService $service): void
    {
        $this->user = User::find($this->userId);

        if (! $this->user) {
            return;
        }

        Storage::disk('public')->makeDirectory('exports');

        $dataset = $service->getExportDataset(
            (string) $this->user->business_id,
            $this->outletIds,
            $this->startDate,
            $this->endDate,
            [
                'channel' => $this->channel,
                'include_cash_flow' => $this->includeCashFlow,
            ]
        );

        $channelLabel = match ($this->channel) {
            SalesChannelEnum::POS->value => 'Kasir POS',
            SalesChannelEnum::Wholesale->value => 'Faktur Penjualan (Wholesale)',
            default => 'Semua Channel',
        };

        $fileName = 'profit_loss_report_'.time().'.pdf';

        $pdf = Pdf::loadView('pdf.reports.profit_loss', [
            'data' => $dataset,
            'business' => $this->user->business,
            'outlet' => $this->user->activeOutlet,
            'start_date' => $this->startDate->translatedFormat('d M Y'),
            'end_date' => $this->endDate->translatedFormat('d M Y'),
            'channel_label' => $channelLabel,
            'include_cash_flow' => $this->includeCashFlow,
        ])->setPaper('a4', 'portrait');

        Storage::disk('public')->put('exports/'.$fileName, $pdf->output());

        $this->user->notify(new DocumentExportCompleted(
            'Laporan Laba Rugi',
            $fileName,
            route('exports.download', ['file' => $fileName]),
            now()->addDays(1)
        ));
    }
}
