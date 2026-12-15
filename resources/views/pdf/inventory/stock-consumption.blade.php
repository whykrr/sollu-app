<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Berita Acara Pemakaian Internal - {{ $doc->consumption_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; margin: 20px; }
        .header { border-bottom: 2px solid #111827; padding-bottom: 10px; margin-bottom: 16px; }
        .title { font-size: 18px; font-weight: bold; margin: 0; }
        .muted { color: #6b7280; font-size: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #d1d5db; padding: 6px 8px; }
        th { background: #f3f4f6; text-align: left; font-size: 10px; }
        .text-right { text-align: right; }
    </style>
</head>
<body>
    <div class="header">
        <p class="title">BERITA ACARA PEMAKAIAN INTERNAL</p>
        <p class="muted">{{ $doc->business?->name }} — {{ $doc->outlet?->name }} | No. Dokumen: <strong>{{ $doc->consumption_number }}</strong></p>
    </div>

    <table>
        <tr>
            <td><strong>Kategori:</strong> {{ $doc->category?->label() }}</td>
            <td><strong>Tanggal:</strong> {{ $doc->consumption_date?->format('d/m/Y H:i') }}</td>
        </tr>
        <tr>
            <td><strong>Penerima / Dept:</strong> {{ $doc->recipient_name ?: '-' }} / {{ $doc->department_name ?: '-' }}</td>
            <td><strong>Status:</strong> {{ $doc->status?->label() }}</td>
        </tr>
        <tr>
            <td colspan="2"><strong>Catatan:</strong> {{ $doc->notes ?: '-' }}</td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th class="text-right">Qty</th>
                <th>Satuan</th>
                <th class="text-right">HPP / Unit</th>
                <th class="text-right">Total Nilai</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc->items as $item)
                <tr>
                    <td>{{ $item->inventoryItem?->name }}</td>
                    <td class="text-right">{{ number_format((float) $item->qty, 2, ',', '.') }}</td>
                    <td>{{ $item->inventoryItem?->uom?->name ?? 'Pcs' }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->unit_cost, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->total_cost, 0, ',', '.') }}</td>
                    <td>{{ $item->notes ?: '-' }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="4" class="text-right"><strong>Total Beban Pemakaian Internal</strong></td>
                <td class="text-right"><strong>Rp {{ number_format((float) $doc->total_cost, 0, ',', '.') }}</strong></td>
                <td></td>
            </tr>
        </tbody>
    </table>
</body>
</html>
