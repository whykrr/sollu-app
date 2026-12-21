<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Berita Acara Penyesuaian Stok - {{ $adjustment->adjustment_number }}</title>
    @include('pdf.partials.inventory-compact-styles')
    <style>
        .info-table td {
            width: 50%;
        }

        .signature-table td {
            width: 50%;
        }
    </style>
</head>

<body>
    @include('pdf.partials.header', ['compact' => true])
    @include('pdf.partials.inventory-compact-footer', ['business' => $business ?? null])

    <table class="info-table">
        <tr>
            <td>
                <strong>Nomor Referensi:</strong> {{ $adjustment->adjustment_number }}<br>
                <strong>Tanggal Dibuat:</strong> {{ $adjustment->created_at->format('d M Y H:i') }}<br>
                <strong>Status:</strong> <span>{{ $adjustment->status?->label() ?? $adjustment->status }}</span>
            </td>
            <td>
                <strong>Outlet:</strong> {{ $outlet ? $outlet->name : '-' }}<br>
                @if ($adjustment->notes)
                    <strong>Catatan:</strong> {{ $adjustment->notes }}
                @endif
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">No</th>
                <th>Nama Barang</th>
                <th>Alasan</th>
                <th class="text-center">Tipe</th>
                <th class="text-right">Stok Sebelum</th>
                <th class="text-right">Perubahan</th>
                <th class="text-right">Stok Sesudah</th>
                <th>Catatan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($adjustment->items as $index => $item)
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>
                        {{ $item->inventoryItem->name ?? '-' }}<br>
                        <small style="color: #666;">Satuan: {{ $item->inventoryItem->uom->name ?? '-' }}</small>
                    </td>
                    <td>
                        {{ $item->reason?->label() ?? '-' }}
                    </td>
                    <td class="text-center">
                        {{ $item->movement_type?->label() ?? '-' }}
                    </td>
                    <td class="text-right">
                        {{ $item->stock_before !== null ? rtrim(rtrim(number_format($item->stock_before, 4, ',', '.'), '0'), ',') : '-' }}</td>
                    <td class="text-right">
                        {{ $item->qty_change > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format($item->qty_change, 4, ',', '.'), '0'), ',') }}
                    </td>
                    <td class="text-right">
                        {{ $item->stock_after !== null ? rtrim(rtrim(number_format($item->stock_after, 4, ',', '.'), '0'), ',') : '-' }}
                    </td>
                    <td>{{ $item->description ?: '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="signature-table">
        <tr>
            <td>
                Dibuat Oleh,<br>
                <div class="signature-line"></div><br>
                {{ $adjustment->creator->name ?? '(........................)' }}
            </td>
            <td>
                @if (in_array($adjustment->status?->value ?? $adjustment->status, ['approved', 'rejected', 'voided']))
                    Disetujui/Diproses Oleh,<br>
                    <div class="signature-line"></div><br>
                    {{ $adjustment->approver->name ?? '(........................)' }}
                @else
                    Mengetahui,<br>
                    <div class="signature-line"></div><br>
                    (........................)
                @endif
            </td>
        </tr>
    </table>
</body>

</html>
