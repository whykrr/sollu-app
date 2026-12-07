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
        table.items { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.items th, table.items td { border: 1px solid #cbd5e1; padding: 6px; text-align: left; }
        table.items th { background: #f1f5f9; font-weight: bold; font-size: 10px; }
        .text-right { text-align: right; }
        .signatures { width: 100%; margin-top: 32px; border-collapse: collapse; }
        .signatures td { width: 33.3%; text-align: center; vertical-align: top; }
        .sig-space { height: 55px; }
    </style>
</head>
<body>
    <div class="header">
        <p class="title">BUKTI KONVERSI STOK</p>
        <p class="subtitle">{{ $business?->name ?? 'Sollu App' }} &bull; No. Dokumen: {{ $data->conversion_number }}</p>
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
            <td class="label">Dibuat Oleh</td>
            <td class="value">{{ $data->creator?->name ?? '-' }}</td>
        </tr>
        @if($data->notes)
        <tr>
            <td class="label">Catatan</td>
            <td class="value" colspan="3">{{ $data->notes }}</td>
        </tr>
        @endif
    </table>

    @php
        $showHpp = (bool) ($canViewHpp ?? false);
    @endphp
    <table class="items">
        <thead>
            <tr>
                <th style="width: 4%;">#</th>
                <th style="width: {{ $showHpp ? '24%' : '36%' }};">Barang Sumber</th>
                <th class="text-right" style="width: {{ $showHpp ? '11%' : '12%' }};">Qty Keluar</th>
                @if($showHpp)
                    <th class="text-right" style="width: 13%;">Total HPP</th>
                @endif
                <th style="width: {{ $showHpp ? '24%' : '36%' }};">Barang Tujuan</th>
                <th class="text-right" style="width: {{ $showHpp ? '11%' : '12%' }};">Qty Hasil</th>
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
                </td>
                <td class="text-right">{{ $item->source_qty_formatted }} {{ $item->sourceInventoryItem?->uom?->code ?? '' }}</td>
                @if($showHpp)
                    <td class="text-right">Rp {{ number_format((float) ($item->total_source_cost ?? 0), 0, ',', '.') }}</td>
                @endif
                <td>
                    <strong>{{ $item->targetInventoryItem?->name ?? '-' }}</strong><br>
                    <small>Kode: {{ $item->targetInventoryItem?->sku ?? $item->targetInventoryItem?->productItem?->product?->code ?? '-' }}</small>
                </td>
                <td class="text-right">
                    {{ $item->qty_received > 0 ? $item->qty_received_formatted : $item->target_qty_formatted }}
                    {{ $item->targetInventoryItem?->uom?->code ?? '' }}
                    @if($item->qty_difference > 0)
                        <br><small style="color: #dc2626;">Selisih: -{{ $item->qty_difference_formatted }}</small>
                    @endif
                </td>
                @if($showHpp)
                    <td class="text-right">Rp {{ number_format((float) ($item->target_unit_cost ?? 0), 0, ',', '.') }}</td>
                @endif
            </tr>
            @endforeach
        </tbody>
    </table>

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
