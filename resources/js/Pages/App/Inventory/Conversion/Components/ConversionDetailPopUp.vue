<template>
    <div>
        <div v-if="isLoading" class="space-y-2 animate-pulse">
            <div class="grid grid-cols-2 gap-2">
                <div class="h-12 bg-slate-200 rounded"></div>
                <div class="h-12 bg-slate-200 rounded"></div>
                <div class="h-12 bg-slate-200 rounded"></div>
                <div class="h-12 bg-slate-200 rounded"></div>
            </div>
            <div class="h-36 bg-slate-200 rounded"></div>
        </div>

        <div v-else-if="conversion" class="space-y-3">
            <!-- Conditional DocumentProgressStepper (Rule 04) -->
            <DocumentProgressStepper
                v-if="showProgressStepper"
                :steps="stepperSteps"
                :current-step="currentStepperStep"
                :is-voided="conversion.status === $enums.StockConversionStatus.Voided"
                :void-info="{
                    voided_at: conversion.voided_at,
                    voided_by: conversion.voided_by,
                    void_reason: conversion.void_reason,
                }"
                :is-rejected="conversion.status === $enums.StockConversionStatus.Rejected"
                :reject-info="{
                    rejected_at: conversion.rejected_at || conversion.approved_at,
                    rejected_by: conversion.rejector || conversion.approver,
                    notes: conversion.rejection_reason || conversion.notes,
                }"
            />

            <!-- Header Info Card -->
            <div
                class="grid grid-cols-2 gap-2 text-sm bg-slate-50/50 p-3 rounded-lg border border-slate-200"
            >
                <div>
                    <p class="text-xs text-slate-500">Nomor Dokumen</p>
                    <p class="font-bold text-slate-800">{{ conversion.conversion_number }}</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Status</p>
                    <div class="flex flex-wrap items-center gap-1 mt-0.5">
                        <span
                            class="badge"
                            :class="
                                getColor('StockConversionStatus', conversion.status) || 'badge-gray'
                            "
                        >
                            {{ getLabel('StockConversionStatus', conversion.status) }}
                        </span>
                        <span v-if="isPullRequest" class="badge badge-info text-[10px]">
                            Request
                        </span>
                    </div>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Outlet Asal</p>
                    <p class="text-slate-700 font-medium">
                        {{ conversion.from_outlet?.name || '-' }}
                    </p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Outlet Tujuan</p>
                    <p class="text-slate-700 font-medium">
                        {{ conversion.to_outlet?.name || '-' }}
                    </p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Alur Dokumen</p>
                    <span
                        class="badge text-[11px]"
                        :class="getColor('StockConversionMode', conversion.conversion_mode)"
                    >
                        {{ getLabel('StockConversionMode', conversion.conversion_mode) }}
                    </span>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Tipe Konversi</p>
                    <div class="flex flex-wrap items-center gap-1 mt-0.5">
                        <span
                            class="badge text-[11px]"
                            :class="
                                getColor(
                                    'StockConversionType',
                                    conversion.conversion_type || 'one_to_one'
                                ) || 'badge-gray'
                            "
                        >
                            {{
                                getLabel(
                                    'StockConversionType',
                                    conversion.conversion_type || 'one_to_one'
                                )
                            }}
                        </span>
                        <span
                            v-if="
                                conversion.conversion_type === 'one_to_many' &&
                                conversion.allocation_method
                            "
                            class="badge badge-info text-[11px]"
                        >
                            {{
                                getLabel(
                                    'StockConversionAllocationMethod',
                                    conversion.allocation_method
                                )
                            }}
                        </span>
                    </div>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Tanggal Dibuat</p>
                    <p class="text-slate-700">{{ formatDateTimeSimple(conversion.created_at) }}</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Dibuat Oleh</p>
                    <p class="text-slate-700">{{ conversion.creator?.name || '-' }}</p>
                </div>
                <div v-if="conversion.approver">
                    <p class="text-xs text-slate-500">Disetujui / Diterapkan Oleh</p>
                    <p class="text-slate-700">
                        {{ conversion.approver.name }}
                        <span v-if="conversion.approved_at" class="text-xs text-slate-400">
                            ({{ formatDateTimeSimple(conversion.approved_at) }})
                        </span>
                    </p>
                </div>
                <div v-if="conversion.receiver" class="col-span-2">
                    <p class="text-xs text-slate-500">Diterima Oleh</p>
                    <p class="text-slate-700">
                        {{ conversion.receiver.name }}
                        <span v-if="conversion.received_at" class="text-xs text-slate-400">
                            ({{ formatDateTimeSimple(conversion.received_at) }})
                        </span>
                    </p>
                </div>
                <div v-if="conversion.notes" class="col-span-2 border-t border-slate-200 pt-2 mt-1">
                    <p class="text-xs text-slate-500">Catatan</p>
                    <p class="whitespace-pre-line text-slate-700 text-xs">{{ conversion.notes }}</p>
                </div>
            </div>

            <!-- Smart Yield Banner (One-to-Many) -->
            <div
                v-if="
                    conversion.conversion_type === 'one_to_many' &&
                    conversion.yield_percentage !== null &&
                    conversion.yield_percentage !== undefined
                "
                class="flex items-center justify-between gap-2 rounded-lg border px-3 py-2 text-xs"
                :class="yieldBannerClass"
            >
                <div class="flex items-center gap-2 font-medium">
                    <FontAwesomeIcon :icon="yieldBannerIcon" />
                    <span>{{ yieldBannerText }}</span>
                </div>
                <span class="font-bold shrink-0">
                    {{ Number(conversion.yield_percentage).toFixed(2) }}%
                </span>
            </div>

            <!-- Tabel Detail Read-Only (1-ke-1) -->
            <div v-if="!conversion.conversion_type || conversion.conversion_type === 'one_to_one'">
                <h4 class="font-bold text-xs text-slate-700 mb-1.5">Daftar Barang Konversi</h4>
                <DrawerTableContainer aria-label="Rincian barang konversi stok">
                    <table
                        class="w-full text-xs text-left border-collapse"
                        :class="showHppColumns ? 'min-w-[820px]' : 'min-w-[620px]'"
                    >
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 min-w-[200px]">Barang Sumber</th>
                                <th class="px-2.5 py-2 min-w-[100px] text-right">Qty Keluar</th>
                                <th
                                    v-if="showHppColumns"
                                    class="px-2.5 py-2 min-w-[125px] text-right"
                                >
                                    Total HPP
                                </th>
                                <th class="px-2.5 py-2 min-w-[200px]">Barang Tujuan</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Qty Target</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Qty Diterima</th>
                                <th
                                    v-if="showHppColumns"
                                    class="px-2.5 py-2 min-w-[125px] text-right"
                                >
                                    HPP / Unit
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="item in conversion.items"
                                :key="item.id"
                                class="align-top whitespace-nowrap hover:bg-slate-50/60"
                            >
                                <td class="px-2.5 py-2">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[200px] truncate"
                                        :title="item.source_inventory_item?.name"
                                    >
                                        {{ item.source_inventory_item?.name || '-' }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        Kode:
                                        {{
                                            item.source_inventory_item?.sku ||
                                            item.source_inventory_item?.product_item?.product
                                                ?.code ||
                                            '-'
                                        }}
                                        •
                                        {{ item.source_inventory_item?.uom?.code || 'Pcs' }}
                                    </div>
                                </td>
                                <td class="px-2.5 py-2 text-right font-semibold text-danger">
                                    -{{ item.source_qty_formatted }}
                                    <div
                                        v-if="
                                            item.requested_source_qty !== null &&
                                            item.requested_source_qty !== undefined &&
                                            Math.abs(
                                                Number(item.requested_source_qty) -
                                                    Number(item.source_qty)
                                            ) > 0.0001
                                        "
                                        class="text-[10px] font-normal text-slate-500"
                                    >
                                        Minta: {{ item.requested_source_qty_formatted }}
                                    </div>
                                    <div
                                        v-if="item.fulfillment_note"
                                        class="text-[10px] font-normal text-amber-700 italic max-w-[140px] truncate ml-auto"
                                        :title="item.fulfillment_note"
                                    >
                                        {{ item.fulfillment_note }}
                                    </div>
                                </td>
                                <td
                                    v-if="showHppColumns"
                                    class="px-2.5 py-2 text-right text-slate-700"
                                >
                                    {{ formatCurrency(item.total_source_cost) }}
                                </td>
                                <td class="px-2.5 py-2">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[200px] truncate"
                                        :title="item.target_inventory_item?.name"
                                    >
                                        {{ item.target_inventory_item?.name || '-' }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        Kode:
                                        {{
                                            item.target_inventory_item?.sku ||
                                            item.target_inventory_item?.product_item?.product
                                                ?.code ||
                                            '-'
                                        }}
                                        •
                                        {{ item.target_inventory_item?.uom?.code || 'Pcs' }}
                                    </div>
                                </td>
                                <td class="px-2.5 py-2 text-right text-slate-700">
                                    {{ item.target_qty_formatted }}
                                    <div
                                        v-if="
                                            item.requested_target_qty !== null &&
                                            item.requested_target_qty !== undefined &&
                                            Math.abs(
                                                Number(item.requested_target_qty) -
                                                    Number(item.target_qty)
                                            ) > 0.0001
                                        "
                                        class="text-[10px] text-slate-500"
                                    >
                                        Minta: {{ item.requested_target_qty_formatted }}
                                    </div>
                                </td>
                                <td class="px-2.5 py-2 text-right">
                                    <span class="font-semibold text-emerald-600">
                                        +{{ item.qty_received_formatted }}
                                    </span>
                                    <div
                                        v-if="item.qty_difference > 0"
                                        class="text-[11px] text-danger"
                                        :title="item.difference_reason || ''"
                                    >
                                        Selisih: -{{ item.qty_difference_formatted }}
                                    </div>
                                </td>
                                <td
                                    v-if="showHppColumns"
                                    class="px-2.5 py-2 text-right text-slate-700"
                                >
                                    {{ formatCurrency(item.target_unit_cost) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>
            </div>

            <!-- Detail Banyak-ke-1 & 1-ke-Banyak (2 Tabel Terpisah: Sumber & Tujuan) -->
            <div v-else class="space-y-3">
                <div>
                    <h4 class="font-bold text-xs text-slate-700 mb-1.5">
                        1. Barang Sumber (Stok Keluar)
                    </h4>
                    <DrawerTableContainer aria-label="Daftar barang sumber konversi">
                        <table
                            class="w-full text-xs text-left border-collapse"
                            :class="showHppColumns ? 'min-w-[640px]' : 'min-w-[420px]'"
                        >
                            <thead
                                class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                            >
                                <tr>
                                    <th class="px-2.5 py-2 min-w-[220px]">Nama Barang</th>
                                    <th class="px-2.5 py-2 min-w-[110px] text-right">
                                        Qty Keluar
                                    </th>
                                    <th
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 min-w-[130px] text-right"
                                    >
                                        HPP / Unit
                                    </th>
                                    <th
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 min-w-[130px] text-right"
                                    >
                                        Total HPP
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 bg-white">
                                <tr
                                    v-for="line in sourceLines"
                                    :key="line.id"
                                    class="align-top whitespace-nowrap hover:bg-slate-50/60"
                                >
                                    <td class="px-2.5 py-2">
                                        <div
                                            class="font-semibold text-slate-800 max-w-[240px] truncate"
                                            :title="line.inventory_item?.name"
                                        >
                                            {{ line.inventory_item?.name || '-' }}
                                        </div>
                                        <div class="text-[11px] text-slate-400">
                                            Kode:
                                            {{
                                                line.inventory_item?.sku ||
                                                line.inventory_item?.product_item?.product?.code ||
                                                '-'
                                            }}
                                            • {{ line.inventory_item?.uom?.code || 'Pcs' }}
                                        </div>
                                    </td>
                                    <td class="px-2.5 py-2 text-right font-semibold text-danger">
                                        -{{ line.qty_formatted }}
                                        <div
                                            v-if="
                                                line.qty_requested !== null &&
                                                line.qty_requested !== undefined &&
                                                Math.abs(
                                                    Number(line.qty_requested) - Number(line.qty)
                                                ) > 0.0001
                                            "
                                            class="text-[10px] font-normal text-slate-500"
                                        >
                                            Minta: {{ line.qty_requested_formatted }}
                                        </div>
                                        <div
                                            v-if="line.fulfillment_note"
                                            class="text-[10px] font-normal text-amber-700 italic max-w-[140px] truncate ml-auto"
                                            :title="line.fulfillment_note"
                                        >
                                            {{ line.fulfillment_note }}
                                        </div>
                                    </td>
                                    <td
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 text-right text-slate-700"
                                    >
                                        {{ formatCurrency(line.unit_cost) }}
                                    </td>
                                    <td
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 text-right font-semibold text-slate-800"
                                    >
                                        {{ formatCurrency(line.total_cost) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </DrawerTableContainer>
                </div>

                <div>
                    <h4 class="font-bold text-xs text-slate-700 mb-1.5">
                        2. Barang Tujuan (Stok Masuk)
                    </h4>
                    <DrawerTableContainer aria-label="Daftar barang tujuan konversi">
                        <table
                            class="w-full text-xs text-left border-collapse"
                            :class="showHppColumns ? 'min-w-[780px]' : 'min-w-[560px]'"
                        >
                            <thead
                                class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                            >
                                <tr>
                                    <th class="px-2.5 py-2 min-w-[220px]">Nama Barang</th>
                                    <th
                                        v-if="conversion.conversion_type === 'one_to_many'"
                                        class="px-2.5 py-2 min-w-[95px] text-right"
                                    >
                                        Faktor
                                    </th>
                                    <th
                                        v-if="conversion.conversion_type === 'one_to_many'"
                                        class="px-2.5 py-2 min-w-[85px] text-right"
                                    >
                                        Porsi
                                    </th>
                                    <th class="px-2.5 py-2 min-w-[105px] text-right">
                                        Qty Target
                                    </th>
                                    <th class="px-2.5 py-2 min-w-[110px] text-right">
                                        Qty Diterima
                                    </th>
                                    <th
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 min-w-[125px] text-right"
                                    >
                                        HPP / Unit
                                    </th>
                                    <th
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 min-w-[125px] text-right"
                                    >
                                        Total HPP
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 bg-white">
                                <tr
                                    v-for="line in targetLines"
                                    :key="line.id"
                                    class="align-top whitespace-nowrap hover:bg-slate-50/60"
                                >
                                    <td class="px-2.5 py-2">
                                        <div
                                            class="font-semibold text-slate-800 max-w-[240px] truncate"
                                            :title="line.inventory_item?.name"
                                        >
                                            {{ line.inventory_item?.name || '-' }}
                                        </div>
                                        <div class="text-[11px] text-slate-400">
                                            Kode:
                                            {{
                                                line.inventory_item?.sku ||
                                                line.inventory_item?.product_item?.product?.code ||
                                                '-'
                                            }}
                                            • {{ line.inventory_item?.uom?.code || 'Pcs' }}
                                        </div>
                                    </td>
                                    <td
                                        v-if="conversion.conversion_type === 'one_to_many'"
                                        class="px-2.5 py-2 text-right text-slate-600"
                                    >
                                        {{
                                            line.conversion_factor
                                                ? `1 : ${Number(line.conversion_factor)}`
                                                : '-'
                                        }}
                                    </td>
                                    <td
                                        v-if="conversion.conversion_type === 'one_to_many'"
                                        class="px-2.5 py-2 text-right font-medium text-slate-700"
                                    >
                                        {{
                                            line.cost_allocation_ratio !== null &&
                                            line.cost_allocation_ratio !== undefined
                                                ? `${(Number(line.cost_allocation_ratio) * 100).toFixed(1)}%`
                                                : '-'
                                        }}
                                    </td>
                                    <td class="px-2.5 py-2 text-right text-slate-700">
                                        {{ line.qty_formatted }}
                                        <div
                                            v-if="
                                                line.qty_requested !== null &&
                                                line.qty_requested !== undefined &&
                                                Math.abs(
                                                    Number(line.qty_requested) - Number(line.qty)
                                                ) > 0.0001
                                            "
                                            class="text-[10px] text-slate-500"
                                        >
                                            Minta: {{ line.qty_requested_formatted }}
                                        </div>
                                    </td>
                                    <td class="px-2.5 py-2 text-right">
                                        <span class="font-semibold text-emerald-600">
                                            +{{ line.qty_received_formatted }}
                                        </span>
                                        <div
                                            v-if="line.qty_difference > 0"
                                            class="text-[11px] text-danger"
                                            :title="line.difference_reason || ''"
                                        >
                                            Selisih: -{{ line.qty_difference_formatted }}
                                        </div>
                                    </td>
                                    <td
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 text-right text-slate-700"
                                    >
                                        {{ formatCurrency(line.unit_cost) }}
                                    </td>
                                    <td
                                        v-if="showHppColumns"
                                        class="px-2.5 py-2 text-right font-semibold text-slate-800"
                                    >
                                        {{ formatCurrency(line.total_cost) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </DrawerTableContainer>
                </div>
            </div>
            <!-- In-place Fulfillment Adjustment Panel (Warehouse Partial Fulfillment) -->
            <div
                v-if="showFulfillForm"
                class="bg-sky-50/70 p-3 rounded-lg border border-sky-200 space-y-2.5"
            >
                <div class="flex items-center justify-between">
                    <h4 class="text-xs font-bold text-sky-900 uppercase tracking-wider">
                        Penyesuaian Kuantitas Konversi (Gudang)
                    </h4>
                    <span class="text-[11px] text-sky-700">
                        Maksimal sesuai kuantitas permintaan
                    </span>
                </div>

                <div
                    v-if="!conversion.conversion_type || conversion.conversion_type === 'one_to_one'"
                    class="space-y-2"
                >
                    <div
                        v-for="row in fulfillItems"
                        :key="row.id"
                        class="bg-white border border-sky-100 rounded-lg p-2.5 space-y-1.5 text-xs"
                    >
                        <div class="font-semibold text-slate-800">
                            {{ row.source_name }} → {{ row.target_name }}
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            <div>
                                <label class="text-[10px] text-slate-500 block">
                                    Qty Sumber (Minta: {{ row.requested_source_qty }})
                                </label>
                                <input
                                    v-model.number="row.source_qty"
                                    type="number"
                                    step="any"
                                    min="0.01"
                                    :max="row.requested_source_qty"
                                    class="form-control form-control-sm text-right"
                                />
                            </div>
                            <div>
                                <label class="text-[10px] text-slate-500 block">
                                    Qty Hasil (Minta: {{ row.requested_target_qty }})
                                </label>
                                <input
                                    v-model.number="row.target_qty"
                                    type="number"
                                    step="any"
                                    min="0.01"
                                    :max="row.requested_target_qty"
                                    class="form-control form-control-sm text-right"
                                />
                            </div>
                            <div>
                                <label class="text-[10px] text-slate-500 block">
                                    Catatan Gudang
                                </label>
                                <input
                                    v-model="row.fulfillment_note"
                                    type="text"
                                    placeholder="Opsional"
                                    class="form-control form-control-sm"
                                />
                            </div>
                        </div>
                    </div>
                </div>

                <div v-else class="space-y-2">
                    <div
                        v-for="row in fulfillLines"
                        :key="row.id"
                        class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-center bg-white border border-sky-100 rounded-lg p-2 text-xs"
                    >
                        <div class="sm:col-span-5">
                            <span
                                class="badge text-[9px] mr-1"
                                :class="row.role === 'source' ? 'badge-warning' : 'badge-info'"
                            >
                                {{ row.role === 'source' ? 'Sumber' : 'Tujuan' }}
                            </span>
                            <span class="font-semibold text-slate-800">{{ row.name }}</span>
                            <div class="text-[11px] text-slate-500">
                                Diminta: {{ row.qty_requested }} {{ row.uom }}
                            </div>
                        </div>
                        <div class="sm:col-span-3">
                            <input
                                v-model.number="row.qty"
                                type="number"
                                step="any"
                                min="0.01"
                                :max="row.qty_requested"
                                class="form-control form-control-sm text-right"
                            />
                        </div>
                        <div class="sm:col-span-4">
                            <input
                                v-model="row.fulfillment_note"
                                type="text"
                                placeholder="Catatan (opsional)"
                                class="form-control form-control-sm"
                            />
                        </div>
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        class="btn btn-flat btn-sm"
                        @click="showFulfillForm = false"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        class="btn btn-main btn-sm"
                        :disabled="!isFulfillValid"
                        @click="submitFulfillApprove"
                    >
                        Validasi &amp; Kirim
                    </button>
                </div>
            </div>
        </div>

        <!-- Footer Aksi Kontekstual + Satu-Satunya Tombol Unduh PDF -->
        <Teleport v-if="conversion" to="#popUpFooter">
            <div class="flex flex-wrap items-center justify-between w-full gap-2">
                <div class="flex items-center gap-2">
                    <button
                        v-if="canDownloadPdf"
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        @click="exportPdf"
                    >
                        <FontAwesomeIcon :icon="faFilePdf" />
                        <span>{{
                            conversion.status === $enums.StockConversionStatus.Requested
                                ? 'Cetak Picking List'
                                : 'Unduh PDF'
                        }}</span>
                    </button>

                    <button
                        v-if="canVoid"
                        type="button"
                        class="btn btn-outline-danger btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        @click="confirmVoid"
                    >
                        <FontAwesomeIcon :icon="faBan" />
                        <span>Batalkan (Void)</span>
                    </button>
                </div>

                <div class="flex items-center gap-2">
                    <template
                        v-if="
                            conversion.status === $enums.StockConversionStatus.Draft ||
                            conversion.status === $enums.StockConversionStatus.Rejected
                        "
                    >
                        <button
                            v-if="canDeleteDraft"
                            type="button"
                            class="btn btn-outline-danger btn-sm h-[30px] cursor-pointer"
                            @click="confirmDelete"
                        >
                            {{
                                conversion.status === $enums.StockConversionStatus.Rejected
                                    ? 'Hapus'
                                    : 'Hapus Draf'
                            }}
                        </button>
                        <button
                            v-if="canEditDraft"
                            type="button"
                            class="btn btn-main btn-sm h-[30px] cursor-pointer"
                            @click="emit('openEdit', conversion)"
                        >
                            {{
                                conversion.status === $enums.StockConversionStatus.Rejected
                                    ? 'Revisi'
                                    : 'Edit Draf'
                            }}
                        </button>
                    </template>

                    <template
                        v-if="
                            conversion.status === $enums.StockConversionStatus.PendingApproval ||
                            conversion.status === $enums.StockConversionStatus.Requested
                        "
                    >
                        <button
                            v-if="canReject && !showFulfillForm"
                            type="button"
                            class="btn btn-outline-danger btn-sm h-[30px] cursor-pointer"
                            @click="confirmReject"
                        >
                            Tolak
                        </button>
                        <button
                            v-if="canApprove && !showFulfillForm"
                            type="button"
                            class="btn btn-main btn-sm h-[30px] cursor-pointer"
                            @click="onApproveClick"
                        >
                            {{
                                conversion.status === $enums.StockConversionStatus.Requested
                                    ? capabilities?.can_adjust_fulfillment
                                        ? 'Validasi & Sesuaikan Qty'
                                        : 'Validasi & Kirim'
                                    : 'Setujui'
                            }}
                        </button>
                    </template>

                    <button
                        v-if="canReceiveConversion"
                        type="button"
                        class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        @click="emit('openReceive', conversion)"
                    >
                        <FontAwesomeIcon :icon="faBoxOpen" />
                        <span>Terima Barang</span>
                    </button>
                </div>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, markRaw } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBan,
    faBoxOpen,
    faCircleCheck,
    faCircleInfo,
    faFilePdf,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useModalStore } from '@/store/notification'
import { usePopUpStore } from '@/store/popup'

const props = defineProps({
    conversionId: {
        type: String,
        required: true,
    },
    canViewHpp: {
        type: Boolean,
        default: false,
    },
    initialPayload: {
        type: Object,
        default: null,
    },
})

const emit = defineEmits(['refresh', 'openEdit', 'openReceive'])

const { can, outlets: userOutlets, isRoot } = useAuth()
const { getLabel, getColor, enums } = useEnum()
const modalStore = useModalStore()
const popUpStore = usePopUpStore()

const isLoading = ref(!props.initialPayload)
const conversion = ref(props.initialPayload?.data || null)
const serverCanViewHpp = ref(
    typeof props.initialPayload?.can_view_hpp === 'boolean'
        ? props.initialPayload.can_view_hpp
        : null
)
const capabilities = ref(props.initialPayload?.capabilities || null)
const showFulfillForm = ref(false)
const fulfillItems = ref([])
const fulfillLines = ref([])

const isPullRequest = computed(() => conversion.value?.initiation_type === 'pull')

const isFulfillValid = computed(() => {
    const isOneToOne =
        !conversion.value?.conversion_type || conversion.value?.conversion_type === 'one_to_one'
    if (isOneToOne) {
        return (
            fulfillItems.value.length > 0 &&
            fulfillItems.value.every(
                r =>
                    Number(r.source_qty) > 0 &&
                    Number(r.source_qty) <= Number(r.requested_source_qty) + 0.0001 &&
                    Number(r.target_qty) > 0 &&
                    Number(r.target_qty) <= Number(r.requested_target_qty) + 0.0001
            )
        )
    }
    return (
        fulfillLines.value.length > 0 &&
        fulfillLines.value.every(
            r => Number(r.qty) > 0 && Number(r.qty) <= Number(r.qty_requested) + 0.0001
        )
    )
})

const hasOutletAccess = outletId => {
    if (isRoot.value) return true
    if (!outletId) return false
    return (userOutlets.value || []).some(o => String(o.id) === String(outletId))
}

const showHppColumns = computed(() =>
    serverCanViewHpp.value !== null ? serverCanViewHpp.value : props.canViewHpp
)

const sourceLines = computed(() =>
    (conversion.value?.lines || []).filter(l => l.role === 'source')
)

const targetLines = computed(() =>
    (conversion.value?.lines || []).filter(l => l.role === 'target')
)

const yieldBannerClass = computed(() => {
    const yp = Number(conversion.value?.yield_percentage || 0)
    if (yp > 100.5) return 'bg-amber-50 border-amber-200 text-amber-800'
    if (yp < 99.5) return 'bg-sky-50 border-sky-200 text-sky-800'
    return 'bg-emerald-50 border-emerald-200 text-emerald-800'
})

const yieldBannerIcon = computed(() => {
    const yp = Number(conversion.value?.yield_percentage || 0)
    if (yp > 100.5) return faTriangleExclamation
    if (yp < 99.5) return faCircleInfo
    return faCircleCheck
})

const yieldBannerText = computed(() => {
    const yp = Number(conversion.value?.yield_percentage || 0)
    if (yp > 100.5) {
        return `Total pecahan melebihi estimasi sumber (+${(yp - 100).toFixed(1)}%)`
    }
    if (yp < 99.5) {
        return `Tersisa ${(100 - yp).toFixed(1)}% belum dipecah / susut normal (terserap proporsional ke HPP)`
    }
    return 'Total pecahan pas 100% sesuai estimasi sumber'
})

const showProgressStepper = computed(() => {
    if (!conversion.value) return false
    const status = conversion.value.status
    return (
        isPullRequest.value ||
        conversion.value.requires_approval ||
        conversion.value.conversion_mode === 'with_receipt' ||
        status === enums.value?.StockConversionStatus?.Requested ||
        status === enums.value?.StockConversionStatus?.Rejected ||
        status === enums.value?.StockConversionStatus?.Voided
    )
})

const stepperSteps = computed(() => {
    if (!conversion.value) return []
    if (isPullRequest.value) {
        const steps = [{ key: 'requested', label: 'Diminta' }]
        if (conversion.value.conversion_mode === 'with_receipt') {
            steps.push({ key: 'waiting_receipt', label: 'Menunggu Penerimaan' })
        }
        steps.push({ key: 'completed', label: 'Selesai' })
        return steps
    }
    const steps = [{ key: 'draft', label: 'Draf' }]
    if (conversion.value.requires_approval) {
        steps.push({ key: 'pending_approval', label: 'Pengajuan' })
    }
    if (conversion.value.conversion_mode === 'with_receipt') {
        steps.push({ key: 'waiting_receipt', label: 'Menunggu Penerimaan' })
    }
    steps.push({ key: 'completed', label: 'Selesai' })
    return steps
})

const currentStepperStep = computed(() => {
    const status = conversion.value?.status
    if (!status) return 'draft'
    if (status === 'rejected' || status === 'voided') return 'completed'
    return status
})

const canDownloadPdf = computed(() => {
    if (!conversion.value) return false
    return !['draft', 'rejected', 'voided'].includes(conversion.value.status)
})

const canVoid = computed(() => {
    if (!conversion.value) return false
    if (capabilities.value) return Boolean(capabilities.value.can_void)
    const status = conversion.value.status
    const allowedStatus = ['pending_approval', 'waiting_receipt', 'completed'].includes(status)
    const hasPerm =
        can(enums.value?.PermissionEnum?.INVENTORY_CONVERSION_DELETE) ||
        can(enums.value?.PermissionEnum?.INVENTORY_CONVERSION_VALIDATE)
    if (!allowedStatus || !hasPerm) return false
    if (status === 'completed' && conversion.value.is_cross_outlet) {
        return (
            hasOutletAccess(conversion.value.from_outlet_id) &&
            hasOutletAccess(conversion.value.to_outlet_id)
        )
    }
    return hasOutletAccess(conversion.value.from_outlet_id)
})

const canDeleteDraft = computed(() => {
    if (!conversion.value) return false
    if (capabilities.value) return Boolean(capabilities.value.can_delete)
    return (
        conversion.value.status === enums.value?.StockConversionStatus?.Draft &&
        can(enums.value?.PermissionEnum?.INVENTORY_CONVERSION_DELETE) &&
        hasOutletAccess(conversion.value.from_outlet_id)
    )
})

const canEditDraft = computed(() => {
    if (!conversion.value) return false
    if (capabilities.value) return Boolean(capabilities.value.can_edit)
    return (
        conversion.value.status === enums.value?.StockConversionStatus?.Draft &&
        can(enums.value?.PermissionEnum?.INVENTORY_CONVERSION_UPDATE) &&
        hasOutletAccess(conversion.value.from_outlet_id)
    )
})

const canApprove = computed(() => {
    if (!conversion.value || !capabilities.value) return false
    return Boolean(capabilities.value.can_approve)
})

const canReject = computed(() => {
    if (!conversion.value || !capabilities.value) return false
    return Boolean(capabilities.value.can_reject)
})

const canReceiveConversion = computed(() => {
    if (!conversion.value || !capabilities.value) return false
    return Boolean(capabilities.value.can_receive)
})

const formatCurrency = val =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val || 0))

const exportPdf = () => {
    window.open(route('inventory.conversions.export.pdf', conversion.value.id), '_blank')
}

const onApproveClick = () => {
    if (capabilities.value?.can_adjust_fulfillment) {
        const isOneToOne =
            !conversion.value?.conversion_type ||
            conversion.value?.conversion_type === 'one_to_one'
        if (isOneToOne) {
            fulfillItems.value = (conversion.value?.items || []).map(i => ({
                id: i.id,
                source_name: i.source_inventory_item?.name || '-',
                target_name: i.target_inventory_item?.name || '-',
                requested_source_qty: Number(i.requested_source_qty ?? i.source_qty ?? 0),
                source_qty: Number(i.source_qty ?? i.requested_source_qty ?? 0),
                requested_target_qty: Number(i.requested_target_qty ?? i.target_qty ?? 0),
                target_qty: Number(i.target_qty ?? i.requested_target_qty ?? 0),
                fulfillment_note: i.fulfillment_note || '',
            }))
        } else {
            fulfillLines.value = (conversion.value?.lines || []).map(l => ({
                id: l.id,
                role: l.role,
                name: l.inventory_item?.name || '-',
                uom: l.inventory_item?.uom?.code || '',
                qty_requested: Number(l.qty_requested ?? l.qty ?? 0),
                qty: Number(l.qty ?? l.qty_requested ?? 0),
                fulfillment_note: l.fulfillment_note || '',
            }))
        }
        showFulfillForm.value = true
        return
    }
    confirmApprove()
}

const submitFulfillApprove = () => {
    const isOneToOne =
        !conversion.value?.conversion_type || conversion.value?.conversion_type === 'one_to_one'
    const payload = isOneToOne
        ? {
              items: fulfillItems.value.map(r => ({
                  id: r.id,
                  source_qty: Number(r.source_qty),
                  target_qty: Number(r.target_qty),
                  fulfillment_note: r.fulfillment_note || null,
              })),
          }
        : {
              lines: fulfillLines.value.map(r => ({
                  id: r.id,
                  qty: Number(r.qty),
                  fulfillment_note: r.fulfillment_note || null,
              })),
          }

    router.post(route('inventory.conversions.approve', conversion.value.id), payload, {
        preserveScroll: true,
        onSuccess: () => {
            showFulfillForm.value = false
            popUpStore.close()
            emit('refresh')
        },
    })
}

const confirmApprove = () => {
    modalStore.confirm({
        title: 'Setujui Konversi Stok?',
        message:
            conversion.value.conversion_mode === 'with_receipt'
                ? 'Stok barang sumber akan langsung dipotong dan dokumen masuk tahap Menunggu Penerimaan.'
                : 'Stok barang sumber akan dipotong dan stok barang tujuan langsung bertambah seketika.',
        type: 'confirm',
        confirmText: 'Ya, Setujui',
        cancelText: 'Batal',
        onConfirm: () => {
            router.post(
                route('inventory.conversions.approve', conversion.value.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        popUpStore.close()
                        emit('refresh')
                    },
                }
            )
        },
    })
}

const postModalAction = (url, payload, fallbackErrorMessage) =>
    new Promise((resolve, reject) => {
        router.post(url, payload, {
            preserveScroll: true,
            onSuccess: page => {
                if (!page.props.app?.flash?.failed) {
                    popUpStore.close()
                    emit('refresh')
                }
                resolve()
            },
            onError: errors => {
                const firstError =
                    errors?.notes ||
                    errors?.void_reason ||
                    errors?.reason ||
                    Object.values(errors || {})[0]
                reject(new Error(firstError || fallbackErrorMessage))
            },
        })
    })

const confirmReject = () => {
    modalStore.open({
        title: 'Tolak Pengajuan Konversi?',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description:
                'Tuliskan alasan penolakan agar pembuat draf tahu apa yang perlu diperbaiki.',
            label: 'Alasan Penolakan',
            placeholder: 'Tuliskan alasan penolakan...',
            confirmText: 'Tolak Pengajuan',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: notes =>
                postModalAction(
                    route('inventory.conversions.reject', conversion.value.id),
                    { notes },
                    'Gagal menolak dokumen konversi.'
                ),
        },
    })
}

const confirmVoid = () => {
    modalStore.open({
        title: 'Batalkan (Void) Konversi Stok?',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description:
                'Seluruh mutasi stok dari dokumen ini akan dibalikkan secara simetris. Tuliskan alasan pembatalan.',
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tuliskan alasan pembatalan dokumen...',
            confirmText: 'Ya, Batalkan',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: voidReason =>
                postModalAction(
                    route('inventory.conversions.void', conversion.value.id),
                    { void_reason: voidReason },
                    'Gagal membatalkan dokumen konversi.'
                ),
        },
    })
}

const confirmDelete = () => {
    const isRejected =
        conversion.value?.status ===
        (enums.value?.StockConversionStatus?.Rejected || 'rejected')
    modalStore.confirm({
        title: isRejected
            ? 'Hapus Konversi Stok yang Ditolak?'
            : 'Hapus Draf Konversi Ini?',
        message: isRejected
            ? 'Dokumen konversi stok yang ditolak ini akan dihapus secara permanen.'
            : 'Draf yang dihapus tidak dapat dikembalikan lagi.',
        type: 'danger',
        confirmText: isRejected ? 'Ya, Hapus' : 'Hapus Draf',
        cancelText: 'Batal',
        onConfirm: () => {
            router.delete(route('inventory.conversions.destroy', conversion.value.id), {
                preserveScroll: true,
                onSuccess: () => {
                    popUpStore.close()
                    emit('refresh')
                },
            })
        },
    })
}

onMounted(async () => {
    if (props.initialPayload) {
        return
    }
    isLoading.value = true
    try {
        const res = await axios.get(route('inventory.conversions.show', props.conversionId))
        conversion.value = res.data?.data || null
        capabilities.value = res.data?.capabilities || null
        if (typeof res.data?.can_view_hpp === 'boolean') {
            serverCanViewHpp.value = res.data.can_view_hpp
        }
    } finally {
        isLoading.value = false
    }
})
</script>
