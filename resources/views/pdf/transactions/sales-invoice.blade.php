<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Faktur Penjualan - {{ $subtitle }}</title>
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
            margin-bottom: 16px;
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
        .summary-wrap {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .summary-wrap td {
            vertical-align: top;
        }
        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }
        .totals-table td {
            padding: 4px 6px;
        }
        .totals-table .grand td {
            border-top: 2px solid #334155;
            border-bottom: 2px solid #334155;
            font-weight: bold;
            font-size: 13px;
            padding: 7px 6px;
            background: #f8fafc;
        }
        .stamp {
            display: inline-block;
            padding: 3px 10px;
            border: 2px solid #059669;
            color: #059669;
            font-weight: bold;
            font-size: 11px;
            text-transform: uppercase;
            border-radius: 4px;
        }
        .stamp-unpaid {
            border-color: #d97706;
            color: #d97706;
        }
        .stamp-void {
            border-color: #dc2626;
            color: #dc2626;
        }
        .signature-table {
            width: 100%;
            margin-top: 28px;
            text-align: center;
        }
        .signature-table td {
            width: 50%;
            padding: 8px;
        }
        .signature-line {
            display: inline-block;
            width: 180px;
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

    @php
        $payStatus = $transaction->payment_status?->value ?? (string) $transaction->payment_status;
        $docStatus = $transaction->status?->value ?? (string) $transaction->status;
        $isOverdue = $docStatus === 'completed'
            && $payStatus !== 'paid'
            && $invoice?->due_date
            && \Carbon\Carbon::parse($invoice->due_date)->lt(now()->startOfDay());
    @endphp

    <table class="meta-table">
        <tr>
            <td style="padding-right: 10px;">
                <div class="box">
                    <div class="small-muted" style="text-transform: uppercase; font-weight: bold; margin-bottom: 4px;">Ditagihkan Kepada</div>
                    <strong style="font-size: 13px;">{{ $transaction->customer?->name ?? 'Pelanggan Umum' }}</strong><br>
                    @if ($invoice?->billing_address ?: $transaction->customer?->address)
                        {{ $invoice?->billing_address ?: $transaction->customer?->address }}<br>
                    @endif
                    @if ($transaction->customer?->phone)
                        Telp: {{ $transaction->customer->phone }}<br>
                    @endif
                    @if ($transaction->customer?->email)
                        Email: {{ $transaction->customer->email }}
                    @endif
                </div>
            </td>
            <td style="padding-left: 10px;">
                <div class="box">
                    <table style="width: 100%; border-collapse: collapse;">
                        <tr>
                            <td style="width: 44%; padding: 2px 0;"><strong>No. Faktur</strong></td>
                            <td style="padding: 2px 0;">: {{ $invoice?->invoice_number ?? $transaction->transaction_number }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 2px 0;"><strong>Tgl Faktur</strong></td>
                            <td style="padding: 2px 0;">: {{ $invoice?->invoice_date ? \Carbon\Carbon::parse($invoice->invoice_date)->format('d M Y') : $transaction->transaction_date->format('d M Y') }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 2px 0;"><strong>Jatuh Tempo</strong></td>
                            <td style="padding: 2px 0;">: {{ $invoice?->due_date ? \Carbon\Carbon::parse($invoice->due_date)->format('d M Y') : '-' }}</td>
                        </tr>
                        @if ($invoice?->customer_po_number)
                            <tr>
                                <td style="padding: 2px 0;"><strong>No. PO</strong></td>
                                <td style="padding: 2px 0;">: {{ $invoice->customer_po_number }}</td>
                            </tr>
                        @endif
                        <tr>
                            <td style="padding: 4px 0 0;"><strong>Status</strong></td>
                            <td style="padding: 4px 0 0;">:
                                @if ($docStatus === 'void' || $docStatus === 'cancelled')
                                    <span class="stamp stamp-void">VOID / BATAL</span>
                                @elseif ($payStatus === 'paid')
                                    <span class="stamp">LUNAS</span>
                                @elseif ($isOverdue)
                                    <span class="stamp stamp-void">JATUH TEMPO</span>
                                @elseif ($payStatus === 'partial')
                                    <span class="stamp stamp-unpaid">DIBAYAR SEBAGIAN</span>
                                @else
                                    <span class="stamp stamp-unpaid">BELUM LUNAS</span>
                                @endif
                            </td>
                        </tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">No</th>
                <th>Deskripsi Produk / Jasa</th>
                <th style="width: 11%;" class="text-right">Qty</th>
                <th style="width: 10%;" class="text-center">Satuan</th>
                <th style="width: 17%;" class="text-right">Harga Satuan</th>
                <th style="width: 14%;" class="text-right">Diskon</th>
                <th style="width: 18%;" class="text-right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($transaction->items as $index => $item)
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>
                        <strong>{{ $item->product_name }}</strong>
                        @if ($item->sku)
                            <div class="small-muted">SKU: {{ $item->sku }}</div>
                        @endif
                        @if ($item->notes)
                            <div class="small-muted">{{ $item->notes }}</div>
                        @endif
                    </td>
                    <td class="text-right">{{ rtrim(rtrim(number_format((float) $item->qty, 4, ',', '.'), '0'), ',') }}</td>
                    <td class="text-center">{{ $item->uom_name ?: 'Pcs' }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->price, 0, ',', '.') }}</td>
                    <td class="text-right">
                        {{ (float) $item->discount_amount > 0 ? 'Rp '.number_format((float) $item->discount_amount, 0, ',', '.') : '-' }}
                    </td>
                    <td class="text-right"><strong>Rp {{ number_format((float) $item->subtotal, 0, ',', '.') }}</strong></td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-wrap">
        <tr>
            <td style="width: 54%; padding-right: 14px;">
                <div class="box" style="margin-bottom: 8px;">
                    <div class="small-muted" style="text-transform: uppercase; font-weight: bold;">Terbilang</div>
                    <div style="font-style: italic; font-weight: bold; margin-top: 2px;">"{{ $terbilang }}"</div>
                </div>

                @if ($invoice?->bank_info_snapshot)
                    <div class="box" style="margin-bottom: 8px;">
                        <div class="small-muted" style="text-transform: uppercase; font-weight: bold; margin-bottom: 3px;">Informasi Pembayaran / Rekening</div>
                        <div style="white-space: pre-line; font-size: 11px;">{{ $invoice->bank_info_snapshot }}</div>
                    </div>
                @endif

                @if ($invoice?->terms_and_conditions)
                    <div style="font-size: 10px; color: #475569; margin-top: 6px;">
                        <strong>Syarat &amp; Ketentuan:</strong>
                        <div style="white-space: pre-line; margin-top: 2px;">{{ $invoice->terms_and_conditions }}</div>
                    </div>
                @endif
            </td>
            <td style="width: 46%;">
                <table class="totals-table">
                    <tr>
                        <td>Subtotal</td>
                        <td class="text-right">Rp {{ number_format((float) $transaction->subtotal, 0, ',', '.') }}</td>
                    </tr>
                    @if ((float) $transaction->discount_amount > 0)
                        <tr>
                            <td>Diskon Faktur</td>
                            <td class="text-right">- Rp {{ number_format((float) $transaction->discount_amount, 0, ',', '.') }}</td>
                        </tr>
                    @endif
                    @if ((float) $transaction->tax_amount > 0)
                        <tr>
                            <td>
                                PPN ({{ rtrim(rtrim(number_format((float) ($invoice?->tax_rate ?? 0), 2, ',', '.'), '0'), ',') }}%
                                {{ ($invoice?->tax_mode?->value ?? $invoice?->tax_mode) === 'inclusive' ? 'Inklusif' : 'Eksklusif' }})
                            </td>
                            <td class="text-right">Rp {{ number_format((float) $transaction->tax_amount, 0, ',', '.') }}</td>
                        </tr>
                    @endif
                    @if ((float) $transaction->shipping_fee > 0)
                        <tr>
                            <td>Biaya Pengiriman</td>
                            <td class="text-right">Rp {{ number_format((float) $transaction->shipping_fee, 0, ',', '.') }}</td>
                        </tr>
                    @endif
                    @if ((float) ($invoice?->other_fee ?? $transaction->service_charge_amount) > 0)
                        <tr>
                            <td>Biaya Lainnya</td>
                            <td class="text-right">Rp {{ number_format((float) ($invoice?->other_fee ?? $transaction->service_charge_amount), 0, ',', '.') }}</td>
                        </tr>
                    @endif
                    <tr class="grand">
                        <td>TOTAL TAGIHAN</td>
                        <td class="text-right">Rp {{ number_format((float) $transaction->total, 0, ',', '.') }}</td>
                    </tr>
                    <tr>
                        <td>Sudah Dibayar</td>
                        <td class="text-right" style="color: #059669;">Rp {{ number_format((float) $transaction->total_paid, 0, ',', '.') }}</td>
                    </tr>
                    <tr>
                        <td><strong>Sisa Tagihan</strong></td>
                        <td class="text-right" style="color: {{ (float) $transaction->balance_due > 0 ? '#dc2626' : '#059669' }}; font-weight: bold;">
                            Rp {{ number_format((float) $transaction->balance_due, 0, ',', '.') }}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    @if ($showSignatureBlock ?? true)
        <table class="signature-table">
            <tr>
                <td>
                    Penerima / Pelanggan,<br>
                    <div class="signature-line"></div><br>
                    {{ $transaction->customer?->name ?? '(................................)' }}
                </td>
                <td>
                    Hormat Kami,<br>
                    <div class="signature-line"></div><br>
                    {{ $transaction->creator?->name ?? '(................................)' }}
                </td>
            </tr>
        </table>
    @endif
</body>

</html>
