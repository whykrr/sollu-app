<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Nota Kredit / Retur Penjualan - {{ $doc->return_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; margin: 20px; }
        .header { border-bottom: 2px solid #111827; padding-bottom: 10px; margin-bottom: 16px; }
        .title { font-size: 18px; font-weight: bold; margin: 0; }
        .muted { color: #6b7280; font-size: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #d1d5db; padding: 6px 8px; }
        th { background: #f3f4f6; text-align: left; font-size: 10px; }
        .text-right { text-align: right; }
        .summary { margin-top: 16px; width: 45%; margin-left: auto; }
        .summary td { border: none; padding: 4px 8px; }
        .total-row td { border-top: 1px solid #111827; font-weight: bold; font-size: 12px; }
    </style>
</head>
<body>
    <div class="header">
        <p class="title">NOTA KREDIT / RETUR PENJUALAN</p>
        <p class="muted">{{ $doc->business?->name }} — {{ $doc->outlet?->name }} | No. Dokumen: <strong>{{ $doc->return_number }}</strong></p>
    </div>

    <table>
        <tr>
            <td><strong>Transaksi Asal:</strong> {{ $doc->transaction?->transaction_number }}</td>
            <td><strong>Tanggal Retur:</strong> {{ $doc->return_date?->format('d/m/Y H:i') }}</td>
        </tr>
        <tr>
            <td><strong>Pelanggan:</strong> {{ $doc->customer?->name ?? 'Pelanggan Umum' }}</td>
            <td><strong>Status:</strong> {{ $doc->status?->label() }}</td>
        </tr>
        <tr>
            <td colspan="2"><strong>Alasan Retur:</strong> {{ $doc->reason }}</td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>Produk</th>
                <th>Disposisi</th>
                <th class="text-right">Qty Retur</th>
                <th class="text-right">Harga</th>
                <th class="text-right">Diskon</th>
                <th class="text-right">Pajak</th>
                <th class="text-right">Subtotal Refund</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc->items as $item)
                <tr>
                    <td>{{ $item->product_name }}</td>
                    <td>{{ $item->disposition?->label() }}</td>
                    <td class="text-right">{{ number_format((float) $item->qty_returned, 2, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->unit_price, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->discount_amount, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->tax_amount, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->subtotal_refund, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary">
        <tr><td>Subtotal Retur</td><td class="text-right">Rp {{ number_format((float) $doc->subtotal_returned, 0, ',', '.') }}</td></tr>
        <tr><td>Diskon Retur</td><td class="text-right">- Rp {{ number_format((float) $doc->discount_returned, 0, ',', '.') }}</td></tr>
        <tr><td>Pajak Retur</td><td class="text-right">Rp {{ number_format((float) $doc->tax_returned, 0, ',', '.') }}</td></tr>
        <tr class="total-row"><td>Total Refund / Kredit</td><td class="text-right">Rp {{ number_format((float) $doc->total_refund_amount, 0, ',', '.') }}</td></tr>
        <tr><td>Potong Piutang (AR)</td><td class="text-right">Rp {{ number_format((float) $doc->ar_credit_applied, 0, ',', '.') }}</td></tr>
        <tr><td>Refund Kas / Transfer</td><td class="text-right">Rp {{ number_format((float) $doc->cash_refund_amount, 0, ',', '.') }}</td></tr>
    </table>
</body>
</html>
