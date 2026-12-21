<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Bukti Penerimaan Barang {{ $receipt->receipt_number }}</title>
    @include('pdf.partials.inventory-compact-styles')
    <style>
        .info-table td { width: 50%; }
        .status-completed { background-color: #28a745; }
        .status-voided { background-color: #dc3545; }
    </style>
</head>

<body>
    @if ($receipt->status === \App\Enums\GoodsReceiptStatus::Voided || $receipt->status === 'voided')
        <div class="watermark">DIBATALKAN (VOID)</div>
    @endif

    @include('pdf.partials.header', [
        'business' => $business,
        'outlet' => null,
        'title' => 'BUKTI PENERIMAAN BARANG',
        'subtitle' => '#' . $receipt->receipt_number,
        'compact' => true,
    ])
    @include('pdf.partials.inventory-compact-footer', ['business' => $business ?? null])

    <table class="info-table">
        <tr>
            <td>
                <strong>Pemasok / Rekanan:</strong><br>
                {{ $receipt->purchaseOrder?->supplier?->name ?? '-' }}<br>
                @if ($receipt->purchaseOrder?->supplier?->address){{ $receipt->purchaseOrder->supplier->address }}<br>@endif
                @if ($receipt->purchaseOrder?->supplier?->phone){{ $receipt->purchaseOrder->supplier->phone }}<br>@endif
                <strong>No. PO:</strong> {{ $receipt->purchaseOrder?->po_number ?? '-' }} &bull;
                <strong>No. SJ (DO):</strong> {{ $receipt->delivery_order_number ?: '-' }}
            </td>
            <td>
                <strong>Diterima di Outlet:</strong><br>
                {{ $receipt->outlet?->name ?? '-' }}<br>
                @if ($receipt->outlet?->address){{ $receipt->outlet->address }}<br>@endif
                <strong>Tanggal:</strong> {{ $receipt->received_at ? $receipt->received_at->format('d M Y H:i') : $receipt->created_at->format('d M Y H:i') }} &bull;
                <strong>Oleh:</strong> {{ $receipt->receiver?->name ?? '-' }}<br>
                <strong>Status:</strong>
                <span class="status-badge status-{{ is_string($receipt->status) ? $receipt->status : $receipt->status->value }}">
                    {{ strtoupper(is_string($receipt->status) ? \App\Enums\GoodsReceiptStatus::tryFrom($receipt->status)?->label() ?? $receipt->status : $receipt->status->label()) }}
                </span>
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Barang</th>
                <th class="text-center">Jml Diterima (Satuan Beli)</th>
                <th class="text-center">Faktor Konversi</th>
                <th class="text-center">Stok Masuk (Satuan Stok)</th>
                <th class="text-right">Biaya Satuan</th>
                <th class="text-right">Total Biaya</th>
            </tr>
        </thead>
        <tbody>
            @php $totalCost = 0; @endphp
            @foreach ($receipt->items as $index => $item)
                @php $totalCost += $item->total_cost; @endphp
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>
                        {{ $item->inventoryItem?->name ?? 'Item' }}
                        @if ($item->inventoryItem?->sku)
                            <br><small style="color: #666;">SKU: {{ $item->inventoryItem->sku }}</small>
                        @endif
                    </td>
                    <td class="text-center">
                        {{ rtrim(rtrim(number_format($item->received_purchase_qty, 2, ',', '.'), '0'), ',') }}
                        {{ $item->uom?->name ?? '' }}
                    </td>
                    <td class="text-center">
                        &times; {{ rtrim(rtrim(number_format($item->conversion_factor, 4, ',', '.'), '0'), ',') }}
                    </td>
                    <td class="text-center" style="font-weight: bold;">
                        {{ rtrim(rtrim(number_format($item->received_inventory_qty, 2, ',', '.'), '0'), ',') }}
                        {{ $item->inventoryItem?->uom?->name ?? '' }}
                    </td>
                    <td class="text-right">Rp {{ number_format($item->unit_cost, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($item->total_cost, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="6" class="text-right" style="font-weight: bold;">TOTAL PEROLEHAN STOK</td>
                <td class="text-right" style="font-weight: bold; font-size: 9.5px;">Rp {{ number_format($totalCost, 0, ',', '.') }}</td>
            </tr>
        </tfoot>
    </table>

    @if ($receipt->notes)
        <div class="notes-box">
            <strong>Catatan:</strong> {{ $receipt->notes }}
        </div>
    @endif
</body>

</html>
