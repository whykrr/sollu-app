<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>{{ $title }} - {{ $subtitle }}</title>
    <style>
        body {
            font-family: 'Helvetica Neue', 'Helvetica', Helvetica, Arial, sans-serif;
            color: #1e293b;
            font-size: 12px;
            line-height: 1.5;
        }
        .voucher-box {
            border: 1.5px solid #cbd5e1;
            border-radius: 8px;
            padding: 16px;
        }
        .detail-table {
            width: 100%;
            border-collapse: collapse;
        }
        .detail-table td {
            padding: 6px 4px;
            border-bottom: 1px dashed #e2e8f0;
            vertical-align: top;
        }
        .amount-banner {
            margin-top: 14px;
            padding: 12px 14px;
            background: #f1f5f9;
            border-left: 4px solid #0f172a;
            font-size: 16px;
            font-weight: bold;
        }
        .terbilang-box {
            margin-top: 10px;
            padding: 8px 12px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            font-style: italic;
            font-weight: bold;
        }
        .signature-table {
            width: 100%;
            margin-top: 32px;
            text-align: center;
        }
        .signature-table td {
            width: 33.33%;
            padding: 8px;
        }
        .signature-line {
            display: inline-block;
            width: 145px;
            border-bottom: 1px solid #334155;
            margin-top: 52px;
            margin-bottom: 4px;
        }
    </style>
</head>

<body>
    @include('pdf.partials.header')

    <div class="voucher-box">
        <table class="detail-table">
            <tr>
                <td style="width: 30%;"><strong>Nomor Bukti</strong></td>
                <td>: {{ $cashTransaction->reference_number }}</td>
            </tr>
            <tr>
                <td><strong>Tanggal Transaksi</strong></td>
                <td>: {{ $cashTransaction->transaction_date?->format('d M Y H:i') }}</td>
            </tr>
            <tr>
                <td><strong>Kategori</strong></td>
                <td>: {{ $cashTransaction->category?->name ?? '-' }}</td>
            </tr>
            <tr>
                <td><strong>Sumber Dana / Akun</strong></td>
                <td>: {{ $cashTransaction->paymentMethod?->name ?? 'Tunai' }}</td>
            </tr>
            @if ($cashTransaction->counterparty_name)
                <tr>
                    <td><strong>{{ ($cashTransaction->type?->value ?? $cashTransaction->type) === 'cash_in' ? 'Diterima Dari' : 'Dibayarkan Kepada' }}</strong></td>
                    <td>: {{ $cashTransaction->counterparty_name }}</td>
                </tr>
            @endif
            @if ($cashTransaction->shift)
                <tr>
                    <td><strong>Tertaut Shift Kasir</strong></td>
                    <td>: {{ $cashTransaction->shift->shift_number }}</td>
                </tr>
            @endif
            <tr>
                <td><strong>Status</strong></td>
                <td>: {{ $cashTransaction->status?->label() ?? (string) $cashTransaction->status }}</td>
            </tr>
            <tr>
                <td><strong>Keterangan</strong></td>
                <td>: {{ $cashTransaction->description ?: '-' }}</td>
            </tr>
        </table>

        <div class="terbilang-box">
            Terbilang: "{{ $terbilang }}"
        </div>

        <div class="amount-banner">
            Nominal: Rp {{ number_format((float) $cashTransaction->amount, 0, ',', '.') }}
        </div>
    </div>

    <table class="signature-table">
        <tr>
            <td>
                Dibuat Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $cashTransaction->creator?->name ?? '(.........................)' }}
            </td>
            <td>
                Disetujui Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $cashTransaction->approver?->name ?? '(.........................)' }}
            </td>
            <td>
                {{ ($cashTransaction->type?->value ?? $cashTransaction->type) === 'cash_in' ? 'Penyetor,' : 'Penerima,' }}<br>
                <div class="signature-line"></div><br>
                {{ $cashTransaction->counterparty_name ?: '(.........................)' }}
            </td>
        </tr>
    </table>
</body>

</html>
