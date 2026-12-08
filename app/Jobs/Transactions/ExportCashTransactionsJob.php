<?php

declare(strict_types=1);

namespace App\Jobs\Transactions;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Jobs\ImportExport\AbstractExcelExportJob;
use App\Models\User;
use App\Services\App\CashFlow\ShiftCashFlowBridgeService;
use Carbon\Carbon;

class ExportCashTransactionsJob extends AbstractExcelExportJob
{
    /**
     * @param  array<int, string>  $outletIds
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        User $user,
        private readonly string $businessId,
        private readonly array $outletIds,
        private readonly array $filters = [],
    ) {
        parent::__construct($user);
    }

    public function getQuery()
    {
        return app(ShiftCashFlowBridgeService::class)
            ->buildLedgerQuery($this->businessId, $this->outletIds, $this->filters)
            ->orderByDesc('transaction_date')
            ->orderBy('id');
    }

    public function getHeaders(): array
    {
        return [
            'Tanggal',
            'No. Referensi',
            'Tipe',
            'Sumber',
            'Kategori',
            'Outlet',
            'Sumber Dana',
            'Pihak Terkait',
            'Keterangan',
            'Shift Kasir',
            'Status',
            'Nominal (Rp)',
            'Dibuat Oleh',
        ];
    }

    public function mapRow($row): array
    {
        $typeLabel = CashFlowTypeEnum::tryFrom((string) $row->type)?->label() ?? (string) $row->type;
        $sourceLabel = CashFlowSourceEnum::tryFrom((string) $row->source)?->label() ?? (string) $row->source;
        $statusLabel = CashFlowStatusEnum::tryFrom((string) $row->status)?->label() ?? (string) $row->status;

        return [
            $row->transaction_date ? Carbon::parse((string) $row->transaction_date)->format('Y-m-d H:i') : '-',
            $row->reference_number,
            $typeLabel,
            $sourceLabel,
            $row->category_name,
            $row->outlet_name,
            $row->payment_method_name ?: 'Tunai',
            $row->counterparty_name ?: '-',
            $row->description ?: '-',
            $row->shift_number ?: '-',
            $statusLabel,
            (float) $row->amount,
            $row->creator_name ?: '-',
        ];
    }

    public function getModuleName(): string
    {
        return 'Kas & Arus Kas';
    }

    public function getFileName(): string
    {
        return 'arus_kas_export_'.time().'.xlsx';
    }
}
