<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Riwayat Mutasi Stok - {{ $item->productItem?->sku ?: $item->sku }}</title>
    <style>
        body { font-family: sans-serif; font-size: 11px; color: #333; }
        .table-data { width: 100%; border-collapse: collapse; margin-top: 14px; }
        .table-data th, .table-data td { border: 1px solid #ddd; padding: 5px 6px; text-align: left; vertical-align: top; }
        .table-data th { background-color: #f8f9fa; font-weight: bold; font-size: 10px; }
        .text-right { text-align: right !important; }
        .text-center { text-align: center !important; }
        .header-info { width: 100%; margin-top: 14px; border-collapse: collapse; }
        .header-info td { padding: 3px 4px; vertical-align: top; }
        .label { font-weight: bold; width: 115px; color: #4b5563; }
        .text-red { color: #dc3545; font-weight: bold; }
        .text-green { color: #28a745; font-weight: bold; }
        .text-gray { color: #6c757d; }
        .doc-number { font-family: monospace; font-weight: bold; color: #111827; font-size: 10px; }
        .doc-type { font-size: 9px; color: #6b7280; }
    </style>
</head>
<body>
    @include('pdf.partials.header', [
        'business' => $business ?? null,
        'outlet' => $outlet ?? null,
        'title' => 'RIWAYAT MUTASI STOK',
        'subtitle' => 'Periode: 30 Hari Terakhir'
    ])

    @php
        $itemName = $item->getRawOriginal('name') ?? $item->productItem?->name ?? '-';
        $sku = $item->productItem?->sku ?? '-';
        $barcode = $item->productItem?->barcode ?? '-';
        $itemType = $item->productItem?->item_type;
        $uomName = $item->uom?->name ?? $item->uom?->code ?? '-';
        $uomCode = $item->uom?->code ?? $uomName;
    @endphp

    <table class="header-info">
        <tr>
            <td class="label">Nama Produk</td>
            <td>: {{ $itemName }}</td>
            <td class="label">Kategori</td>
            <td>: {{ $item->productItem?->product?->category?->name ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">SKU</td>
            <td>: {{ $sku }}</td>
            <td class="label">Tipe Item</td>
            <td>: {{ $itemType === 'raw_material' ? 'Bahan Baku' : 'Produk' }}</td>
        </tr>
        <tr>
            <td class="label">Barcode</td>
            <td>: {{ $barcode }}</td>
            <td class="label">Satuan</td>
            <td>: {{ $uomName }}</td>
        </tr>
        @if(isset($balance))
            <tr>
                <td class="label">Stok Saat Ini</td>
                <td>: <strong>{{ $balance->current_stock_formatted }} {{ $uomCode }}</strong></td>
                <td class="label">Batas Minimum</td>
                <td>: {{ $balance->minimum_stock_formatted }} {{ $uomCode }}</td>
            </tr>
            @if(!empty($canViewCost))
                <tr>
                    <td class="label">Harga Beli Terakhir</td>
                    <td>: {{ $balance->last_purchase_cost !== null ? 'Rp ' . number_format((float) $balance->last_purchase_cost, 0, ',', '.') : '-' }}</td>
                    <td class="label">HPP Saat Ini</td>
                    <td>: {{ (float) ($balance->average_cost ?? 0) > 0 ? 'Rp ' . number_format((float) $balance->average_cost, 0, ',', '.') : '-' }}</td>
                </tr>
            @endif
        @endif
    </table>

    <table class="table-data">
        <thead>
            <tr>
                <th class="text-center" style="width: 24px;">No</th>
                <th>Waktu</th>
                <th>Jenis Mutasi</th>
                <th>Sumber Dokumen</th>
                <th class="text-right">Perubahan</th>
                <th class="text-right">Stok Akhir</th>
                @if(!empty($canViewCost))
                    <th class="text-right">Biaya / HPP</th>
                @endif
                <th>User / Catatan</th>
            </tr>
        </thead>
        <tbody>
            @foreach($movements as $index => $movement)
                @php
                    $doc = $sourceDocuments[(string) $movement->id] ?? null;
                    $movementTypeLabel = is_string($movement->movement_type)
                        ? (App\Enums\InventoryMovementType::tryFrom($movement->movement_type)?->label() ?? $movement->movement_type)
                        : $movement->movement_type?->label();
                @endphp
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($movement->created_at)->format('d M Y H:i') }}</td>
                    <td>{{ $movementTypeLabel }}</td>
                    <td>
                        @if(!empty($doc['label']))
                            <div class="doc-number">{{ $doc['label'] }}</div>
                            <div class="doc-type">{{ $doc['type_label'] ?? '' }}</div>
                        @elseif(!empty($doc['type_label']))
                            <div class="doc-type">{{ $doc['type_label'] }}</div>
                        @else
                            <span class="text-gray">-</span>
                        @endif
                    </td>
                    <td class="text-right">
                        @if($movement->qty_change > 0)
                            <span class="text-green">+{{ number_format((float) $movement->qty_change, 2) }}</span>
                        @elseif($movement->qty_change < 0)
                            <span class="text-red">{{ number_format((float) $movement->qty_change, 2) }}</span>
                        @else
                            <span class="text-gray">{{ number_format((float) $movement->qty_change, 2) }}</span>
                        @endif
                    </td>
                    <td class="text-right">{{ number_format((float) $movement->stock_after, 2) }}</td>
                    @if(!empty($canViewCost))
                        <td class="text-right">
                            {{ (float) ($movement->unit_cost ?? 0) > 0 ? 'Rp ' . number_format((float) $movement->unit_cost, 0, ',', '.') : '-' }}
                        </td>
                    @endif
                    <td>
                        {{ $movement->creator_name ?? '-' }}
                        @if($movement->description)
                            <br><small class="text-gray">{{ $movement->description }}</small>
                        @endif
                    </td>
                </tr>
            @endforeach

            @if(count($movements) === 0)
                <tr>
                    <td colspan="{{ !empty($canViewCost) ? 8 : 7 }}" class="text-center">Tidak ada mutasi dalam 30 hari terakhir.</td>
                </tr>
            @endif
        </tbody>
    </table>
</body>
</html>
