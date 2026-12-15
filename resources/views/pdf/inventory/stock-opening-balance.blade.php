<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Berita Acara Saldo Awal - {{ $document->document_number }}</title>
    <style>
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            color: #333;
            font-size: 12px;
            line-height: 1.4;
        }

        .info-table {
            width: 100%;
            margin-bottom: 16px;
        }

        .info-table td {
            vertical-align: top;
            width: 50%;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 24px;
        }

        .items-table th,
        .items-table td {
            border: 1px solid #ddd;
            padding: 6px 8px;
        }

        .items-table th {
            background-color: #f8f9fa;
            text-align: left;
        }

        .text-right {
            text-align: right;
        }

        .text-center {
            text-align: center;
        }

        .badge-note {
            display: inline-block;
            padding: 2px 6px;
            font-size: 10px;
            background: #eef2ff;
            border: 1px solid #c7d2fe;
            color: #3730a3;
        }

        .signature-table {
            width: 100%;
            margin-top: 40px;
            text-align: center;
        }

        .signature-table td {
            width: 50%;
            padding: 10px;
        }

        .signature-line {
            display: inline-block;
            width: 200px;
            border-bottom: 1px solid #333;
            margin-top: 50px;
            margin-bottom: 5px;
        }
    </style>
</head>

<body>
    @include('pdf.partials.header')

    <table class="info-table">
        <tr>
            <td>
                <strong>Nomor Dokumen:</strong> {{ $document->document_number }}<br>
                <strong>Mode:</strong> {{ $document->mode?->label() ?? $document->mode }}<br>
                <strong>Tanggal Efektif:</strong> {{ optional($document->effective_date)->format('d M Y H:i') ?? '-' }}<br>
                <strong>Dampak Akuntansi:</strong> <span class="badge-note">Ekuitas Saldo Awal (Non-P&amp;L)</span>
            </td>
            <td>
                <strong>Outlet:</strong> {{ $outlet?->name ?? '-' }}<br>
                <strong>Status:</strong> {{ $document->status?->label() ?? $document->status }}<br>
                @if ($document->notes)
                    <strong>Catatan:</strong> {{ $document->notes }}<br>
                @endif
                @if ($document->recalculate_retroactive_cogs && $document->retroactive_summary)
                    <strong>Rekalkulasi COGS:</strong> {{ $document->retroactive_summary['affected_transactions'] ?? 0 }} transaksi ({{ $document->retroactive_summary['from_date'] ?? '-' }} s/d {{ $document->retroactive_summary['to_date'] ?? '-' }})
                @endif
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 4%;">No</th>
                <th>Nama Barang</th>
                <th class="text-center">Mode</th>
                <th class="text-right">Stok Sebelum</th>
                <th class="text-right">Selisih Qty</th>
                <th class="text-right">Stok Akhir</th>
                <th class="text-right">HPP Lama</th>
                <th class="text-right">HPP Baru</th>
                <th class="text-right">Selisih Nilai Aset</th>
            </tr>
        </thead>
        <tbody>
            @php $totalValueDelta = 0; @endphp
            @foreach ($document->items as $index => $item)
                @php $totalValueDelta += (float) $item->value_delta; @endphp
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>
                        {{ $item->inventoryItem->name ?? '-' }}<br>
                        <small style="color: #666;">{{ $item->inventoryItem->uom->name ?? 'Pcs' }}</small>
                    </td>
                    <td class="text-center">
                        {{ match ($item->input_mode) {
                            'target' => 'Target',
                            'delta' => 'Delta',
                            'cost_only' => 'Revaluasi HPP',
                            default => $item->input_mode,
                        } }}
                    </td>
                    <td class="text-right">{{ rtrim(rtrim(number_format((float) ($item->stock_before ?? $item->system_qty_snapshot), 4, ',', '.'), '0'), ',') }}</td>
                    <td class="text-right">{{ $item->qty_delta > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format((float) $item->qty_delta, 4, ',', '.'), '0'), ',') }}</td>
                    <td class="text-right">{{ rtrim(rtrim(number_format((float) ($item->stock_after ?? $item->target_qty ?? $item->system_qty_snapshot), 4, ',', '.'), '0'), ',') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->old_average_cost, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) ($item->new_average_cost ?? $item->effective_unit_cost), 0, ',', '.') }}</td>
                    <td class="text-right">{{ $item->value_delta > 0 ? '+' : '' }}Rp {{ number_format((float) $item->value_delta, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <th colspan="8" class="text-right">Total Perubahan Nilai Aset (Di Luar Laba Rugi)</th>
                <th class="text-right">{{ $totalValueDelta > 0 ? '+' : '' }}Rp {{ number_format($totalValueDelta, 0, ',', '.') }}</th>
            </tr>
        </tfoot>
    </table>

    <table class="signature-table">
        <tr>
            <td>
                Dibuat Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $document->creator->name ?? '(................................)' }}
            </td>
            <td>
                Disetujui Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $document->approver->name ?? '(................................)' }}
            </td>
        </tr>
    </table>
</body>

</html>
