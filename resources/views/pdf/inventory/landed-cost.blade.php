<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Alokasi Biaya Tambahan Pembelian - {{ $doc->landed_cost_number }}</title>
    @include('pdf.partials.inventory-compact-styles')
</head>
<body>
    <div class="inv-doc-header">
        <p class="inv-doc-title">ALOKASI BIAYA TAMBAHAN PEMBELIAN (LANDED COST)</p>
        <p class="inv-doc-subtitle">{{ $doc->business?->name }} — {{ $doc->outlet?->name }} | No.: <strong>{{ $doc->landed_cost_number }}</strong> | Metode: {{ $doc->allocation_method?->label() }}</p>
    </div>
    @include('pdf.partials.inventory-compact-footer', ['footerLabel' => $doc->business?->name])

    <table class="info-table bordered">
        <tr>
            <td><strong>Vendor/Ekspedisi:</strong> {{ $doc->vendor_name ?: '-' }}</td>
            <td><strong>No. Ref Tagihan:</strong> {{ $doc->reference_number ?: '-' }}</td>
            <td><strong>Tanggal Efektif:</strong> {{ $doc->effective_date?->format('d/m/Y') }}</td>
            <td><strong>Status:</strong> {{ $doc->status?->label() }}</td>
        </tr>
    </table>

    <div class="inv-section-title">Rincian Biaya Tambahan</div>
    <table class="items-table">
        <thead><tr><th>Jenis Biaya</th><th>Keterangan</th><th class="text-right">Nominal</th></tr></thead>
        <tbody>
            @foreach ($doc->charges as $c)
                <tr>
                    <td>{{ $c->charge_type?->label() }}</td>
                    <td>{{ $c->description }}</td>
                    <td class="text-right">Rp {{ number_format((float) $c->amount, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2" class="text-right"><strong>Total Biaya Tambahan</strong></td>
                <td class="text-right"><strong>Rp {{ number_format((float) $doc->total_charge_amount, 0, ',', '.') }}</strong></td>
            </tr>
        </tfoot>
    </table>

    <div class="inv-section-title">Hasil Alokasi per Item (Kapitalisasi HPP vs Varians Stok Terjual)</div>
    <table class="items-table">
        <thead>
            <tr>
                <th>Surat Jalan (GR)</th>
                <th>Item</th>
                <th class="text-right">Qty GR</th>
                <th class="text-right">Alokasi</th>
                <th class="text-right">Qty Sisa (Kapitalisasi)</th>
                <th class="text-right">Kapitalisasi (Non-P&amp;L)</th>
                <th class="text-right">Varians HPP (OPEX/COGS)</th>
                <th class="text-right">HPP Lama → Baru</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc->allocations as $a)
                <tr>
                    <td>{{ $a->goodsReceipt?->receipt_number }}</td>
                    <td>{{ $a->inventoryItem?->name }}</td>
                    <td class="text-right">{{ number_format((float) $a->received_inventory_qty, 2, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $a->allocated_amount, 0, ',', '.') }}</td>
                    <td class="text-right">{{ number_format((float) $a->qty_capitalized, 2, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $a->capitalized_amount, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $a->expensed_variance_amount, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $a->old_average_cost, 0, ',', '.') }} → Rp {{ number_format((float) $a->new_average_cost, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="5" class="text-right"><strong>Total</strong></td>
                <td class="text-right"><strong>Rp {{ number_format((float) $doc->total_capitalized_amount, 0, ',', '.') }}</strong></td>
                <td class="text-right"><strong>Rp {{ number_format((float) $doc->total_expensed_variance_amount, 0, ',', '.') }}</strong></td>
                <td></td>
            </tr>
        </tfoot>
    </table>
</body>
</html>
