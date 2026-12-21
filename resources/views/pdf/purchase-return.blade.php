<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Nota Retur Pembelian {{ $return->return_number }}</title>
    @include('pdf.partials.inventory-compact-styles')
    <style>
        .info-table td { width: 50%; }
        .status-completed { background-color: #28a745; }
        .status-voided { background-color: #dc3545; }
    </style>
</head>

<body>
    @if ($return->status === \App\Enums\PurchaseReturnStatus::Voided || $return->status === 'voided')
        <div class="watermark">DIBATALKAN (VOID)</div>
    @endif

    @include('pdf.partials.header', [
        'business' => $business,
        'outlet' => null,
        'title' => 'NOTA RETUR PEMBELIAN',
        'subtitle' => '#' . $return->return_number,
        'compact' => true,
    ])
    @include('pdf.partials.inventory-compact-footer', ['business' => $business ?? null])

    <table class="info-table">
        <tr>
            <td>
                <strong>Kepada Supplier:</strong><br>
                {{ $return->supplier?->name ?? '-' }}<br>
                @if ($return->supplier?->address){{ $return->supplier->address }}<br>@endif
                @if ($return->supplier?->phone){{ $return->supplier->phone }}<br>@endif
                @if ($return->purchaseOrder)
                    <strong>Referensi PO:</strong> {{ $return->purchaseOrder->po_number }}
                @endif
            </td>
            <td>
                <strong>Asal Outlet:</strong><br>
                {{ $return->outlet?->name ?? '-' }}<br>
                @if ($return->outlet?->address){{ $return->outlet->address }}<br>@endif
                <strong>Tgl Retur:</strong> {{ $return->return_date ? date('d M Y', strtotime($return->return_date)) : $return->created_at->format('d M Y') }} &bull;
                <strong>Oleh:</strong> {{ $return->creator?->name ?? '-' }}<br>
                <strong>Status:</strong>
                <span class="status-badge status-{{ is_string($return->status) ? $return->status : $return->status->value }}">
                    {{ strtoupper(is_string($return->status) ? \App\Enums\PurchaseReturnStatus::tryFrom($return->status)?->label() ?? $return->status : $return->status->label()) }}
                </span>
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Barang</th>
                <th class="text-center">Jml Retur</th>
                <th class="text-right">Nilai Satuan</th>
                <th class="text-right">Subtotal Nilai</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($return->items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>
                        {{ $item->inventoryItem?->name ?? 'Item' }}
                        <br><small style="color: #666;">Satuan: {{ $item->uom?->name ?? ($item->inventoryItem?->uom?->name ?? '-') }}</small>
                    </td>
                    <td class="text-center">
                        {{ rtrim(rtrim(number_format($item->return_purchase_qty, 2, ',', '.'), '0'), ',') }}
                    </td>
                    <td class="text-right">Rp {{ number_format($item->unit_cost, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($item->subtotal, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="text-right" style="font-weight: bold;">TOTAL NILAI RETUR</td>
                <td class="text-right" style="font-weight: bold; font-size: 9.5px;">Rp {{ number_format($return->total_return_amount, 0, ',', '.') }}</td>
            </tr>
        </tfoot>
    </table>

    @if ($return->reason)
        <div class="notes-box">
            <strong>Alasan Retur:</strong> {{ $return->reason }}
        </div>
    @endif
</body>

</html>
