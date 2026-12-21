<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Purchase Order {{ $po->po_number }}</title>
    @include('pdf.partials.inventory-compact-styles')
    <style>
        .info-table td { width: 50%; }
        .status-draft { background-color: #6c757d; }
        .status-pending_approval { background-color: #d97706; }
        .status-ordered { background-color: #17a2b8; }
        .status-partial_received { background-color: #e0a800; }
        .status-received { background-color: #28a745; }
        .status-rejected { background-color: #dc3545; }
        .status-cancelled { background-color: #dc3545; }
    </style>
</head>

<body>
    @if ($po->status === 'cancelled')
        <div class="watermark">DIBATALKAN (VOID)</div>
    @endif
    @if ($po->status === 'received')
        <div class="watermark" style="color: rgba(40, 167, 69, 0.08);">SELESAI</div>
    @endif

    @include('pdf.partials.header', [
        'business' => $business,
        'outlet' => null,
        'title' => 'PURCHASE ORDER',
        'subtitle' => '#' . $po->po_number,
        'compact' => true,
    ])
    @include('pdf.partials.inventory-compact-footer', ['business' => $business ?? null])

    <table class="info-table">
        <tr>
            <td>
                <strong>Kepada (Supplier):</strong><br>
                {{ $po->supplier?->name ?? '-' }}<br>
                {{ $po->supplier?->address ?? '' }}<br>
                {{ $po->supplier?->phone ?? '' }}
            </td>
            <td>
                <strong>Dikirim Ke (Outlet):</strong><br>
                {{ $po->outlet?->name ?? '-' }}<br>
                @if ($po->outlet?->address){{ $po->outlet->address }}<br>@endif
                <strong>Tanggal PO:</strong> {{ $po->order_date ? date('d M Y', strtotime($po->order_date)) : $po->created_at->format('d M Y') }}<br>
                @if ($po->reference_number)
                    <strong>No. Referensi:</strong> {{ $po->reference_number }}<br>
                @endif
                <strong>Status:</strong>
                <span class="status-badge status-{{ is_string($po->status) ? $po->status : $po->status->value }}">
                    {{ strtoupper(is_string($po->status) ? \App\Enums\PurchaseOrderStatus::tryFrom($po->status)?->label() ?? $po->status : $po->status->label()) }}
                </span>
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Barang</th>
                <th class="text-center">Jml Pesan</th>
                @if (in_array(is_string($po->status) ? $po->status : $po->status->value, ['partial_received', 'received']))
                    <th class="text-center">Jml Terima</th>
                @endif
                <th class="text-right">Harga Satuan</th>
                <th class="text-right">Diskon</th>
                <th class="text-right">Pajak</th>
                <th class="text-right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($po->items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>
                        {{ $item->inventoryItem?->name ?? 'Item' }}
                        <br><small style="color: #666;">Satuan Beli: {{ $item->uom?->name ?? '-' }}</small>
                    </td>
                    <td class="text-center">
                        {{ rtrim(rtrim(number_format($item->qty_ordered, 2, ',', '.'), '0'), ',') }}</td>
                    @if (in_array(is_string($po->status) ? $po->status : $po->status->value, ['partial_received', 'received']))
                        <td class="text-center">
                            {{ rtrim(rtrim(number_format($item->qty_received, 2, ',', '.'), '0'), ',') }}</td>
                    @endif
                    <td class="text-right">Rp {{ number_format($item->purchase_price, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($item->discount_amount ?? 0, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($item->tax_amount ?? 0, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($item->subtotal, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="{{ in_array(is_string($po->status) ? $po->status : $po->status->value, ['partial_received', 'received']) ? 7 : 6 }}" class="text-right" style="font-weight: bold;">
                    TOTAL KESELURUHAN</td>
                <td class="text-right" style="font-weight: bold; font-size: 9.5px;">Rp
                    {{ number_format($po->total_amount, 0, ',', '.') }}</td>
            </tr>
        </tfoot>
    </table>

    @if ($po->notes)
        <div class="notes-box">
            <strong>Catatan Tambahan:</strong> {{ $po->notes }}
        </div>
    @endif
</body>

</html>
