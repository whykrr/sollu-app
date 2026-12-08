<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Kwitansi Pembayaran - {{ $receiptNumber }}</title>
    <style>
        body {
            font-family: 'Helvetica Neue', 'Helvetica', Helvetica, Arial, sans-serif;
            color: #1e293b;
            font-size: 12px;
            line-height: 1.5;
        }
        .receipt-box {
            border: 1.5px solid #cbd5e1;
            border-radius: 8px;
            padding: 16px;
        }
        .detail-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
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
        .signature-line {
            display: inline-block;
            width: 180px;
            border-bottom: 1px solid #334155;
            margin-top: 52px;
            margin-bottom: 4px;
        }
    </style>
</head>

<body>
    @include('pdf.partials.header')

    <div class="receipt-box">
        <table class="detail-table">
            <tr>
                <td style="width: 30%;"><strong>Nomor Kwitansi</strong></td>
                <td>: {{ $receiptNumber }}</td>
            </tr>
            <tr>
                <td><strong>Referensi Faktur</strong></td>
                <td>: {{ $invoice?->invoice_number ?? $transaction->transaction_number }}</td>
            </tr>
            <tr>
                <td><strong>Tanggal Pembayaran</strong></td>
                <td>: {{ \Carbon\Carbon::parse($payment->payment_date)->format('d M Y H:i') }}</td>
            </tr>
            <tr>
                <td><strong>Telah Diterima Dari</strong></td>
                <td>: {{ $transaction->customer?->name ?? 'Pelanggan Umum' }}</td>
            </tr>
            <tr>
                <td><strong>Metode Pembayaran</strong></td>
                <td>: {{ $payment->paymentMethod?->name ?? '-' }}</td>
            </tr>
            @if ($payment->payment_reference)
                <tr>
                    <td><strong>No. Referensi / Bukti</strong></td>
                    <td>: {{ $payment->payment_reference }}</td>
                </tr>
            @endif
            <tr>
                <td><strong>Untuk Pembayaran</strong></td>
                <td>: Pembayaran Faktur {{ $invoice?->invoice_number ?? $transaction->transaction_number }}</td>
            </tr>
            <tr>
                <td><strong>Sisa Tagihan Faktur</strong></td>
                <td>: Rp {{ number_format((float) $transaction->balance_due, 0, ',', '.') }}</td>
            </tr>
            @if ($payment->notes)
                <tr>
                    <td><strong>Catatan</strong></td>
                    <td>: {{ $payment->notes }}</td>
                </tr>
            @endif
        </table>

        <div class="terbilang-box">
            Terbilang: "{{ $terbilang }}"
        </div>

        <div class="amount-banner">
            Jumlah Diterima: Rp {{ number_format((float) $netAmount, 0, ',', '.') }}
        </div>
    </div>

    <table class="signature-table">
        <tr>
            <td style="width: 50%;"></td>
            <td style="width: 50%;">
                {{ $outlet?->name ?? '' }}, {{ \Carbon\Carbon::parse($payment->payment_date)->format('d M Y') }}<br>
                Diterima Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $payment->creator?->name ?? '(................................)' }}
            </td>
        </tr>
    </table>
</body>

</html>
