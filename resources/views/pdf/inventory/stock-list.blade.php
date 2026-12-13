<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Stok Inventori</title>
    <style>
        body { font-family: sans-serif; font-size: 10.5px; color: #333; }
        .table-data { width: 100%; border-collapse: collapse; margin-top: 12px; }
        .table-data th, .table-data td { border: 1px solid #ddd; padding: 5px 6px; text-align: left; vertical-align: top; }
        .table-data th { background-color: #f8f9fa; font-weight: bold; font-size: 10px; }
        .table-data tfoot td { background-color: #f8f9fa; font-weight: bold; border-top: 2px solid #ccc; }
        .text-right { text-align: right !important; }
        .text-center { text-align: center !important; }
        .item-title { font-weight: bold; color: #111827; }
        .item-sku { font-family: monospace; font-size: 9.5px; color: #374151; white-space: nowrap; }
        .sub-note { font-size: 9px; color: #6b7280; margin-top: 2px; }
        .badge { display: inline-block; padding: 2px 5px; border-radius: 3px; font-size: 9px; font-weight: bold; }
        .badge-success { background-color: #d4edda; color: #155724; }
        .badge-warning { background-color: #fff3cd; color: #856404; }
        .badge-danger { background-color: #f8d7da; color: #721c24; }
    </style>
</head>
<body>
    @include('pdf.partials.header', [
        'business' => $business ?? null,
        'outlet' => $outlet ?? null,
        'title' => 'LAPORAN STOK INVENTORI',
        'subtitle' => (!empty($isMultiOutletMode) ? 'Ringkasan Semua Outlet • ' : '') . 'Tanggal: ' . now()->format('d M Y H:i')
    ])

    @php
        $totalAssetValue = 0;
        $multiMode = !empty($isMultiOutletMode);
    @endphp

    <table class="table-data">
        <thead>
            <tr>
                <th class="text-center" style="width: 26px;">No</th>
                <th>SKU</th>
                <th>Nama Barang</th>
                <th>Kategori</th>
                @if($multiMode)
                    <th>Sebaran Cabang</th>
                    <th class="text-right">Total Stok</th>
                @else
                    <th class="text-right">Min. Stok</th>
                    <th class="text-right">Stok Saat Ini</th>
                @endif
                @if(!empty($canViewCost))
                    <th class="text-right">Harga Beli Terakhir</th>
                    <th class="text-right">HPP (Rata-rata)</th>
                    <th class="text-right">Total Nilai Stok</th>
                @endif
                <th class="text-center">Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($stocks as $index => $stock)
                @php
                    $row = is_array($stock) ? (object) $stock : $stock;
                    $currentStock = (float) ($row->current_stock ?? 0);
                    $minStock = (float) ($row->minimum_stock ?? 0);
                    $outCount = (int) ($row->out_of_stock_outlets_count ?? 0);
                    $lowCount = (int) ($row->low_stock_outlets_count ?? 0);
                    $outletCount = (int) ($row->outlet_count ?? 1);

                    if ($multiMode) {
                        $statusBadge = ($currentStock <= 0 || $outCount > 0)
                            ? ['class' => 'badge-danger', 'label' => $currentStock <= 0 ? 'Habis' : 'Ada Habis']
                            : ($lowCount > 0
                                ? ['class' => 'badge-warning', 'label' => 'Ada Menipis']
                                : ['class' => 'badge-success', 'label' => 'Aman']);
                    } else {
                        $statusBadge = $currentStock <= 0
                            ? ['class' => 'badge-danger', 'label' => 'Habis']
                            : ($currentStock <= $minStock
                                ? ['class' => 'badge-warning', 'label' => 'Menipis']
                                : ['class' => 'badge-success', 'label' => 'Aman']);
                    }

                    if (!empty($canViewCost)) {
                        $totalAssetValue += (float) ($row->total_value ?? 0);
                    }
                @endphp
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>
                        <span class="item-sku">{{ !empty($row->sku) ? $row->sku : '-' }}</span>
                    </td>
                    <td>
                        <div class="item-title">{{ $row->item_name }}</div>
                        @if(($row->item_type ?? null) === 'raw_material')
                            <div class="sub-note">Bahan Baku</div>
                        @endif
                    </td>
                    <td>{{ $row->category_name ?: '-' }}</td>
                    @if($multiMode)
                        <td>
                            <strong>{{ $outletCount }} Cabang</strong>
                            @if($outCount > 0 || $lowCount > 0)
                                <div class="sub-note">
                                    {{ collect([$outCount > 0 ? "{$outCount} Habis" : null, $lowCount > 0 ? "{$lowCount} Menipis" : null])->filter()->implode(', ') }}
                                </div>
                            @else
                                <div class="sub-note">Semua aman</div>
                            @endif
                        </td>
                        <td class="text-right">{{ $row->current_stock_formatted ?? number_format($currentStock, 2) }} {{ $row->uom }}</td>
                    @else
                        <td class="text-right">{{ $row->minimum_stock_formatted ?? number_format($minStock, 2) }} {{ $row->uom }}</td>
                        <td class="text-right">{{ $row->current_stock_formatted ?? number_format($currentStock, 2) }} {{ $row->uom }}</td>
                    @endif
                    @if(!empty($canViewCost))
                        <td class="text-right">
                            {{ ($row->last_purchase_cost ?? null) !== null ? 'Rp ' . number_format((float) $row->last_purchase_cost, 0, ',', '.') : '-' }}
                        </td>
                        <td class="text-right">
                            {{ (float) ($row->average_cost ?? 0) > 0 ? 'Rp ' . number_format((float) $row->average_cost, 0, ',', '.') : '-' }}
                        </td>
                        <td class="text-right">
                            Rp {{ number_format((float) ($row->total_value ?? 0), 0, ',', '.') }}
                        </td>
                    @endif
                    <td class="text-center">
                        <span class="badge {{ $statusBadge['class'] }}">{{ $statusBadge['label'] }}</span>
                    </td>
                </tr>
            @endforeach

            @if(count($stocks) == 0)
                <tr>
                    <td colspan="{{ !empty($canViewCost) ? 10 : 7 }}" class="text-center">Tidak ada data stok.</td>
                </tr>
            @endif
        </tbody>
        @if(!empty($canViewCost) && count($stocks) > 0)
            <tfoot>
                <tr>
                    <td colspan="8" class="text-right">Total Nilai Stok</td>
                    <td class="text-right">Rp {{ number_format($totalAssetValue, 0, ',', '.') }}</td>
                    <td></td>
                </tr>
            </tfoot>
        @endif
    </table>
</body>
</html>
