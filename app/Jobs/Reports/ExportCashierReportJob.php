<?php

namespace App\Jobs\Reports;

use App\Jobs\ImportExport\AbstractExcelExportJob;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ExportCashierReportJob extends AbstractExcelExportJob
{
    public function __construct(
        User $user,
        public array $outletIds,
        public Carbon $startDate,
        public Carbon $endDate
    ) {
        parent::__construct($user);
        $this->outletIds = array_filter($this->outletIds);
    }

    public function getQuery()
    {
        return DB::table('shifts')
            ->join('outlets', 'shifts.outlet_id', '=', 'outlets.id')
            ->join('users', 'shifts.user_id', '=', 'users.id')
            ->where('outlets.business_id', $this->user->business_id)
            ->when(! empty($this->outletIds), function ($query) {
                $query->whereIn('shifts.outlet_id', $this->outletIds);
            })
            ->whereBetween('shifts.created_at', [$this->startDate, $this->endDate])
            ->select(
                'shifts.id',
                'shifts.created_at as opened_at',
                'shifts.closed_at',
                'users.name as cashier_name',
                'shifts.opening_cash as starting_cash',
                'shifts.expected_cash as expected_ending_cash',
                'shifts.closing_cash as actual_ending_cash',
                'shifts.deposited_cash',
                'shifts.retained_cash',
                'shifts.status',
                DB::raw('(COALESCE(shifts.closing_cash, 0) - COALESCE(shifts.expected_cash, 0)) as difference')
            )
            ->orderBy('shifts.created_at', 'desc');
    }

    public function getHeaders(): array
    {
        return [
            'Buka',
            'Tutup',
            'Kasir',
            'Kas Awal',
            'Sistem (Expected)',
            'Fisik (Actual)',
            'Kas Disetor',
            'Saldo Ditahan (Next)',
            'Selisih',
        ];
    }

    public function mapRow($row): array
    {
        return [
            $row->opened_at ? Carbon::parse($row->opened_at)->format('Y-m-d H:i:s') : '-',
            $row->closed_at ? Carbon::parse($row->closed_at)->format('Y-m-d H:i:s') : 'Belum Tutup',
            $row->cashier_name ?? '-',
            (float) $row->starting_cash,
            (float) $row->expected_ending_cash,
            (float) $row->actual_ending_cash,
            (float) ($row->deposited_cash ?? 0),
            (float) ($row->retained_cash ?? 0),
            (float) $row->difference,
        ];
    }

    public function getModuleName(): string
    {
        return 'Laporan Kasir';
    }

    public function getFileName(): string
    {
        return 'cashiers_export_'.time().'.csv';
    }
}
