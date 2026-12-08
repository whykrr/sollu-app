<?php

declare(strict_types=1);

namespace App\Jobs\Transactions;

use App\Enums\SalesChannelEnum;
use App\Jobs\ImportExport\AbstractExcelExportJob;
use App\Models\Sales\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ExportSalesInvoicesJob extends AbstractExcelExportJob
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

    public function getQuery(): Builder
    {
        $scopeFilters = Arr::except($this->filters, ['channel', 'aging']);
        $aging = $this->filters['aging'] ?? null;

        return Transaction::query()
            ->select([
                'id',
                'outlet_id',
                'customer_id',
                'transaction_number',
                'transaction_date',
                'subtotal',
                'discount_amount',
                'tax_amount',
                'shipping_fee',
                'service_charge_amount',
                'total',
                'total_paid',
                'balance_due',
                'status',
                'payment_status',
            ])
            ->where('business_id', $this->businessId)
            ->where('channel', SalesChannelEnum::Wholesale->value)
            ->when(
                ! empty($this->outletIds),
                fn (Builder $q) => $q->whereIn('outlet_id', $this->outletIds)
            )
            ->with([
                'customer:id,name,phone',
                'outlet:id,name',
                'invoice:id,transaction_id,invoice_number,invoice_date,due_date,customer_po_number',
            ])
            ->filters($scopeFilters)
            ->when($aging === 'overdue', function (Builder $q) {
                $q->where('status', 'completed')
                    ->where('balance_due', '>', 0)
                    ->whereHas('invoice', fn (Builder $inv) => $inv->where('due_date', '<', now()->toDateString()));
            })
            ->when($aging === 'due_soon', function (Builder $q) {
                $q->where('status', 'completed')
                    ->where('balance_due', '>', 0)
                    ->whereHas('invoice', fn (Builder $inv) => $inv->whereBetween('due_date', [
                        now()->toDateString(),
                        now()->addDays(7)->toDateString(),
                    ]));
            })
            ->orderByDesc('transaction_date');
    }

    public function getHeaders(): array
    {
        return [
            'No. Faktur',
            'No. Transaksi',
            'Tanggal Faktur',
            'Jatuh Tempo',
            'Outlet',
            'Pelanggan',
            'No. PO Pelanggan',
            'Status Dokumen',
            'Status Pembayaran',
            'Subtotal',
            'Diskon',
            'PPN / Pajak',
            'Ongkos Kirim',
            'Biaya Lain',
            'Total Tagihan',
            'Sudah Dibayar',
            'Sisa Tagihan',
        ];
    }

    public function mapRow($row): array
    {
        return [
            $row->invoice?->invoice_number ?? '-',
            $row->transaction_number,
            $row->invoice?->invoice_date?->format('Y-m-d') ?? $row->transaction_date?->format('Y-m-d'),
            $row->invoice?->due_date?->format('Y-m-d') ?? '-',
            $row->outlet?->name ?? '-',
            $row->customer?->name ?? 'Pelanggan Umum',
            $row->invoice?->customer_po_number ?? '-',
            $row->status?->label() ?? (string) $row->status,
            $row->payment_status?->label() ?? (string) $row->payment_status,
            (float) $row->subtotal,
            (float) $row->discount_amount,
            (float) $row->tax_amount,
            (float) $row->shipping_fee,
            (float) $row->service_charge_amount,
            (float) $row->total,
            (float) $row->total_paid,
            (float) $row->balance_due,
        ];
    }

    public function getModuleName(): string
    {
        return 'Faktur Penjualan';
    }

    public function getFileName(): string
    {
        return 'faktur_penjualan_export_'.time().'.xlsx';
    }
}
