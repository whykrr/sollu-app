<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Stock Opname {{ $data->opname_number }}</title>
    @include('pdf.partials.inventory-compact-styles')
    <style>
        .label { font-weight: bold; width: 115px; }
        .summary-box { float: right; width: 250px; margin-top: 6px; border: 0.75px solid #cbd5e1; padding: 4px 6px; font-size: 8px; page-break-inside: avoid; }
        .summary-box table { width: 100%; border-collapse: collapse; }
        .summary-box td { padding: 1.5px 0; }
        .text-red { color: #dc3545; }
        .text-green { color: #28a745; }
        .text-gray { color: #6c757d; }
    </style>
</head>
<body>
    @php
        $isBlind = (bool) ($isBlindMasked ?? false);
        $showHpp = (bool) ($canViewHpp ?? false) && ! $isBlind;
        $hasLiveDrift = ! $isBlind && $data->items->contains(fn ($it) => abs((float) ($it->concurrent_movement_delta ?? 0)) > 0.0001 || abs((float) ($it->late_pre_count_delta ?? 0)) > 0.0001);
        $statusLabel = $data->status instanceof \App\Enums\StockOpnameStatus
            ? $data->status->label()
            : (string) $data->status;
        $modeLabel = $data->opname_mode instanceof \App\Enums\StockOpnameMode
            ? $data->opname_mode->label()
            : 'Opname Terkelola';
    @endphp

    @include('pdf.partials.header', [
        'business' => $business ?? null,
        'outlet' => $outlet ?? null,
        'title' => $isBlind ? 'LEMBAR KERJA STOCK OPNAME (BLIND COUNT)' : 'DOKUMEN STOCK OPNAME',
        'subtitle' => 'No: ' . $data->opname_number,
        'compact' => true,
    ])
    @include('pdf.partials.inventory-compact-footer', ['business' => $business ?? null])

    <table class="header-info">
        <tr>
            <td class="label">Tanggal Dibuat</td>
            <td>: {{ $data->created_at?->format('d M Y H:i') ?? '-' }}</td>
            <td class="label">Status</td>
            <td>: {{ $statusLabel }}</td>
        </tr>
        <tr>
            <td class="label">Mode Opname</td>
            <td>: {{ $modeLabel }}{{ $data->is_blind_count ? ' (Blind Count)' : '' }}</td>
            <td class="label">Outlet</td>
            <td>: {{ $data->outlet?->name ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">Dibuat Oleh</td>
            <td>: {{ $data->creator?->name ?? '-' }}</td>
            <td class="label">
                @if($data->status === \App\Enums\StockOpnameStatus::Rejected)
                    Ditolak Oleh
                @elseif($data->status === \App\Enums\StockOpnameStatus::Voided)
                    Dibatalkan Oleh
                @else
                    Disetujui Oleh
                @endif
            </td>
            <td>
                : @if($data->status === \App\Enums\StockOpnameStatus::Rejected)
                    {{ $data->rejector?->name ?? '-' }}
                @elseif($data->status === \App\Enums\StockOpnameStatus::Voided)
                    {{ $data->voidedBy?->name ?? '-' }}
                @else
                    {{ $data->approver?->name ?? '-' }}
                @endif
            </td>
        </tr>
        <tr>
            <td class="label">Catatan</td>
            <td colspan="3">: {{ $data->notes ?: '-' }}</td>
        </tr>
        @if($data->status === \App\Enums\StockOpnameStatus::Rejected && $data->rejection_reason)
        <tr>
            <td class="label">Alasan Penolakan</td>
            <td colspan="3">: {{ $data->rejection_reason }}</td>
        </tr>
        @endif
        @if($data->status === \App\Enums\StockOpnameStatus::Voided && $data->void_reason)
        <tr>
            <td class="label">Alasan Void</td>
            <td colspan="3">: {{ $data->void_reason }}</td>
        </tr>
        @endif
    </table>

    <table class="table-data">
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Barang</th>
                <th>SKU</th>
                <th>Satuan</th>
                @if(! $isBlind)
                    <th class="text-right">Stok Sistem</th>
                @endif
                @if($hasLiveDrift)
                    <th class="text-right">Mutasi Berjalan</th>
                @endif
                <th class="text-right">Stok Fisik</th>
                @if(! $isBlind)
                    <th class="text-right">Selisih</th>
                @endif
                @if($showHpp)
                    <th class="text-right">HPP</th>
                    <th class="text-right">Dampak Nilai</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @php
                $cocok = 0;
                $berselisih = 0;
                $totalSurplus = 0.0;
                $totalShortage = 0.0;
                $netImpact = 0.0;
            @endphp
            @foreach($data->items as $index => $item)
                @php
                    $hasActual = $item->actual_qty !== null;
                    $selisih = $hasActual ? (float) ($item->difference_qty ?? 0) : 0.0;
                    if (! $isBlind && $hasActual) {
                        if (abs($selisih) <= 0.0001) $cocok++;
                        else $berselisih++;

                        if ($selisih > 0.0001) $totalSurplus += $selisih;
                        elseif ($selisih < -0.0001) $totalShortage += abs($selisih);
                    }
                    $unitCost = (float) ($item->unit_cost_applied ?? $item->estimated_unit_cost ?? 0);
                    $impact = (float) ($item->financial_impact ?? 0);
                    if ($showHpp && $hasActual) {
                        $netImpact += $impact;
                    }
                @endphp
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>{{ $item->inventoryItem?->name ?? '-' }}</td>
                    <td>{{ $item->inventoryItem?->productItem?->sku ?: '-' }}</td>
                    <td>{{ $item->inventoryItem?->uom?->name ?? '-' }}</td>
                    @if(! $isBlind)
                        <td class="text-right">{{ number_format((float) $item->system_qty, 2) }}</td>
                    @endif
                    @if($hasLiveDrift)
                        <td class="text-right">
                            {{ number_format((float) ($item->concurrent_movement_delta ?? 0) + (float) ($item->late_pre_count_delta ?? 0), 2) }}
                        </td>
                    @endif
                    <td class="text-right">{{ $hasActual ? number_format((float) $item->actual_qty, 2) : '' }}</td>
                    @if(! $isBlind)
                        <td class="text-right">
                            @if(! $hasActual)
                                <span class="text-gray">-</span>
                            @elseif($selisih > 0.0001)
                                <span class="text-green">+{{ number_format($selisih, 2) }}</span>
                            @elseif($selisih < -0.0001)
                                <span class="text-red">{{ number_format($selisih, 2) }}</span>
                            @else
                                <span class="text-gray">0.00</span>
                            @endif
                        </td>
                    @endif
                    @if($showHpp)
                        <td class="text-right">Rp {{ number_format($unitCost, 0, ',', '.') }}</td>
                        <td class="text-right">
                            @if($impact > 0)
                                <span class="text-green">+Rp {{ number_format($impact, 0, ',', '.') }}</span>
                            @elseif($impact < 0)
                                <span class="text-red">-Rp {{ number_format(abs($impact), 0, ',', '.') }}</span>
                            @else
                                <span class="text-gray">Rp 0</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="summary-box">
        <table>
            <tr>
                <td><strong>Total Barang</strong></td>
                <td class="text-right">{{ $data->items->count() }}</td>
            </tr>
            @if(! $isBlind)
            <tr>
                <td><strong>Barang Cocok</strong></td>
                <td class="text-right">{{ $cocok }}</td>
            </tr>
            <tr>
                <td><strong>Barang Berselisih</strong></td>
                <td class="text-right">{{ $berselisih }}</td>
            </tr>
            <tr>
                <td><strong>Total Surplus</strong></td>
                <td class="text-right text-green">+{{ number_format($totalSurplus, 2) }}</td>
            </tr>
            <tr>
                <td><strong>Total Defisit</strong></td>
                <td class="text-right text-red">-{{ number_format($totalShortage, 2) }}</td>
            </tr>
            @endif
            @if($showHpp)
            <tr>
                <td><strong>Dampak Nilai Bersih</strong></td>
                <td class="text-right {{ $netImpact > 0 ? 'text-green' : ($netImpact < 0 ? 'text-red' : 'text-gray') }}">
                    {{ $netImpact < 0 ? '-' : '' }}Rp {{ number_format(abs($netImpact), 0, ',', '.') }}
                </td>
            </tr>
            @endif
        </table>
    </div>
</body>
</html>
