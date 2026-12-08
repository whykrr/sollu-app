<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Surat Jalan - {{ $sjNumber }}</title>
    <style>
        body {
            font-family: 'Helvetica Neue', 'Helvetica', Helvetica, Arial, sans-serif;
            color: #1e293b;
            font-size: 12px;
            line-height: 1.45;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .meta-table td {
            vertical-align: top;
            width: 50%;
            padding: 4px 0;
        }
        .box {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 10px 12px;
            background: #f8fafc;
        }
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        .items-table th,
        .items-table td {
            border: 1px solid #cbd5e1;
            padding: 7px 9px;
        }
        .items-table th {
            background-color: #f1f5f9;
            font-weight: bold;
            font-size: 11px;
            text-transform: uppercase;
            color: #475569;
        }
        .items-table tr {
            page-break-inside: avoid;
        }
        .text-right {
            text-align: right;
        }
        .text-center {
            text-align: center;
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
        .small-muted {
            color: #64748b;
            font-size: 10px;
        }
    </style>
</head>

<body>
    @include('pdf.partials.header')

    <table class="meta-table">
        <tr>
            <td style="padding-right: 10px;">
                <div class="box">
                    <div class="small-muted" style="text-transform: uppercase; font-weight: bold; margin-bottom: 4px;">Tujuan Pengiriman</div>
                    <strong style="font-size: 13px;">{{ $transaction->customer?->name ?? 'Pelanggan Umum' }}</strong><br>
                    {{ $invoice?->shipping_address ?: $invoice?->billing_address ?: $transaction->customer?->address ?: '-' }}<br>
                    @if ($transaction->customer?->phone)
                        Telp: {{ $transaction->customer->phone }}
                    @endif
                </div>
            </td>
            <td style="padding-left: 10px;">
                <div class="box">
                    <table style="width: 100%; border-collapse: collapse;">
                        <tr>
                            <td style="width: 44%; padding: 2px 0;"><strong>No. Surat Jalan</strong></td>
                            <td style="padding: 2px 0;">: {{ $sjNumber }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 2px 0;"><strong>Ref. Faktur</strong></td>
                            <td style="padding: 2px 0;">: {{ $invoice?->invoice_number ?? $transaction->transaction_number }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 2px 0;"><strong>Tanggal Kirim</strong></td>
                            <td style="padding: 2px 0;">: {{ $invoice?->invoice_date ? \Carbon\Carbon::parse($invoice->invoice_date)->format('d M Y') : $transaction->transaction_date->format('d M Y') }}</td>
                        </tr>
                        @if ($invoice?->customer_po_number)
                            <tr>
                                <td style="padding: 2px 0;"><strong>No. PO</strong></td>
                                <td style="padding: 2px 0;">: {{ $invoice->customer_po_number }}</td>
                            </tr>
                        @endif
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 6%;" class="text-center">No</th>
                <th style="width: 18%;">Kode / SKU</th>
                <th>Nama Barang / Deskripsi</th>
                <th style="width: 14%;" class="text-right">Jumlah</th>
                <th style="width: 12%;" class="text-center">Satuan</th>
                <th style="width: 22%;">Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($transaction->items as $index => $item)
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>{{ $item->sku ?: '-' }}</td>
                    <td><strong>{{ $item->product_name }}</strong></td>
                    <td class="text-right"><strong>{{ rtrim(rtrim(number_format((float) $item->qty, 4, ',', '.'), '0'), ',') }}</strong></td>
                    <td class="text-center">{{ $item->uom_name ?: 'Pcs' }}</td>
                    <td>{{ $item->notes ?: '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($transaction->notes)
        <div class="box" style="margin-bottom: 12px;">
            <strong>Catatan Pengiriman:</strong> {{ $transaction->notes }}
        </div>
    @endif

    <table class="signature-table">
        <tr>
            <td>
                Disiapkan / Gudang,<br>
                <div class="signature-line"></div><br>
                {{ $transaction->creator?->name ?? '(.........................)' }}
            </td>
            <td>
                Pengirim / Kurir,<br>
                <div class="signature-line"></div><br>
                (.........................)
            </td>
            <td>
                Diterima Baik Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $transaction->customer?->name ?? '(.........................)' }}
            </td>
        </tr>
    </table>
</body>

</html>
