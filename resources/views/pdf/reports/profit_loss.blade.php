<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Laba Rugi</title>
    <style>
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            color: #262626;
            font-size: 10px;
            line-height: 1.4;
            margin: 0;
            padding: 0;
        }

        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
        }

        .meta-table td {
            padding: 5px 8px;
            font-size: 9.5px;
            color: #475569;
        }

        .table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
            margin-bottom: 16px;
        }

        .table th,
        .table td {
            border: 1px solid #e2e8f0;
            padding: 5px 7px;
            font-size: 9.5px;
        }

        .table th {
            background-color: #f1f5f9;
            font-weight: bold;
            color: #334155;
            text-align: left;
        }

        .table tr {
            page-break-inside: avoid;
        }

        .section-banner td {
            background-color: #f8fafc;
            font-weight: bold;
            color: #1e293b;
            font-size: 10px;
            padding-top: 7px;
            padding-bottom: 7px;
        }

        .subtotal-row td {
            background-color: #f8fafc;
            font-weight: bold;
            border-top: 1.5px solid #cbd5e1;
        }

        .total-row td {
            background-color: #ecfdf5;
            font-weight: bold;
            color: #065f46;
            border-top: 2px solid #10b981;
            border-bottom: 2px solid #10b981;
        }

        .loss-row td {
            background-color: #fff1f2;
            font-weight: bold;
            color: #9f1239;
            border-top: 2px solid #f43f5e;
            border-bottom: 2px solid #f43f5e;
        }

        .memo-row td {
            background-color: #fffbeb;
            color: #92400e;
        }

        .indent-1 {
            padding-left: 18px !important;
        }

        .text-right {
            text-align: right !important;
        }

        .text-center {
            text-align: center !important;
        }

        .font-bold {
            font-weight: bold;
        }

        .text-muted {
            color: #64748b;
        }

        .text-danger {
            color: #be123c;
        }

        .text-success {
            color: #047857;
        }

        .section-title {
            font-size: 11.5px;
            font-weight: bold;
            color: #1e293b;
            margin-top: 14px;
            margin-bottom: 4px;
        }

        .note-box {
            border: 1px solid #e2e8f0;
            background-color: #f8fafc;
            padding: 7px 10px;
            font-size: 9px;
            color: #475569;
            margin-top: 8px;
        }
    </style>
