<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Berita Acara Pemakaian Internal - {{ $doc->consumption_number }}</title>
    @include('pdf.partials.inventory-compact-styles')
</head>
<body>
    <div class="inv-doc-header">
        <p class="inv-doc-title">BERITA ACARA PEMAKAIAN INTERNAL</p>
        <p class="inv-doc-subtitle">{{ $doc->business?->name }} — {{ $doc->outlet?->name }} | No. Dokumen: <strong>{{ $doc->consumption_number }}</strong></p>
    </div>
    @include('pdf.partials.inventory-compact-footer', ['footerLabel' => $doc->business?->name])

    <table class="info-table bordered">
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

    <table class="items-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 4%;">No</th>
                <th>Item</th>
                <th class="text-right">Qty</th>
                <th>Satuan</th>
                <th class="text-right">HPP / Unit</th>
                <th class="text-right">Total Nilai</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>{{ $item->inventoryItem?->name }}</td>
                    <td class="text-right">{{ number_format((float) $item->qty, 2, ',', '.') }}</td>
                    <td>{{ $item->inventoryItem?->uom?->name ?? 'Pcs' }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->unit_cost, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $item->total_cost, 0, ',', '.') }}</td>
                    <td>{{ $item->notes ?: '-' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="5" class="text-right"><strong>Total Beban Pemakaian Internal</strong></td>
                <td class="text-right"><strong>Rp {{ number_format((float) $doc->total_cost, 0, ',', '.') }}</strong></td>
                <td></td>
            </tr>
        </tfoot>
    </table>

    <table class="signature-table">
        <tr>
            <td style="width: 50%;">
                Dibuat Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $doc->creator?->name ?? '(........................)' }}
            </td>
            <td style="width: 50%;">
                Disetujui Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $doc->approver?->name ?? '(........................)' }}
            </td>
        </tr>
    </table>
</body>
</html>
