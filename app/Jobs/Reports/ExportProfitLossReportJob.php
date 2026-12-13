<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Enums\SalesChannelEnum;
use App\Models\User;
use App\Notifications\ExcelExportCompleted;
use App\Services\App\Reports\ProfitLossReportService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Facades\Excel;

class ExportProfitLossReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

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
        $this->user = $user;
        $this->userId = (string) $user->id;
        $this->outletIds = array_values(array_filter($this->outletIds));
        $this->onQueue('exports');
    }

    public function handle(ProfitLossReportService $service): void
    {
        DB::disableQueryLog();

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

        $statementRows = $this->buildStatementExportRows($dataset);
        $dailyRows = $this->buildDailyExportRows($dataset['daily_breakdown'] ?? []);
        $categoryRows = $this->buildCategoryExportRows($dataset['category_breakdown'] ?? []);

        $export = new class($statementRows, $dailyRows, $categoryRows) implements WithMultipleSheets
        {
            /**
             * @param  array<int, array<int, mixed>>  $statementRows
             * @param  array<int, array<int, mixed>>  $dailyRows
             * @param  array<int, array<int, mixed>>  $categoryRows
             */
            public function __construct(
                private readonly array $statementRows,
                private readonly array $dailyRows,
                private readonly array $categoryRows,
            ) {}

            public function sheets(): array
            {
                return [
                    $this->makeSheet('Laporan Laba Rugi', [
                        'Seksi',
                        'Pos Akun / Keterangan',
                        'Periode Ini (Rp)',
                        '% Pendapatan',
                        'Periode Sebelumnya (Rp)',
                        'Selisih (Rp)',
                        'Selisih (%)',
                    ], $this->statementRows),
                    $this->makeSheet('Tren Harian', [
                        'Tanggal',
                        'Penjualan Bersih (Rp)',
                        'Total Pendapatan Usaha (Rp)',
                        'HPP (Rp)',
                        'Laba Kotor (Rp)',
                        'Margin Kotor (%)',
                        'Beban Operasional (Rp)',
                        'Pendapatan Lain-lain (Rp)',
                        'Laba Bersih (Rp)',
                        'Margin Bersih (%)',
                    ], $this->dailyRows),
                    $this->makeSheet('Kategori Produk', [
                        'Kategori Produk',
                        'Qty Terjual',
                        'Penjualan Produk (Rp)',
                        'HPP (Rp)',
                        'Laba Kotor (Rp)',
                        'Margin Kotor (%)',
                    ], $this->categoryRows),
                ];
            }

            /**
             * @param  array<int, string>  $headings
             * @param  array<int, array<int, mixed>>  $rows
             */
            private function makeSheet(string $title, array $headings, array $rows): object
            {
                return new class($title, $headings, $rows) implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
                {
                    /**
                     * @param  array<int, string>  $headings
                     * @param  array<int, array<int, mixed>>  $rows
                     */
                    public function __construct(
                        private readonly string $title,
                        private readonly array $headings,
                        private readonly array $rows,
                    ) {}

                    public function title(): string
                    {
                        return $this->title;
                    }

                    public function headings(): array
                    {
                        return $this->headings;
                    }

                    public function array(): array
                    {
                        return $this->rows;
                    }
                };
            }
        };

        $fileName = 'profit_loss_export_'.time().'.xlsx';
        $filePath = 'exports/'.$fileName;

        Excel::store($export, $filePath, 'public', \Maatwebsite\Excel\Excel::XLSX);
        gc_collect_cycles();

        $this->user->notify(new ExcelExportCompleted(
            'Laporan Laba Rugi',
            $fileName,
            route('exports.download', ['file' => $fileName]),
            now()->addDays(1)
        ));
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @return array<int, array<int, mixed>>
     */
    private function buildStatementExportRows(array $dataset): array
    {
        $periodInfo = $dataset['period_info'] ?? [];
        $channelLabel = match ($this->channel) {
            SalesChannelEnum::POS->value => 'Kasir POS',
            SalesChannelEnum::Wholesale->value => 'Faktur Penjualan (Wholesale)',
            default => 'Semua Channel',
        };

        $rows = [
            ['Info Laporan', 'Periode Aktif', ($periodInfo['current_start'] ?? '-').' s/d '.($periodInfo['current_end'] ?? '-'), '', '', '', ''],
            ['Info Laporan', 'Periode Pembanding', ($periodInfo['previous_start'] ?? '-').' s/d '.($periodInfo['previous_end'] ?? '-'), '', '', '', ''],
            ['Info Laporan', 'Filter Channel', $channelLabel, '', '', '', ''],
            ['Info Laporan', 'Sertakan Arus Kas (OPEX & Lain-lain)', $this->includeCashFlow ? 'Ya' : 'Tidak', '', '', '', ''],
            ['', '', '', '', '', '', ''],
        ];

        foreach ($dataset['statement'] ?? [] as $section) {
            $sectionTitle = (string) ($section['title'] ?? '');
            foreach ($section['rows'] ?? [] as $row) {
                $prefix = match ($row['row_type'] ?? 'item') {
                    'deduction' => '(-) ',
                    'addition' => '(+) ',
                    default => '',
                };

                $rows[] = [
                    $sectionTitle,
                    $prefix.(string) ($row['label'] ?? ''),
                    (float) ($row['current'] ?? 0),
                    (float) ($row['common_size_pct'] ?? 0),
                    (float) ($row['previous'] ?? 0),
                    (float) ($row['variance_amount'] ?? 0),
                    $row['variance_pct'] !== null ? (float) $row['variance_pct'] : '-',
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $dailyRows
     * @return array<int, array<int, mixed>>
     */
    private function buildDailyExportRows(array $dailyRows): array
    {
        return array_map(fn (array $row): array => [
            (string) ($row['date'] ?? ''),
            (float) ($row['net_sales'] ?? 0),
            (float) ($row['total_operating_revenue'] ?? 0),
            (float) ($row['cogs_amount'] ?? 0),
            (float) ($row['gross_profit'] ?? 0),
            (float) ($row['gross_profit_margin_pct'] ?? 0),
            (float) ($row['operating_expenses'] ?? 0),
            (float) ($row['other_income'] ?? 0),
            (float) ($row['net_profit'] ?? 0),
            (float) ($row['net_profit_margin_pct'] ?? 0),
        ], $dailyRows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $categoryRows
     * @return array<int, array<int, mixed>>
     */
    private function buildCategoryExportRows(array $categoryRows): array
    {
        return array_map(fn (array $row): array => [
            (string) ($row['category_name'] ?? '-'),
            (float) ($row['total_qty'] ?? 0),
            (float) ($row['total_sales'] ?? 0),
            (float) ($row['total_cogs'] ?? 0),
            (float) ($row['gross_profit'] ?? 0),
            (float) ($row['gross_profit_margin_pct'] ?? 0),
        ], $categoryRows);
    }
}