</head>
<body>
    @include('pdf.partials.header', [
        'business' => $business ?? null,
        'outlet'   => $outlet ?? null,
        'title'    => 'LAPORAN LABA RUGI',
        'subtitle' => 'Periode: ' . ($start_date ?? '-') . ' s/d ' . ($end_date ?? '-')
    ])

    @php
        $periodInfo = $data['period_info'] ?? [];
        $statement = $data['statement'] ?? [];
        $categoryBreakdown = $data['category_breakdown'] ?? [];
    @endphp

    <table class="meta-table">
        <tr>
            <td><strong>Channel Penjualan:</strong> {{ $channel_label ?? 'Semua Channel' }}</td>
            <td><strong>Arus Kas (OPEX & Lainnya):</strong> {{ ($include_cash_flow ?? true) ? 'Disertakan' : 'Dikecualikan (Gross Mode)' }}</td>
            <td class="text-right"><strong>Periode Pembanding:</strong> {{ $periodInfo['previous_start'] ?? '-' }} s/d {{ $periodInfo['previous_end'] ?? '-' }}</td>
        </tr>
    </table>

    <table class="table">
        <thead>
            <tr>
                <th style="width: 38%;">Pos Akun / Keterangan</th>
                <th class="text-right" style="width: 17%;">Periode Ini</th>
                <th class="text-right" style="width: 10%;">% Pend.</th>
                <th class="text-right" style="width: 17%;">Periode Lalu</th>
                <th class="text-right" style="width: 18%;">Selisih (Rp / %)</th>
            </tr>
        </thead>
        <tbody>
            @foreach($statement as $section)
                <tr class="section-banner">
                    <td colspan="5">{{ $section['title'] ?? '' }}</td>
                </tr>
                @foreach($section['rows'] ?? [] as $row)
                    @php
                        $rowType = $row['row_type'] ?? 'item';
                        $current = (float) ($row['current'] ?? 0);
                        $previous = (float) ($row['previous'] ?? 0);
                        $varianceAmount = (float) ($row['variance_amount'] ?? 0);
                        $variancePct = $row['variance_pct'];

                        $trClass = match ($rowType) {
                            'subtotal' => 'subtotal-row',
                            'total' => ($row['code'] ?? '') === 'net_profit' && $current < 0 ? 'loss-row' : 'total-row',
                            'memo' => 'memo-row',
                            default => '',
                        };

                        $prefix = match ($rowType) {
                            'deduction' => '(-) ',
                            'addition' => '(+) ',
                            default => '',
                        };

                        $formatRp = static function (float $val): string {
                            $abs = number_format(abs($val), 0, ',', '.');
                            return $val < 0 ? '(Rp ' . $abs . ')' : 'Rp ' . $abs;
                        };
                    @endphp
                    <tr class="{{ $trClass }}">
                        <td class="{{ ($row['indent'] ?? 0) > 0 ? 'indent-1' : '' }}">
                            {{ $prefix }}{{ $row['label'] ?? '' }}
                        </td>
                        <td class="text-right {{ $rowType === 'deduction' && $current > 0 ? 'text-danger' : '' }}">
                            {{ $rowType === 'deduction' && $current > 0 ? '-Rp ' . number_format($current, 0, ',', '.') : $formatRp($current) }}
                        </td>
                        <td class="text-right text-muted">
                            {{ number_format((float) ($row['common_size_pct'] ?? 0), 1, ',', '.') }}%
                        </td>
                        <td class="text-right text-muted">
                            {{ $rowType === 'deduction' && $previous > 0 ? '-Rp ' . number_format($previous, 0, ',', '.') : $formatRp($previous) }}
                        </td>
                        <td class="text-right">
                            {{ $varianceAmount >= 0 ? '+' : '-' }}Rp {{ number_format(abs($varianceAmount), 0, ',', '.') }}
                            @if($variancePct !== null)
                                <br><span class="text-muted">({{ $variancePct >= 0 ? '+' : '' }}{{ number_format((float) $variancePct, 1, ',', '.') }}%)</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    <div class="note-box">
        <strong>Catatan Standar Akuntansi:</strong>
        Penjualan Bersih dihitung tidak termasuk Pajak/PPN (titipan pajak disajikan terpisah pada seksi Catatan Informatif).
        @if($include_cash_flow ?? true)
            Transaksi kas berkategori <em>Tambahan Modal / Kas Awal (CAPITAL)</em> otomatis dikecualikan dari Laba Rugi karena termasuk pos Ekuitas.
        @endif
    </div>

    @if(count($categoryBreakdown) > 0)
        <div class="section-title">Ringkasan Profitabilitas per Kategori Produk</div>
        <table class="table">
            <thead>
                <tr>
                    <th class="text-center" style="width: 30px;">No</th>
                    <th>Kategori Produk</th>
                    <th class="text-right">Qty Terjual</th>
                    <th class="text-right">Penjualan Produk</th>
                    <th class="text-right">HPP</th>
                    <th class="text-right">Laba Kotor</th>
                    <th class="text-right">Margin</th>
                </tr>
            </thead>
            <tbody>
                @foreach(array_slice($categoryBreakdown, 0, 50) as $cat)
                    <tr>
                        <td class="text-center">{{ $loop->iteration }}</td>
                        <td>{{ $cat['category_name'] ?? '-' }}</td>
                        <td class="text-right">{{ number_format((float) ($cat['total_qty'] ?? 0), 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format((float) ($cat['total_sales'] ?? 0), 0, ',', '.') }}</td>
                        <td class="text-right text-danger">Rp {{ number_format((float) ($cat['total_cogs'] ?? 0), 0, ',', '.') }}</td>
                        <td class="text-right font-bold {{ ($cat['gross_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' }}">
                            Rp {{ number_format((float) ($cat['gross_profit'] ?? 0), 0, ',', '.') }}
                        </td>
                        <td class="text-right">{{ number_format((float) ($cat['gross_profit_margin_pct'] ?? 0), 1, ',', '.') }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
