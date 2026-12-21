<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Bukti Konversi Stok - {{ $data->conversion_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1e293b; }
        .header { border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 14px; }
        .title { font-size: 16px; font-weight: bold; margin: 0; }
        .subtitle { font-size: 11px; color: #64748b; margin-top: 2px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .meta td { padding: 3px 6px; vertical-align: top; }
        .meta .label { color: #64748b; width: 18%; }
        .meta .value { font-weight: 600; width: 32%; }
        .section-title { font-size: 12px; font-weight: bold; color: #0f172a; margin: 14px 0 6px; }
        .yield-banner { border: 1px solid #cbd5e1; border-radius: 4px; padding: 6px 10px; margin-bottom: 10px; font-size: 10.5px; }
        .yield-ok { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
        .yield-under { background: #eff6ff; border-color: #bfdbfe; color: #1e40af; }
        .yield-over { background: #fffbeb; border-color: #fde68a; color: #92400e; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.items th, table.items td { border: 1px solid #cbd5e1; padding: 6px; text-align: left; }
        table.items th { background: #f1f5f9; font-weight: bold; font-size: 10px; }
        .text-right { text-align: right; }
        .signatures { width: 100%; margin-top: 32px; border-collapse: collapse; }
        .signatures td { width: 33.3%; text-align: center; vertical-align: top; }
        .sig-space { height: 55px; }
    </style>
</head>
<body>
    @php
        $statusVal = is_object($data->status) ? $data->status->value : (string) $data->status;
        $initiationVal = is_object($data->initiation_type) ? $data->initiation_type->value : (string) ($data->initiation_type ?? 'push');
        $isPull = $initiationVal === 'pull';
        $isPickingList = $statusVal === 'requested';
        $showHpp = (bool) ($canViewHpp ?? false) && ! $isPickingList;
        $hasItemAdjustment = $isPull && $data->items->contains(fn ($i) => ($i->requested_source_qty !== null && abs((float) $i->requested_source_qty - (float) $i->source_qty) > 0.0001) || ($i->requested_target_qty !== null && abs((float) $i->requested_target_qty - (float) $i->target_qty) > 0.0001));
        $hasLineAdjustment = $isPull && $data->lines->contains(fn ($l) => $l->qty_requested !== null && abs((float) $l->qty_requested - (float) $l->qty) > 0.0001);
        $convType = $data->conversion_type instanceof \App\Enums\StockConversionType
            ? $data->conversion_type
            : (\App\Enums\StockConversionType::tryFrom((string) ($data->conversion_type ?? 'one_to_one')) ?? \App\Enums\StockConversionType::ONE_TO_ONE);
        $isOneToOne = $convType === \App\Enums\StockConversionType::ONE_TO_ONE;
        $isOneToMany = $convType === \App\Enums\StockConversionType::ONE_TO_MANY;
        $allocMethod = $data->allocation_method instanceof \App\Enums\StockConversionAllocationMethod
            ? $data->allocation_method
            : \App\Enums\StockConversionAllocationMethod::tryFrom((string) ($data->allocation_method ?? ''));
        $sourceLines = $data->lines->filter(fn ($l) => ($l->role instanceof \BackedEnum ? $l->role->value : $l->role) === 'source')->values();
        $targetLines = $data->lines->filter(fn ($l) => ($l->role instanceof \BackedEnum ? $l->role->value : $l->role) === 'target')->values();
    @endphp

    <div class="header">
        <p class="title">{{ $isPickingList ? 'FORMULIR PERMINTAAN & PICKING LIST KONVERSI STOK' : ($isPull ? 'BUKTI KONVERSI STOK (REQUEST)' : 'BUKTI KONVERSI STOK') }}</p>
        <p class="subtitle">{{ $business?->name ?? 'Sollu App' }} &bull; No. Dokumen: {{ $data->conversion_number }} &bull; {{ $convType->label() }}</p>
    </div>

    <table class="meta">
        <tr>
            <td class="label">Tanggal</td>
            <td class="value">{{ $data->created_at?->format('d M Y H:i') }}</td>
            <td class="label">Status</td>
            <td class="value">{{ $data->status->label() }}</td>
        </tr>
        <tr>
            <td class="label">Outlet Asal</td>
            <td class="value">{{ $data->fromOutlet?->name ?? '-' }}</td>
            <td class="label">Outlet Tujuan</td>
            <td class="value">{{ $data->toOutlet?->name ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">Alur Dokumen</td>
            <td class="value">{{ $data->conversion_mode->label() }}</td>
            <td class="label">Inisiasi</td>
            <td class="value">{{ $isPull ? 'Permintaan Stok (Request)' : 'Kirim Stok (Push)' }}</td>
        </tr>
        <tr>
            <td class="label">Dibuat Oleh</td>
            <td class="value" colspan="3">{{ $data->creator?->name ?? '-' }}</td>
        </tr>
        @if($isOneToMany && $allocMethod)
        <tr>
            <td class="label">Metode Alokasi HPP</td>
            <td class="value" colspan="3">{{ $allocMethod->label() }}</td>
        </tr>
        @endif
        @if($data->notes)
        <tr>
            <td class="label">Catatan</td>
            <td class="value" colspan="3">{{ $data->notes }}</td>
        </tr>
        @endif
    </table>

    @if($isOneToMany && $data->yield_percentage !== null)
        @php
            $yp = (float) $data->yield_percentage;
            $yieldClass = $yp > 100.5 ? 'yield-over' : ($yp < 99.5 ? 'yield-under' : 'yield-ok');
            $yieldText = $yp > 100.5
                ? 'Peringatan: Total hasil pecahan melebihi estimasi sumber (' . number_format($yp, 2, ',', '.') . '%).'
                : ($yp < 99.5
                    ? 'Total hasil pecahan ' . number_format($yp, 2, ',', '.') . '% dari estimasi sumber (susut normal terserap proporsional).'
                    : 'Total hasil pecahan pas 100% (' . number_format($yp, 2, ',', '.') . '%) sesuai estimasi sumber.');
        @endphp
        <div class="yield-banner {{ $yieldClass }}">
            <strong>Ringkasan Rasio Hasil:</strong> {{ $yieldText }}
        </div>
    @endif

    @if($isOneToOne)
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 4%;">#</th>
                    <th style="width: {{ $showHpp ? '24%' : '36%' }};">Barang Sumber</th>
                    <th class="text-right" style="width: {{ $showHpp ? '11%' : '12%' }};">{{ $isPickingList ? 'Qty Diminta' : 'Qty Keluar' }}</th>
                    @if($showHpp)
                        <th class="text-right" style="width: 13%;">Total HPP</th>
                    @endif
                    <th style="width: {{ $showHpp ? '24%' : '36%' }};">Barang Tujuan</th>
                    <th class="text-right" style="width: {{ $showHpp ? '11%' : '12%' }};">{{ $isPickingList ? 'Qty Diminta / Cek' : 'Qty Hasil' }}</th>
                    @if($showHpp)
                        <th class="text-right" style="width: 13%;">HPP / Unit</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($data->items as $idx => $item)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $item->sourceInventoryItem?->name ?? '-' }}</strong><br>
                        <small>Kode: {{ $item->sourceInventoryItem?->sku ?? $item->sourceInventoryItem?->productItem?->product?->code ?? '-' }}</small>
                        @if($item->fulfillment_note)
                            <br><small style="color: #92400e;">Catatan Gudang: {{ $item->fulfillment_note }}</small>
                        @endif
                    </td>
                    <td class="text-right">
                        {{ $item->source_qty_formatted }} {{ $item->sourceInventoryItem?->uom?->code ?? '' }}
                        @if($hasItemAdjustment && $item->requested_source_qty !== null && abs((float) $item->requested_source_qty - (float) $item->source_qty) > 0.0001)
                            <br><small style="color: #64748b;">Minta: {{ $item->requested_source_qty_formatted }}</small>
                        @endif
                    </td>
                    @if($showHpp)
                        <td class="text-right">Rp {{ number_format((float) ($item->total_source_cost ?? 0), 0, ',', '.') }}</td>
                    @endif
                    <td>
                        <strong>{{ $item->targetInventoryItem?->name ?? '-' }}</strong><br>
                        <small>Kode: {{ $item->targetInventoryItem?->sku ?? $item->targetInventoryItem?->productItem?->product?->code ?? '-' }}</small>
                    </td>
                    <td class="text-right">
                        @if($isPickingList)
                            {{ $item->requested_target_qty_formatted ?? $item->target_qty_formatted }} {{ $item->targetInventoryItem?->uom?->code ?? '' }}
                            <br><small style="color: #64748b;">[ &nbsp; ] _______</small>
                        @else
                            {{ $item->qty_received > 0 ? $item->qty_received_formatted : $item->target_qty_formatted }}
                            {{ $item->targetInventoryItem?->uom?->code ?? '' }}
                            @if($hasItemAdjustment && $item->requested_target_qty !== null && abs((float) $item->requested_target_qty - (float) $item->target_qty) > 0.0001)
                                <br><small style="color: #64748b;">Minta: {{ $item->requested_target_qty_formatted }}</small>
                            @endif
                            @if($item->qty_difference > 0)
                                <br><small style="color: #dc2626;">Selisih: -{{ $item->qty_difference_formatted }}</small>
                            @endif
                        @endif
                    </td>
                    @if($showHpp)
                        <td class="text-right">Rp {{ number_format((float) ($item->target_unit_cost ?? 0), 0, ',', '.') }}</td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <div class="section-title">1. Barang Sumber (Stok Keluar)</div>
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 5%;">#</th>
                    <th style="width: {{ $showHpp ? '47%' : '75%' }};">Nama Barang</th>
                    <th class="text-right" style="width: {{ $showHpp ? '16%' : '20%' }};">{{ $isPickingList ? 'Qty Diminta / Cek' : 'Qty Keluar' }}</th>
                    @if($showHpp)
                        <th class="text-right" style="width: 16%;">HPP / Unit</th>
                        <th class="text-right" style="width: 16%;">Total HPP</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($sourceLines as $idx => $line)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $line->inventoryItem?->name ?? '-' }}</strong><br>
                        <small>Kode: {{ $line->inventoryItem?->sku ?? $line->inventoryItem?->productItem?->product?->code ?? '-' }}</small>
                        @if($line->fulfillment_note)
                            <br><small style="color: #92400e;">Catatan Gudang: {{ $line->fulfillment_note }}</small>
                        @endif
                    </td>
                    <td class="text-right">
                        @if($isPickingList)
                            {{ $line->qty_requested_formatted ?? $line->qty_formatted }} {{ $line->inventoryItem?->uom?->code ?? '' }}
                            <br><small style="color: #64748b;">[ &nbsp; ] _______</small>
                        @else
                            {{ $line->qty_formatted }} {{ $line->inventoryItem?->uom?->code ?? '' }}
                            @if($hasLineAdjustment && $line->qty_requested !== null && abs((float) $line->qty_requested - (float) $line->qty) > 0.0001)
                                <br><small style="color: #64748b;">Minta: {{ $line->qty_requested_formatted }}</small>
                            @endif
                        @endif
                    </td>
                    @if($showHpp)
                        <td class="text-right">Rp {{ number_format((float) ($line->unit_cost ?? 0), 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format((float) ($line->total_cost ?? 0), 0, ',', '.') }}</td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>

        <div class="section-title">2. Barang Tujuan (Stok Masuk)</div>
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 5%;">#</th>
                    <th style="width: {{ $isOneToMany ? ($showHpp ? '31%' : '51%') : ($showHpp ? '47%' : '75%') }};">Nama Barang</th>
                    @if($isOneToMany)
                        <th class="text-right" style="width: 12%;">Faktor</th>
                        <th class="text-right" style="width: 10%;">Porsi</th>
                    @endif
                    <th class="text-right" style="width: {{ $showHpp ? '14%' : '22%' }};">Qty Hasil</th>
                    @if($showHpp)
                        <th class="text-right" style="width: 14%;">HPP / Unit</th>
                        <th class="text-right" style="width: 14%;">Total HPP</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($targetLines as $idx => $line)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $line->inventoryItem?->name ?? '-' }}</strong><br>
                        <small>Kode: {{ $line->inventoryItem?->sku ?? $line->inventoryItem?->productItem?->product?->code ?? '-' }}</small>
                    </td>
                    @if($isOneToMany)
                        <td class="text-right">{{ $line->conversion_factor ? ('1 : ' . rtrim(rtrim(number_format((float) $line->conversion_factor, 4, ',', '.'), '0'), ',')) : '-' }}</td>
                        <td class="text-right">{{ $line->cost_allocation_ratio !== null ? number_format((float) $line->cost_allocation_ratio * 100, 1, ',', '.') . '%' : '-' }}</td>
                    @endif
                    <td class="text-right">
                        @if($isPickingList)
                            {{ $line->qty_requested_formatted ?? $line->qty_formatted }} {{ $line->inventoryItem?->uom?->code ?? '' }}
                        @else
                            {{ $line->qty_received > 0 ? $line->qty_received_formatted : $line->qty_formatted }}
                            {{ $line->inventoryItem?->uom?->code ?? '' }}
                            @if($hasLineAdjustment && $line->qty_requested !== null && abs((float) $line->qty_requested - (float) $line->qty) > 0.0001)
                                <br><small style="color: #64748b;">Minta: {{ $line->qty_requested_formatted }}</small>
                            @endif
                            @if($line->qty_difference > 0)
                                <br><small style="color: #dc2626;">Selisih: -{{ $line->qty_difference_formatted }}</small>
                            @endif
                        @endif
                    </td>
                    @if($showHpp)
                        <td class="text-right">Rp {{ number_format((float) ($line->unit_cost ?? 0), 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format((float) ($line->total_cost ?? 0), 0, ',', '.') }}</td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="signatures">
        <tr>
            <td>
                Dibuat Oleh,
                <div class="sig-space"></div>
                <strong>({{ $data->creator?->name ?? '....................' }})</strong>
            </td>
            <td>
                Disetujui / Diterapkan,
                <div class="sig-space"></div>
                <strong>({{ $data->approver?->name ?? '....................' }})</strong>
            </td>
            <td>
                Diterima Oleh,
                <div class="sig-space"></div>
                <strong>({{ $data->receiver?->name ?? '....................' }})</strong>
            </td>
        </tr>
    </table>
</body>
</html>
