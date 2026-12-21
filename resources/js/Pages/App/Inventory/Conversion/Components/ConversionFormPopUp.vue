<template>
    <div>
        <div v-if="isLoading" class="space-y-3 animate-pulse">
            <div class="h-10 bg-slate-200 rounded"></div>
            <div class="h-40 bg-slate-200 rounded"></div>
        </div>

        <template v-else>
            <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />
            <div
                v-if="isRevisingRejected"
                class="mb-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 space-y-0.5"
            >
                <div class="font-bold">Revisi Dokumen Ditolak</div>
                <p v-if="rejectionBannerText" class="text-rose-700">
                    Alasan sebelumnya: {{ rejectionBannerText }}
                </p>
            </div>

            <div
                v-if="hasStockShortage"
                class="mb-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 space-y-0.5"
            >
                <div class="font-bold">Stok Tersedia Tidak Cukup</div>
                <p class="text-rose-700">{{ stockShortageSummary }}</p>
            </div>

            <form class="space-y-3" @submit.prevent="submit()">
            <!-- Info Alur Aktif -->
            <div
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs"
            >
                <div class="text-slate-600">
                    Alur dokumen aktif:
                    <span class="font-semibold text-slate-800">{{ activeFlowLabel }}</span>
                </div>
                <span
                    class="badge text-[11px]"
                    :class="
                        effectiveWorkflowMode === 'with_receipt' ? 'badge-purple' : 'badge-info'
                    "
                >
                    {{
                        effectiveWorkflowMode === 'with_receipt'
                            ? isForcedWithReceipt
                                ? 'Opsi 2: Konfirmasi Terima (Otomatis Lintas Outlet)'
                                : 'Opsi 2: Konfirmasi Terima'
                            : 'Opsi 1: Langsung Selesai'
                    }}
                </span>
            </div>

            <!-- Pemilih Tipe Konversi (1:1, Banyak-ke-1, 1-ke-Banyak) -->
            <div class="space-y-1.5">
                <label class="block text-xs font-semibold text-slate-700">Tipe Konversi</label>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <button
                        v-for="opt in conversionTypeOptions"
                        :key="opt.value"
                        type="button"
                        class="text-left p-2.5 border rounded-lg outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out text-xs"
                        :class="[
                            form.conversion_type === opt.value
                                ? 'border-main bg-main/5 text-slate-900'
                                : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700',
                            isEditMode ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer',
                        ]"
                        :disabled="isEditMode"
                        @click="setConversionType(opt.value)"
                    >
                        <div class="flex items-center justify-between gap-1">
                            <span class="font-bold">{{ opt.title }}</span>
                            <span
                                class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600"
                            >
                                {{ opt.badge }}
                            </span>
                        </div>
                        <p class="text-[11px] text-slate-500 mt-0.5">{{ opt.desc }}</p>
                    </button>
                </div>
            </div>

            <!-- Pilihan Arah Outlet -->
            <div
                v-if="allowCrossOutletConversion && destinationOutletCandidates.length > 1"
                class="space-y-2"
            >
                <label class="block text-xs font-semibold text-slate-700">Lokasi Konversi</label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <button
                        type="button"
                        class="text-left p-2.5 border rounded-lg outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out text-xs"
                        :class="[
                            !isCrossOutlet
                                ? 'border-main bg-main/5 text-slate-900'
                                : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700',
                            isEditMode ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer',
                        ]"
                        :disabled="isEditMode"
                        @click="setCrossOutlet(false)"
                    >
                        <div class="font-bold">Dalam Outlet yang Sama</div>
                        <p class="text-[11px] text-slate-500 mt-0.5">
                            Pecah, rakit, atau gabung stok langsung di satu outlet/gudang.
                        </p>
                    </button>

                    <button
                        type="button"
                        class="text-left p-2.5 border rounded-lg outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out text-xs"
                        :class="[
                            isCrossOutlet
                                ? 'border-main bg-main/5 text-slate-900'
                                : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700',
                            isEditMode ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer',
                        ]"
                        :disabled="isEditMode"
                        @click="setCrossOutlet(true)"
                    >
                        <div class="font-bold">Lintas Outlet (Ke Cabang Lain)</div>
                        <p class="text-[11px] text-slate-500 mt-0.5">
                            Potong stok sumber di outlet asal, masukkan barang hasil di cabang
                            tujuan.
                        </p>
                    </button>
                </div>
            </div>

            <!-- Pilihan Mode Inisiasi (Push vs Pull/Request) khusus Lintas Outlet -->
            <InitiationTypeSwitch
                v-if="showInitiationSwitch"
                v-model="form.initiation_type"
                label="Jenis Permintaan Lintas Outlet"
                push-title="Kirim Hasil Konversi"
                push-description="Konversi di outlet Anda lalu kirim hasil ke outlet tujuan."
                pull-title="Minta Konversi (Request)"
                pull-description="Ajukan permintaan ke Gudang/outlet lain untuk mengonversi & mengirim stok ke outlet Anda."
                :disabled="isEditMode"
                @change="onInitiationTypeChange"
            />

            <!-- Pilihan Outlet Asal & Tujuan -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <template v-if="isPullMode">
                    <div v-if="!isEditMode && outletOptions.length > 1 && !selectedOutlet">
                        <SearchableDropdownField
                            id="to_outlet_id"
                            v-model="form.to_outlet_id"
                            label="Outlet Peminta (Toko Anda)"
                            placeholder="Pilih Outlet Peminta..."
                            search-placeholder="Cari outlet..."
                            :options="outletOptions"
                            :error="form.errors.to_outlet_id"
                            required
                        />
                    </div>
                    <div>
                        <SearchableDropdownField
                            id="from_outlet_id"
                            v-model="form.from_outlet_id"
                            label="Minta Dari Outlet (Gudang Penyedia)"
                            placeholder="Pilih Gudang / Outlet Penyedia..."
                            search-placeholder="Cari outlet penyedia..."
                            :options="providerOutletOptions"
                            :error="form.errors.from_outlet_id"
                            :disabled="!form.to_outlet_id"
                            required
                        />
                    </div>
                </template>
                <template v-else>
                    <div v-if="!isEditMode && outletOptions.length > 1 && !selectedOutlet">
                        <SearchableDropdownField
                            id="from_outlet_id"
                            v-model="form.from_outlet_id"
                            label="Outlet Asal"
                            placeholder="Pilih Outlet Asal..."
                            search-placeholder="Cari outlet..."
                            :options="outletOptions"
                            :error="form.errors.from_outlet_id"
                            required
                        />
                    </div>

                    <div v-if="isCrossOutlet">
                        <SearchableDropdownField
                            id="to_outlet_id"
                            v-model="form.to_outlet_id"
                            label="Outlet Tujuan"
                            placeholder="Pilih Outlet Tujuan..."
                            search-placeholder="Cari outlet tujuan..."
                            :options="destinationOutletOptions"
                            :error="form.errors.to_outlet_id"
                            :disabled="!form.from_outlet_id"
                            required
                        />
                    </div>
                </template>
            </div>

            <DisclosureSection
                title="Catatan & Info Tambahan"
                :closed-hint="form.notes ? 'Ada catatan' : 'Opsional'"
                :default-open="Boolean(form.notes)"
            >
                <TextareaField
                    id="notes"
                    v-model="form.notes"
                    label="Catatan Dokumen"
                    placeholder="Tambahkan catatan operasional konversi stok ini..."
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <div
                v-if="!canAddRow"
                class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
            >
                Pilih outlet asal{{ isCrossOutlet ? ' dan outlet tujuan' : '' }} terlebih dahulu
                untuk mulai memilih barang.
            </div>

            <!-- ================================================================== -->
            <!-- MODE 1: ONE-TO-ONE (EXISTING BATCH TABLE)                          -->
            <!-- ================================================================== -->
            <div
                v-else-if="form.conversion_type === 'one_to_one'"
                class="border-t border-slate-200 pt-3 space-y-2"
            >
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">
                            Daftar Barang Konversi (1:1)
                        </h3>
                        <p class="text-xs text-slate-500">
                            Pilih template rasio atau cari pasangan barang sumber dan barang tujuan.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        @click="addRow()"
                    >
                        <FontAwesomeIcon :icon="faPlus" />
                        <span>Tambah Baris</span>
                    </button>
                </div>

                <div v-if="form.errors.items" class="text-danger text-xs">
                    {{ form.errors.items }}
                </div>

                <div
                    v-if="form.items.length === 0"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50 space-y-2"
                >
                    <p>Belum ada baris konversi nih. Yuk, tambah baris pertamamu!</p>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        @click="addRow()"
                    >
                        <FontAwesomeIcon :icon="faPlus" />
                        <span>Tambah Baris</span>
                    </button>
                </div>

                <DrawerTableContainer
                    v-else
                    aria-label="Daftar baris konversi stok 1-ke-1"
                    :active-row-context="oneToOneNav.activeRowContext.value"
                >
                    <table
                        class="w-full text-xs text-left border-collapse"
                        :class="canViewHpp ? 'min-w-[1080px]' : 'min-w-[920px]'"
                    >
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[200px]">Template (Opsional)</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">
                                    Barang Sumber <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[105px]">
                                    Qty Sumber <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[230px]">
                                    Barang Tujuan <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[105px]">
                                    Qty Hasil <span class="text-danger">*</span>
                                </th>
                                <th v-if="canViewHpp" class="px-2.5 py-2 min-w-[145px] text-right">
                                    Estimasi HPP Hasil
                                </th>
                                <th class="px-2.5 py-2 w-24 text-center">Simpan Preset</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody
                            :ref="el => (oneToOneNav.tableBodyRef.value = el)"
                            class="divide-y divide-slate-100 bg-white"
                        >
                            <tr
                                v-for="(row, index) in form.items"
                                :key="row._key"
                                :data-nav-row="index"
                                class="align-top"
                                :class="oneToOneNav.rowNavClass(index)"
                            >
                                <td
                                    class="px-2.5 py-2.5 text-center font-semibold text-slate-400 whitespace-nowrap"
                                >
                                    {{ index + 1 }}
                                </td>

                                <td class="px-2 py-2">
                                    <div class="flex items-center gap-1">
                                        <div class="flex-1 min-w-[160px]">
                                            <AsyncSelectField
                                                :id="'tpl_' + row._key"
                                                v-model="row.template_id"
                                                :selected-label="
                                                    formatTemplateLabel(row._template_meta)
                                                "
                                                size="sm"
                                                placeholder="Pilih template..."
                                                search-placeholder="Cari template atau barang..."
                                                :api-url="
                                                    route('inventory.conversions.templates.index')
                                                "
                                                :api-params="{
                                                    is_active: true,
                                                    template_type: 'one_to_one',
                                                    from_outlet_id: form.from_outlet_id,
                                                    to_outlet_id: effectiveToOutletId,
                                                }"
                                                :limit="15"
                                                :min-dropdown-width="340"
                                                option-value="id"
                                                :option-label="formatTemplateLabel"
                                                clearable
                                                @select="applyTemplate(index, $event)"
                                                @clear="clearTemplate(index)"
                                            >
                                                <template #option="{ item: tpl }">
                                                    <div class="space-y-0.5">
                                                        <div
                                                            class="flex items-center justify-between gap-2"
                                                        >
                                                            <span
                                                                class="font-medium text-slate-800 truncate"
                                                            >
                                                                {{ formatTemplateLabel(tpl) }}
                                                            </span>
                                                            <span
                                                                class="text-[10px] font-semibold text-slate-600 bg-slate-100 px-1.5 py-0.5 rounded shrink-0"
                                                            >
                                                                {{
                                                                    tpl.suggested_reversed
                                                                        ? `${tpl.target_qty} ${tpl.is_bidirectional ? '⇄' : '→'} ${tpl.source_qty}`
                                                                        : `${tpl.source_qty} ${tpl.is_bidirectional ? '⇄' : '→'} ${tpl.target_qty}`
                                                                }}
                                                            </span>
                                                        </div>
                                                        <div
                                                            class="flex items-center justify-between gap-2 text-[10px] text-slate-400"
                                                        >
                                                            <span class="truncate">
                                                                Kode:
                                                                {{
                                                                    tpl.suggested_reversed
                                                                        ? getItemCode(
                                                                              tpl.target_inventory_item
                                                                          )
                                                                        : getItemCode(
                                                                              tpl.source_inventory_item
                                                                          )
                                                                }}
                                                                →
                                                                {{
                                                                    tpl.suggested_reversed
                                                                        ? getItemCode(
                                                                              tpl.source_inventory_item
                                                                          )
                                                                        : getItemCode(
                                                                              tpl.target_inventory_item
                                                                          )
                                                                }}
                                                            </span>
                                                            <span class="shrink-0 text-slate-500">
                                                                Tersedia:
                                                                {{
                                                                    tpl.suggested_reversed
                                                                        ? (tpl.target_at_from_available_stock ??
                                                                          tpl.target_at_from_stock ??
                                                                          0)
                                                                        : (tpl.source_available_stock ??
                                                                          tpl.source_current_stock ??
                                                                          0)
                                                                }}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </template>
                                            </AsyncSelectField>
                                        </div>
                                        <button
                                            v-if="canFlipRow(row)"
                                            type="button"
                                            class="btn btn-outline-secondary btn-sm h-[30px] px-2 cursor-pointer"
                                            title="Balik arah konversi (Bidirectional)"
                                            @click="flipRow(index)"
                                        >
                                            <FontAwesomeIcon :icon="faRepeat" />
                                        </button>
                                    </div>
                                </td>

                                <td class="px-2 py-2 table-sticky-col">
                                    <AsyncSelectField
                                        :id="'source_' + row._key"
                                        v-model="row.source_inventory_item_id"
                                        :selected-label="row._source_meta?.name || ''"
                                        size="sm"
                                        placeholder="Pilih barang sumber..."
                                        search-placeholder="Cari nama, kode, atau barcode..."
                                        :api-url="route('inventory.conversions.search-items')"
                                        :api-params="{
                                            outlet_id: form.from_outlet_id,
                                            role: 'source',
                                            initiation_type: form.initiation_type,
                                        }"
                                        :limit="15"
                                        :min-dropdown-width="320"
                                        option-value="id"
                                        option-label="name"
                                        :clearable="false"
                                        :error="
                                            form.errors[`items.${index}.source_inventory_item_id`]
                                        "
                                        required
                                        @select="onSourceSelected(index, $event)"
                                    >
                                        <template #option="{ item }">
                                            <div class="space-y-0.5">
                                                <div
                                                    class="flex items-center justify-between gap-2"
                                                >
                                                    <span
                                                        class="font-medium text-slate-800 truncate"
                                                    >
                                                        {{ item.name }}
                                                    </span>
                                                    <span
                                                        class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 shrink-0"
                                                    >
                                                        Tersedia:
                                                        {{
                                                            item.available_stock ??
                                                            item.current_stock ??
                                                            0
                                                        }}
                                                        {{ item.uom || 'Pcs' }}
                                                    </span>
                                                </div>
                                                <div class="text-[10px] text-slate-400 truncate">
                                                    <span>Kode: {{ getItemCode(item) }}</span>
                                                    <span v-if="getItemBarcode(item)">
                                                        • Barcode: {{ getItemBarcode(item) }}
                                                    </span>
                                                    <span
                                                        v-if="Number(item.reserved_stock || 0) > 0"
                                                        class="text-amber-700 font-medium"
                                                    >
                                                        • Terkunci: {{ item.reserved_stock }}
                                                    </span>
                                                </div>
                                            </div>
                                        </template>
                                    </AsyncSelectField>
                                    <div
                                        v-if="row._source_meta"
                                        class="text-[11px] text-slate-500 mt-0.5 flex flex-wrap items-center gap-1"
                                    >
                                        <span>
                                            Tersedia:
                                            <strong
                                                :class="
                                                    getMetaAvailableStock(row._source_meta) <= 0
                                                        ? 'text-danger'
                                                        : 'text-slate-700'
                                                "
                                            >
                                                {{ getMetaAvailableStock(row._source_meta) }}
                                                {{ getItemUom(row._source_meta) }}
                                            </strong>
                                        </span>
                                        <span
                                            v-if="Number(row._source_meta.reserved_stock || 0) > 0"
                                            class="px-1.5 py-0.2 rounded bg-amber-50 text-amber-700 border border-amber-200 text-[10px] font-medium"
                                        >
                                            Terkunci: {{ row._source_meta.reserved_stock }}
                                        </span>
                                        <template v-if="canViewHpp">
                                            <span>
                                                • HPP:
                                                {{ formatCurrency(row._source_meta.average_cost) }}
                                            </span>
                                        </template>
                                    </div>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'source_qty_' + row._key"
                                        v-model="row.source_qty"
                                        size="sm"
                                        :select-on-focus="true"
                                        :min="0.0001"
                                        placeholder="1"
                                        :error="
                                            form.errors[`items.${index}.source_qty`] ||
                                            oneToOneStockValidation.getRowError(index)
                                        "
                                        required
                                        @update:model-value="recalculateFromSourceQty(index)"
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <AsyncSelectField
                                        :id="'target_' + row._key"
                                        v-model="row.target_inventory_item_id"
                                        :selected-label="row._target_meta?.name || ''"
                                        size="sm"
                                        placeholder="Pilih barang tujuan..."
                                        search-placeholder="Cari nama, kode, atau barcode..."
                                        :api-url="route('inventory.conversions.search-items')"
                                        :api-params="{
                                            outlet_id: effectiveToOutletId,
                                            role: 'target',
                                            exclude_id: row.source_inventory_item_id || '',
                                        }"
                                        :limit="15"
                                        :min-dropdown-width="320"
                                        option-value="id"
                                        option-label="name"
                                        :clearable="false"
                                        :error="
                                            form.errors[`items.${index}.target_inventory_item_id`]
                                        "
                                        required
                                        @select="onTargetSelected(index, $event)"
                                    >
                                        <template #option="{ item }">
                                            <div class="space-y-0.5">
                                                <div
                                                    class="flex items-center justify-between gap-2"
                                                >
                                                    <span
                                                        class="font-medium text-slate-800 truncate"
                                                    >
                                                        {{ item.name }}
                                                    </span>
                                                    <span
                                                        class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 shrink-0"
                                                    >
                                                        Stok: {{ item.current_stock ?? 0 }}
                                                        {{ item.uom || 'Pcs' }}
                                                    </span>
                                                </div>
                                                <div class="text-[10px] text-slate-400 truncate">
                                                    <span>Kode: {{ getItemCode(item) }}</span>
                                                    <span v-if="getItemBarcode(item)">
                                                        • Barcode: {{ getItemBarcode(item) }}
                                                    </span>
                                                </div>
                                            </div>
                                        </template>
                                    </AsyncSelectField>
                                    <div
                                        v-if="row._target_meta"
                                        class="text-[11px] text-slate-500 mt-0.5 whitespace-nowrap"
                                    >
                                        Stok Tujuan:
                                        <span class="font-semibold text-slate-700">
                                            {{ row._target_meta.current_stock ?? 0 }}
                                            {{ getItemUom(row._target_meta) }}
                                        </span>
                                    </div>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'target_qty_' + row._key"
                                        v-model="row.target_qty"
                                        size="sm"
                                        :select-on-focus="true"
                                        :min="0.0001"
                                        placeholder="24"
                                        :error="form.errors[`items.${index}.target_qty`]"
                                        required
                                    />
                                </td>

                                <td
                                    v-if="canViewHpp"
                                    class="px-2.5 py-2.5 text-right whitespace-nowrap"
                                >
                                    <div class="font-semibold text-slate-800">
                                        {{ formatCurrency(estimateTargetUnitCost(row)) }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        Total: {{ formatCurrency(estimateRowTotalCost(row)) }}
                                    </div>
                                </td>

                                <td class="px-2.5 py-2.5 text-center whitespace-nowrap">
                                    <Switch
                                        v-if="!row.template_id"
                                        v-model="row.save_as_template"
                                        size="sm"
                                    />
                                    <span v-else class="text-[11px] text-slate-400">-</span>
                                </td>

                                <td class="px-2 py-2 text-center">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="btn btn-flat btn-sm h-[30px] text-slate-400 hover:text-danger cursor-pointer"
                                        title="Hapus baris"
                                        @click="removeRow(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <div
                    v-if="canViewHpp && form.items.length > 0"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs"
                >
                    <span class="text-slate-600">
                        Total Nilai Persediaan Keluar = Total Nilai Persediaan Masuk (PSAK 14)
                    </span>
                    <span class="font-bold text-slate-800">
                        {{ formatCurrency(grandTotalCost) }}
                    </span>
                </div>
            </div>

            <!-- ================================================================== -->
            <!-- MODE 2: MANY-TO-ONE (PERAKITAN / BUNDLING N -> 1)                  -->
            <!-- ================================================================== -->
            <div
                v-else-if="form.conversion_type === 'many_to_one'"
                class="border-t border-slate-200 pt-3 space-y-3"
            >
                <!-- Template Banyak-ke-1 & Pengali Batch -->
                <div class="grid grid-cols-1 md:grid-cols-12 gap-2 items-end">
                    <div class="md:col-span-8">
                        <AsyncSelectField
                            id="multi_tpl_many_to_one"
                            v-model="form.template_id"
                            :selected-label="multiTemplateMeta?.name || ''"
                            label="Template Perakitan (Opsional)"
                            size="sm"
                            placeholder="Pilih preset Banyak-ke-1..."
                            search-placeholder="Cari template atau barang..."
                            :api-url="route('inventory.conversions.templates.index')"
                            :api-params="{
                                is_active: true,
                                template_type: 'many_to_one',
                                from_outlet_id: form.from_outlet_id,
                                to_outlet_id: effectiveToOutletId,
                            }"
                            :limit="15"
                            :min-dropdown-width="340"
                            option-value="id"
                            :option-label="tpl => tpl.name || 'Preset Perakitan'"
                            clearable
                            @select="applyMultiTemplate"
                            @clear="clearMultiTemplate"
                        />
                    </div>
                    <div
                        v-if="form.template_id"
                        class="md:col-span-4 flex items-center gap-2 pb-1 text-xs text-slate-700"
                    >
                        <Switch v-model="batchMultiplierEnabled" size="sm" />
                        <span>Pengali Batch Otomatis</span>
                    </div>
                </div>

                <!-- Seksi 1: Daftar Barang Sumber (Bahan/Komponen) -->
                <div class="space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-bold text-slate-800">
                                1. Barang Sumber (Bahan / Komponen)
                            </h3>
                            <p class="text-xs text-slate-500">
                                Minimal 2 SKU komponen yang akan digabung atau dirakit.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            @click="addMultiLine('sources')"
                        >
                            <FontAwesomeIcon :icon="faPlus" />
                            <span>Tambah Sumber</span>
                        </button>
                    </div>

                    <div v-if="form.errors.sources" class="text-danger text-xs">
                        {{ form.errors.sources }}
                    </div>

                    <DrawerTableContainer
                        aria-label="Daftar barang sumber perakitan"
                        :active-row-context="manyToOneNav.activeRowContext.value"
                    >
                        <table
                            class="w-full text-xs text-left border-collapse"
                            :class="canViewHpp ? 'min-w-[660px]' : 'min-w-[460px]'"
                        >
                            <thead
                                class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                            >
                                <tr>
                                    <th class="px-2.5 py-2 w-10 text-center">#</th>
                                    <th class="px-2.5 py-2 min-w-[240px] table-sticky-col">
                                        Barang Sumber <span class="text-danger">*</span>
                                    </th>
                                    <th class="px-2.5 py-2 min-w-[120px]">
                                        Qty Keluar <span class="text-danger">*</span>
                                    </th>
                                    <th
                                        v-if="canViewHpp"
                                        class="px-2.5 py-2 min-w-[140px] text-right"
                                    >
                                        Subtotal HPP
                                    </th>
                                    <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody
                                :ref="el => (manyToOneNav.tableBodyRef.value = el)"
                                class="divide-y divide-slate-100 bg-white"
                            >
                                <tr
                                    v-for="(line, idx) in form.sources"
                                    :key="line._key"
                                    :data-nav-row="idx"
                                    class="align-top"
                                    :class="manyToOneNav.rowNavClass(idx)"
                                >
                                    <td
                                        class="px-2.5 py-2.5 text-center font-semibold text-slate-400"
                                    >
                                        {{ idx + 1 }}
                                    </td>
                                    <td class="px-2 py-2 table-sticky-col">
                                        <AsyncSelectField
                                            :id="'m2o_src_' + line._key"
                                            v-model="line.inventory_item_id"
                                            :selected-label="line._meta?.name || ''"
                                            size="sm"
                                            placeholder="Pilih barang sumber..."
                                            search-placeholder="Cari nama, kode, atau barcode..."
                                            :api-url="route('inventory.conversions.search-items')"
                                            :api-params="{
                                                outlet_id: form.from_outlet_id,
                                                role: 'source',
                                                initiation_type: form.initiation_type,
                                                exclude_id:
                                                    form.targets[0]?.inventory_item_id || '',
                                            }"
                                            :limit="15"
                                            :min-dropdown-width="320"
                                            option-value="id"
                                            option-label="name"
                                            :clearable="false"
                                            :error="form.errors[`sources.${idx}.inventory_item_id`]"
                                            required
                                            @select="item => (line._meta = item)"
                                        >
                                            <template #option="{ item }">
                                                <div class="space-y-0.5">
                                                    <div
                                                        class="flex items-center justify-between gap-2"
                                                    >
                                                        <span
                                                            class="font-medium text-slate-800 truncate"
                                                        >
                                                            {{ item.name }}
                                                        </span>
                                                        <span
                                                            class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 shrink-0"
                                                        >
                                                            Tersedia:
                                                            {{
                                                                item.available_stock ??
                                                                item.current_stock ??
                                                                0
                                                            }}
                                                            {{ item.uom || 'Pcs' }}
                                                        </span>
                                                    </div>
                                                    <div
                                                        class="text-[10px] text-slate-400 truncate"
                                                    >
                                                        Kode: {{ getItemCode(item) }}
                                                        <span
                                                            v-if="Number(item.reserved_stock || 0) > 0"
                                                            class="text-amber-700 font-medium"
                                                        >
                                                            • Terkunci: {{ item.reserved_stock }}
                                                        </span>
                                                    </div>
                                                </div>
                                            </template>
                                        </AsyncSelectField>
                                        <div
                                            v-if="line._meta"
                                            class="text-[11px] text-slate-500 mt-0.5 flex flex-wrap items-center gap-1"
                                        >
                                            <span>
                                                Tersedia:
                                                <strong
                                                    :class="
                                                        getMetaAvailableStock(line._meta) <= 0
                                                            ? 'text-danger'
                                                            : 'text-slate-700'
                                                    "
                                                >
                                                    {{ getMetaAvailableStock(line._meta) }}
                                                    {{ getItemUom(line._meta) }}
                                                </strong>
                                            </span>
                                            <span
                                                v-if="Number(line._meta.reserved_stock || 0) > 0"
                                                class="px-1.5 py-0.2 rounded bg-amber-50 text-amber-700 border border-amber-200 text-[10px] font-medium"
                                            >
                                                Terkunci: {{ line._meta.reserved_stock }}
                                            </span>
                                            <template v-if="canViewHpp">
                                                <span>
                                                    • HPP:
                                                    {{ formatCurrency(line._meta.average_cost) }}
                                                </span>
                                            </template>
                                        </div>
                                    </td>
                                    <td class="px-2 py-2">
                                        <NumberField
                                            :id="'m2o_src_qty_' + line._key"
                                            v-model="line.qty"
                                            size="sm"
                                            :select-on-focus="true"
                                            :min="0.0001"
                                            :error="
                                                form.errors[`sources.${idx}.qty`] ||
                                                multiSourceStockValidation.getRowError(idx)
                                            "
                                            required
                                        />
                                    </td>
                                    <td
                                        v-if="canViewHpp"
                                        class="px-2.5 py-2.5 text-right whitespace-nowrap font-semibold text-slate-800"
                                    >
                                        {{
                                            formatCurrency(
                                                Number(line.qty || 0) *
                                                    Number(line._meta?.average_cost || 0)
                                            )
                                        }}
                                    </td>
                                    <td class="px-2 py-2 text-center">
                                        <button
                                            type="button"
                                            tabindex="-1"
                                            class="btn btn-flat btn-sm h-[30px] text-slate-400 hover:text-danger cursor-pointer"
                                            :disabled="form.sources.length <= 2"
                                            title="Hapus sumber"
                                            @click="form.sources.splice(idx, 1)"
                                        >
                                            <FontAwesomeIcon :icon="faTrash" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </DrawerTableContainer>
                </div>

                <!-- Divider Arah -->
                <div class="flex items-center gap-2 text-xs text-slate-500">
                    <div class="flex-1 border-t border-slate-200"></div>
                    <span
                        class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 font-semibold"
                    >
                        ↓ Dirakit / Digabung Menjadi
                    </span>
                    <div class="flex-1 border-t border-slate-200"></div>
                </div>

                <!-- Seksi 2: Barang Tujuan (1 SKU Hasil) -->
                <div
                    v-if="form.targets[0]"
                    class="rounded-lg border border-slate-200 bg-slate-50/50 p-3 space-y-2"
                >
                    <h3 class="text-sm font-bold text-slate-800">2. Barang Tujuan (1 SKU Hasil)</h3>
                    <div class="grid grid-cols-1 md:grid-cols-12 gap-2 items-start">
                        <div class="md:col-span-6">
                            <AsyncSelectField
                                id="m2o_target_single"
                                v-model="form.targets[0].inventory_item_id"
                                :selected-label="form.targets[0]._meta?.name || ''"
                                label="Barang Tujuan"
                                size="sm"
                                placeholder="Pilih barang hasil..."
                                search-placeholder="Cari nama, kode, atau barcode..."
                                :api-url="route('inventory.conversions.search-items')"
                                :api-params="{
                                    outlet_id: effectiveToOutletId,
                                    role: 'target',
                                }"
                                :limit="15"
                                :min-dropdown-width="320"
                                option-value="id"
                                option-label="name"
                                :clearable="false"
                                :error="form.errors['targets.0.inventory_item_id']"
                                required
                                @select="item => (form.targets[0]._meta = item)"
                            >
                                <template #option="{ item }">
                                    <div class="space-y-0.5">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-medium text-slate-800 truncate">
                                                {{ item.name }}
                                            </span>
                                            <span
                                                class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 shrink-0"
                                            >
                                                Stok: {{ item.current_stock ?? 0 }}
                                                {{ item.uom || 'Pcs' }}
                                            </span>
                                        </div>
                                        <div class="text-[10px] text-slate-400 truncate">
                                            Kode: {{ getItemCode(item) }}
                                        </div>
                                    </div>
                                </template>
                            </AsyncSelectField>
                            <div
                                v-if="form.targets[0]._meta"
                                class="text-[11px] text-slate-500 mt-0.5"
                            >
                                Stok Tujuan:
                                <span class="font-semibold text-slate-700">
                                    {{ form.targets[0]._meta.current_stock ?? 0 }}
                                    {{ getItemUom(form.targets[0]._meta) }}
                                </span>
                            </div>
                        </div>

                        <div class="md:col-span-3">
                            <NumberField
                                id="m2o_target_qty"
                                v-model="form.targets[0].qty"
                                label="Qty Hasil"
                                size="sm"
                                :min="0.0001"
                                :error="form.errors['targets.0.qty']"
                                required
                                @update:model-value="onManyToOneTargetQtyChange"
                            />
                        </div>

                        <div v-if="canViewHpp" class="md:col-span-3 text-right pt-1">
                            <p class="text-[11px] text-slate-500">Estimasi HPP / Unit</p>
                            <p class="text-sm font-bold text-slate-800">
                                {{ formatCurrency(manyToOneTargetUnitCost) }}
                            </p>
                            <p class="text-[11px] text-slate-400">
                                Total: {{ formatCurrency(manyToOneTotalSourceCost) }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Simpan sebagai Preset -->
                <div
                    v-if="!form.template_id"
                    class="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs"
                >
                    <label class="inline-flex items-center gap-2 cursor-pointer font-medium">
                        <Switch v-model="form.save_as_template" size="sm" />
                        <span>Simpan sebagai Template Banyak-ke-1</span>
                    </label>
                    <div v-if="form.save_as_template" class="flex-1 min-w-[200px]">
                        <TextField
                            id="m2o_tpl_name"
                            v-model="form.template_name"
                            size="sm"
                            placeholder="Nama template (opsional, mis. Paket Hampers A)"
                        />
                    </div>
                </div>
            </div>

            <!-- ================================================================== -->
            <!-- MODE 3: ONE-TO-MANY (PEMECAHAN / DISASSEMBLY 1 -> M)               -->
            <!-- ================================================================== -->
            <div
                v-else-if="form.conversion_type === 'one_to_many'"
                class="border-t border-slate-200 pt-3 space-y-3"
            >
                <!-- Template 1-ke-Banyak & Pengali Batch -->
                <div class="grid grid-cols-1 md:grid-cols-12 gap-2 items-end">
                    <div class="md:col-span-8">
                        <AsyncSelectField
                            id="multi_tpl_one_to_many"
                            v-model="form.template_id"
                            :selected-label="multiTemplateMeta?.name || ''"
                            label="Template Pemecahan (Opsional)"
                            size="sm"
                            placeholder="Pilih preset 1-ke-Banyak..."
                            search-placeholder="Cari template atau barang..."
                            :api-url="route('inventory.conversions.templates.index')"
                            :api-params="{
                                is_active: true,
                                template_type: 'one_to_many',
                                from_outlet_id: form.from_outlet_id,
                                to_outlet_id: effectiveToOutletId,
                            }"
                            :limit="15"
                            :min-dropdown-width="340"
                            option-value="id"
                            :option-label="tpl => tpl.name || 'Preset Pemecahan'"
                            clearable
                            @select="applyMultiTemplate"
                            @clear="clearMultiTemplate"
                        />
                    </div>
                    <div
                        v-if="form.template_id"
                        class="md:col-span-4 flex items-center gap-2 pb-1 text-xs text-slate-700"
                    >
                        <Switch v-model="batchMultiplierEnabled" size="sm" />
                        <span>Pengali Batch Otomatis</span>
                    </div>
                </div>

                <!-- Seksi 1: Barang Sumber (1 SKU Induk) -->
                <div
                    v-if="form.sources[0]"
                    class="rounded-lg border border-slate-200 bg-slate-50/50 p-3 space-y-2"
                >
                    <h3 class="text-sm font-bold text-slate-800">1. Barang Sumber (1 SKU Induk)</h3>
                    <div class="grid grid-cols-1 md:grid-cols-12 gap-2 items-start">
                        <div class="md:col-span-6">
                            <AsyncSelectField
                                id="o2m_source_single"
                                v-model="form.sources[0].inventory_item_id"
                                :selected-label="form.sources[0]._meta?.name || ''"
                                label="Barang Sumber"
                                size="sm"
                                placeholder="Pilih barang induk yang akan dipecah..."
                                search-placeholder="Cari nama, kode, atau barcode..."
                                :api-url="route('inventory.conversions.search-items')"
                                :api-params="{
                                    outlet_id: form.from_outlet_id,
                                    role: 'source',
                                    initiation_type: form.initiation_type,
                                }"
                                :limit="15"
                                :min-dropdown-width="320"
                                option-value="id"
                                option-label="name"
                                :clearable="false"
                                :error="form.errors['sources.0.inventory_item_id']"
                                required
                                @select="onOneToManySourceSelected"
                            >
                                <template #option="{ item }">
                                    <div class="space-y-0.5">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-medium text-slate-800 truncate">
                                                {{ item.name }}
                                            </span>
                                            <span
                                                class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 shrink-0"
                                            >
                                                Tersedia:
                                                {{ item.available_stock ?? item.current_stock ?? 0 }}
                                                {{ item.uom || 'Pcs' }}
                                            </span>
                                        </div>
                                        <div class="text-[10px] text-slate-400 truncate">
                                            Kode: {{ getItemCode(item) }}
                                            <span
                                                v-if="Number(item.reserved_stock || 0) > 0"
                                                class="text-amber-700 font-medium"
                                            >
                                                • Terkunci: {{ item.reserved_stock }}
                                            </span>
                                        </div>
                                    </div>
                                </template>
                            </AsyncSelectField>
                            <div
                                v-if="form.sources[0]._meta"
                                class="text-[11px] text-slate-500 mt-0.5 flex flex-wrap items-center gap-1"
                            >
                                <span>
                                    Tersedia:
                                    <strong
                                        :class="
                                            getMetaAvailableStock(form.sources[0]._meta) <= 0
                                                ? 'text-danger'
                                                : 'text-slate-700'
                                        "
                                    >
                                        {{ getMetaAvailableStock(form.sources[0]._meta) }}
                                        {{ getItemUom(form.sources[0]._meta) }}
                                    </strong>
                                </span>
                                <span
                                    v-if="Number(form.sources[0]._meta.reserved_stock || 0) > 0"
                                    class="px-1.5 py-0.2 rounded bg-amber-50 text-amber-700 border border-amber-200 text-[10px] font-medium"
                                >
                                    Terkunci: {{ form.sources[0]._meta.reserved_stock }}
                                </span>
                                <template v-if="canViewHpp">
                                    <span>
                                        • HPP:
                                        {{ formatCurrency(form.sources[0]._meta.average_cost) }}
                                    </span>
                                </template>
                            </div>
                        </div>

                        <div class="md:col-span-3">
                            <NumberField
                                id="o2m_source_qty"
                                v-model="form.sources[0].qty"
                                label="Qty Sumber"
                                size="sm"
                                :min="0.0001"
                                :error="
                                    form.errors['sources.0.qty'] ||
                                    multiSourceStockValidation.getRowError(0)
                                "
                                required
                                @update:model-value="onOneToManySourceQtyChange"
                            />
                        </div>

                        <div v-if="canViewHpp" class="md:col-span-3 text-right pt-1">
                            <p class="text-[11px] text-slate-500">Total Nilai Sumber</p>
                            <p class="text-sm font-bold text-slate-800">
                                {{ formatCurrency(oneToManyTotalSourceCost) }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Bar Metode Alokasi & Smart Yield Badge -->
                <div
                    class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs"
                >
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="font-semibold text-slate-700">Rumus Rasio HPP:</span>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer">
                            <input
                                v-model="form.allocation_method"
                                type="radio"
                                value="conversion_factor"
                                class="accent-main"
                            />
                            <span>Faktor Rasio (1 : X)</span>
                        </label>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer">
                            <input
                                v-model="form.allocation_method"
                                type="radio"
                                value="sales_value"
                                class="accent-main"
                            />
                            <span>Rasio Nilai Jual (PSAK 14)</span>
                        </label>
                    </div>

                    <!-- Notifikasi Badge Pintar -->
                    <div
                        v-if="smartYieldStatus"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md border text-[11px] font-semibold"
                        :class="smartYieldStatus.badgeClass"
                    >
                        <FontAwesomeIcon :icon="smartYieldStatus.icon" />
                        <span>{{ smartYieldStatus.text }}</span>
                    </div>
                </div>

                <!-- Seksi 2: Daftar Barang Tujuan (Hasil Pecahan) -->
                <div class="space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-bold text-slate-800">
                                2. Barang Tujuan (Hasil Pecahan)
                            </h3>
                            <p class="text-xs text-slate-500">
                                Minimal 2 SKU hasil pecahan. Faktor rasio otomatis terisi jika
                                template 1:1 tersedia.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            @click="addMultiLine('targets')"
                        >
                            <FontAwesomeIcon :icon="faPlus" />
                            <span>Tambah Hasil</span>
                        </button>
                    </div>

                    <div v-if="form.errors.targets" class="text-danger text-xs">
                        {{ form.errors.targets }}
                    </div>

                    <DrawerTableContainer
                        aria-label="Daftar barang tujuan pemecahan"
                        :active-row-context="oneToManyNav.activeRowContext.value"
                    >
                        <table
                            class="w-full text-xs text-left border-collapse"
                            :class="canViewHpp ? 'min-w-[820px]' : 'min-w-[660px]'"
                        >
                            <thead
                                class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                            >
                                <tr>
                                    <th class="px-2.5 py-2 w-10 text-center">#</th>
                                    <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">
                                        Barang Tujuan <span class="text-danger">*</span>
                                    </th>
                                    <th
                                        v-if="form.allocation_method === 'conversion_factor'"
                                        class="px-2.5 py-2 min-w-[120px]"
                                    >
                                        Faktor (1 : X) <span class="text-danger">*</span>
                                    </th>
                                    <th class="px-2.5 py-2 min-w-[110px]">
                                        Qty Hasil <span class="text-danger">*</span>
                                    </th>
                                    <th class="px-2.5 py-2 min-w-[85px] text-right">Porsi (%)</th>
                                    <th
                                        v-if="canViewHpp"
                                        class="px-2.5 py-2 min-w-[140px] text-right"
                                    >
                                        Estimasi HPP Hasil
                                    </th>
                                    <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody
                                :ref="el => (oneToManyNav.tableBodyRef.value = el)"
                                class="divide-y divide-slate-100 bg-white"
                            >
                                <tr
                                    v-for="(line, idx) in form.targets"
                                    :key="line._key"
                                    :data-nav-row="idx"
                                    class="align-top"
                                    :class="oneToManyNav.rowNavClass(idx)"
                                >
                                    <td
                                        class="px-2.5 py-2.5 text-center font-semibold text-slate-400"
                                    >
                                        {{ idx + 1 }}
                                    </td>
                                    <td class="px-2 py-2 table-sticky-col">
                                        <AsyncSelectField
                                            :id="'o2m_tgt_' + line._key"
                                            v-model="line.inventory_item_id"
                                            :selected-label="line._meta?.name || ''"
                                            size="sm"
                                            placeholder="Pilih barang tujuan..."
                                            search-placeholder="Cari nama, kode, atau barcode..."
                                            :api-url="route('inventory.conversions.search-items')"
                                            :api-params="{
                                                outlet_id: effectiveToOutletId,
                                                role: 'target',
                                                exclude_id:
                                                    form.sources[0]?.inventory_item_id || '',
                                            }"
                                            :limit="15"
                                            :min-dropdown-width="320"
                                            option-value="id"
                                            option-label="name"
                                            :clearable="false"
                                            :error="form.errors[`targets.${idx}.inventory_item_id`]"
                                            required
                                            @select="item => onOneToManyTargetSelected(idx, item)"
                                        >
                                            <template #option="{ item }">
                                                <div class="space-y-0.5">
                                                    <div
                                                        class="flex items-center justify-between gap-2"
                                                    >
                                                        <span
                                                            class="font-medium text-slate-800 truncate"
                                                        >
                                                            {{ item.name }}
                                                        </span>
                                                        <span
                                                            class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 shrink-0"
                                                        >
                                                            Stok: {{ item.current_stock ?? 0 }}
                                                            {{ item.uom || 'Pcs' }}
                                                        </span>
                                                    </div>
                                                    <div
                                                        class="text-[10px] text-slate-400 truncate"
                                                    >
                                                        Kode: {{ getItemCode(item) }}
                                                    </div>
                                                </div>
                                            </template>
                                        </AsyncSelectField>
                                        <div
                                            v-if="line._meta"
                                            class="text-[11px] text-slate-500 mt-0.5 flex flex-wrap items-center gap-1.5"
                                        >
                                            <span>
                                                Stok:
                                                <strong class="text-slate-700">
                                                    {{ line._meta.current_stock ?? 0 }}
                                                    {{ getItemUom(line._meta) }}
                                                </strong>
                                            </span>
                                            <span
                                                v-if="
                                                    form.allocation_method === 'sales_value' &&
                                                    Number(line._meta.selling_price || 0) > 0
                                                "
                                            >
                                                • Harga Jual:
                                                {{ formatCurrency(line._meta.selling_price) }}
                                            </span>
                                            <span
                                                v-if="line._auto_factor"
                                                class="px-1.5 py-0.2 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10px] font-medium"
                                            >
                                                Auto Template
                                            </span>
                                        </div>
                                    </td>
                                    <td
                                        v-if="form.allocation_method === 'conversion_factor'"
                                        class="px-2 py-2"
                                    >
                                        <NumberField
                                            :id="'o2m_tgt_factor_' + line._key"
                                            v-model="line.conversion_factor"
                                            size="sm"
                                            :select-on-focus="true"
                                            :min="0.0001"
                                            placeholder="25"
                                            :error="form.errors[`targets.${idx}.conversion_factor`]"
                                            required
                                            @update:model-value="line._auto_factor = false"
                                        />
                                    </td>
                                    <td class="px-2 py-2">
                                        <NumberField
                                            :id="'o2m_tgt_qty_' + line._key"
                                            v-model="line.qty"
                                            size="sm"
                                            :select-on-focus="true"
                                            :min="0.0001"
                                            placeholder="1"
                                            :error="form.errors[`targets.${idx}.qty`]"
                                            required
                                        />
                                    </td>
                                    <td
                                        class="px-2.5 py-2.5 text-right whitespace-nowrap font-semibold text-slate-700"
                                    >
                                        {{
                                            oneToManyPreview[idx]
                                                ? `${(oneToManyPreview[idx].ratio * 100).toFixed(1)}%`
                                                : '-'
                                        }}
                                    </td>
                                    <td
                                        v-if="canViewHpp"
                                        class="px-2.5 py-2.5 text-right whitespace-nowrap"
                                    >
                                        <div class="font-semibold text-slate-800">
                                            {{
                                                formatCurrency(oneToManyPreview[idx]?.unitCost ?? 0)
                                            }}
                                        </div>
                                        <div class="text-[11px] text-slate-400">
                                            Total:
                                            {{
                                                formatCurrency(
                                                    oneToManyPreview[idx]?.totalCost ?? 0
                                                )
                                            }}
                                        </div>
                                    </td>
                                    <td class="px-2 py-2 text-center">
                                        <button
                                            type="button"
                                            tabindex="-1"
                                            class="btn btn-flat btn-sm h-[30px] text-slate-400 hover:text-danger cursor-pointer"
                                            :disabled="form.targets.length <= 2"
                                            title="Hapus hasil"
                                            @click="form.targets.splice(idx, 1)"
                                        >
                                            <FontAwesomeIcon :icon="faTrash" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </DrawerTableContainer>
                </div>

                <!-- Simpan sebagai Preset -->
                <div
                    v-if="!form.template_id"
                    class="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs"
                >
                    <label class="inline-flex items-center gap-2 cursor-pointer font-medium">
                        <Switch v-model="form.save_as_template" size="sm" />
                        <span>Simpan sebagai Template 1-ke-Banyak</span>
                    </label>
                    <div v-if="form.save_as_template" class="flex-1 min-w-[200px]">
                        <TextField
                            id="o2m_tpl_name"
                            v-model="form.template_name"
                            size="sm"
                            placeholder="Nama template (opsional, mis. Pecah Beras 25Kg)"
                        />
                    </div>
                </div>
            </div>
            </form>
        </template>

        <DraftFormFooter
            :processing="form.processing"
            :saving-draft="savingDraft"
            :show-draft-button="canUseDraft && !isRevisingRejected"
            @cancel="handleCancel"
            @save-draft="saveDraft()"
        >
            <template #primary>
                <button
                    type="button"
                    class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                    :disabled="
                        form.processing ||
                        (!isRevisingRejected && !form.isDirty) ||
                        !canSubmitForm ||
                        hasStockShortage
                    "
                    @click="submit()"
                >
                    <FontAwesomeIcon
                        v-if="form.processing"
                        :icon="faSpinner"
                        class="animate-spin"
                    />
                    <span>{{ primaryActionLabel }}</span>
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, nextTick } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faCircleCheck,
    faCircleInfo,
    faPlus,
    faRepeat,
    faSpinner,
    faTrash,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import TextField from '@/Components/Form/TextField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InitiationTypeSwitch from '@/Components/Inventory/InitiationTypeSwitch.vue'
import { useAuth } from '@/Composable/useAuth'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import { useInventoryStockValidation } from '@/Composable/useInventoryStockValidation'
import { useToastStore } from '@/store/toast'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'

const props = defineProps({
    conversionId: {
        type: String,
        default: null,
    },
    requiresSupervision: {
        type: Boolean,
        default: false,
    },
    conversionSettings: {
        type: Object,
        default: () => ({
            workflow_mode: 'direct',
            allow_cross_outlet: false,
            show_hpp: true,
        }),
    },
    allowCrossOutletConversion: {
        type: Boolean,
        default: false,
    },
    businessOutlets: {
        type: Array,
        default: () => [],
    },
    canViewHpp: {
        type: Boolean,
        default: false,
    },
    allowNegativeStock: {
        type: Boolean,
        default: false,
    },
    initialData: {
        type: Object,
        default: null,
    },
    initialDraft: {
        type: Object,
        default: null,
    },
})

const emit = defineEmits(['refresh'])

const { outlets: userOutlets, selectedOutlet, isRoot } = useAuth()
const toastStore = useToastStore()

const isLoading = ref(false)
const isReady = ref(false)
const loadedData = ref(props.initialData || null)
const isEditMode = computed(() => Boolean(props.conversionId))
const isRevisingRejected = computed(() => loadedData.value?.status === 'rejected')
const rejectionBannerText = computed(
    () => loadedData.value?.rejection_reason || loadedData.value?.notes || ''
)
const isCrossOutlet = ref(false)
const multiTemplateMeta = ref(null)
const batchMultiplierEnabled = ref(true)
let rowKeyCounter = 0

const conversionTypeOptions = [
    {
        value: 'one_to_one',
        title: '1-ke-1',
        badge: '1 : 1',
        desc: 'Pecah/gabung 2 SKU, mendukung banyak baris sekaligus.',
    },
    {
        value: 'many_to_one',
        title: 'Banyak-ke-1',
        badge: 'N → 1',
        desc: 'Perakitan / bundling beberapa bahan menjadi 1 SKU.',
    },
    {
        value: 'one_to_many',
        title: '1-ke-Banyak',
        badge: '1 → M',
        desc: 'Pemecahan 1 SKU induk menjadi banyak SKU hasil.',
    },
]

const outletOptions = computed(() =>
    (userOutlets.value || []).map(o => ({
        value: String(o.id),
        label: o.name,
    }))
)

const destinationOutletCandidates = computed(() => {
    const source =
        props.businessOutlets?.length > 0 ? props.businessOutlets : userOutlets.value || []
    return source.map(o => ({
        value: String(o.id),
        label: o.name,
    }))
})

const defaultOutletId = computed(() => {
    if (selectedOutlet.value?.id) return String(selectedOutlet.value.id)
    if (outletOptions.value.length === 1) return outletOptions.value[0].value
    return ''
})

const makeMultiLine = (qty = 1, conversionFactor = null) => ({
    _key: ++rowKeyCounter,
    inventory_item_id: '',
    qty,
    conversion_factor: conversionFactor,
    _base_qty: qty,
    _auto_factor: false,
    _meta: null,
    notes: '',
})

const form = useForm({
    from_outlet_id: defaultOutletId.value,
    to_outlet_id: defaultOutletId.value,
    initiation_type: 'push',
    conversion_type: 'one_to_one',
    allocation_method: 'conversion_factor',
    template_id: '',
    save_as_template: false,
    template_name: '',
    is_draft: false,
    notes: '',
    items: [],
    sources: [],
    targets: [],
})

const {
    draftMeta,
    staleWarnings,
    savingDraft,
    canUseDraft,
    saveDraft,
    draftSaverFn,
    applyDraftId,
    onPublished,
} = useDocumentDraft({
    documentType: 'stock_conversion',
    isEdit: isEditMode,
    initialDraft: props.initialDraft,
    getOutletId: () => (isPullMode.value ? form.to_outlet_id || null : form.from_outlet_id || null),
    getPayload: () => ({
        outlet_id: isPullMode.value ? form.to_outlet_id || null : form.from_outlet_id || null,
        from_outlet_id: form.from_outlet_id || null,
        target_outlet_id: isCrossOutlet.value ? form.to_outlet_id || null : form.from_outlet_id || null,
        to_outlet_id: isCrossOutlet.value ? form.to_outlet_id || null : form.from_outlet_id || null,
        initiation_type: form.initiation_type,
        is_cross_outlet: Boolean(isCrossOutlet.value),
        conversion_type: form.conversion_type,
        mode: form.conversion_type,
        allocation_method: form.allocation_method || null,
        template_id: form.template_id || null,
        save_as_template: Boolean(form.save_as_template),
        template_name: form.template_name || '',
        notes: form.notes || '',
        items: form.items.map(i => ({ ...i })),
        input_items: form.sources.map(s => ({ ...s })),
        output_items: form.targets.map(t => ({ ...t })),
    }),
    getSummaryMeta: () => ({
        mode: form.conversion_type,
        item_count:
            form.conversion_type === 'one_to_one'
                ? form.items.length
                : form.sources.length + form.targets.length,
    }),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const isPullMode = computed(() => isCrossOutlet.value && form.initiation_type === 'pull')
const showInitiationSwitch = computed(
    () =>
        isCrossOutlet.value &&
        Boolean(props.conversionSettings?.allow_stock_request) &&
        !isEditMode.value
)

const destinationOutletOptions = computed(() =>
    destinationOutletCandidates.value.filter(o => o.value !== String(form.from_outlet_id))
)

const providerOutletOptions = computed(() =>
    destinationOutletCandidates.value.filter(o => o.value !== String(form.to_outlet_id))
)

const onInitiationTypeChange = type => {
    if (isEditMode.value) return
    form.items = []
    if (form.conversion_type !== 'one_to_one') {
        initMultiTypeDefaults(form.conversion_type)
    }
    if (type === 'pull') {
        form.to_outlet_id = defaultOutletId.value
        form.from_outlet_id = ''
    } else {
        form.from_outlet_id = defaultOutletId.value
        form.to_outlet_id = ''
    }
}

const hasDestinationAccess = computed(() => {
    if (isRoot.value || !isCrossOutlet.value) return true
    if (!form.to_outlet_id) return true
    return outletOptions.value.some(o => o.value === String(form.to_outlet_id))
})

const isForcedWithReceipt = computed(() => {
    return (
        isCrossOutlet.value &&
        Boolean(form.to_outlet_id) &&
        !hasDestinationAccess.value &&
        props.conversionSettings?.workflow_mode !== 'with_receipt'
    )
})

const effectiveWorkflowMode = computed(() => {
    if (isCrossOutlet.value && form.to_outlet_id && !hasDestinationAccess.value) {
        return 'with_receipt'
    }
    return props.conversionSettings?.workflow_mode || 'direct'
})

const effectiveToOutletId = computed(() =>
    isCrossOutlet.value ? form.to_outlet_id : form.from_outlet_id
)

const canAddRow = computed(() => {
    if (!form.from_outlet_id) return false
    if (isCrossOutlet.value && !form.to_outlet_id) return false
    return true
})

const canSubmitForm = computed(() => {
    if (!canAddRow.value) return false
    if (form.conversion_type === 'one_to_one') {
        return form.items.length > 0
    }
    if (form.conversion_type === 'many_to_one') {
        return (
            form.sources.length >= 2 &&
            form.targets.length === 1 &&
            form.sources.every(s => Boolean(s.inventory_item_id)) &&
            Boolean(form.targets[0]?.inventory_item_id)
        )
    }
    return (
        form.sources.length === 1 &&
        form.targets.length >= 2 &&
        Boolean(form.sources[0]?.inventory_item_id) &&
        form.targets.every(t => Boolean(t.inventory_item_id))
    )
})

const activeFlowLabel = computed(() => {
    if (isPullMode.value) {
        return 'Diminta → Validasi Gudang → Terima → Selesai'
    }
    const isReceipt = effectiveWorkflowMode.value === 'with_receipt'
    if (props.requiresSupervision) {
        return isReceipt
            ? 'Draf → Ajukan → Approval → Terima → Selesai'
            : 'Draf → Ajukan → Approval → Selesai'
    }
    return isReceipt ? 'Draf → Terapkan → Terima → Selesai' : 'Draf → Terapkan → Selesai'
})

const primaryActionLabel = computed(() => {
    if (isRevisingRejected.value) {
        return isPullMode.value || props.requiresSupervision ? 'Ajukan Ulang' : 'Revisi & Terapkan'
    }
    if (isPullMode.value) {
        return 'Kirim Permintaan Konversi'
    }
    return props.requiresSupervision ? 'Ajukan Persetujuan' : 'Terapkan Konversi'
})

const getItemCode = item =>
    item?.code || item?.sku || item?.product_item?.sku || item?.product_item?.product?.code || '-'

const getItemBarcode = item => item?.barcode || item?.product_item?.barcode || null

const getItemUom = item => {
    if (!item) return 'Pcs'
    if (typeof item.uom === 'string') return item.uom || 'Pcs'
    return item.uom?.code || 'Pcs'
}

const formatTemplateLabel = tpl => {
    if (!tpl) return ''
    if (tpl.name) return tpl.name
    const srcName = tpl.source_inventory_item?.name || 'Barang'
    const tgtName = tpl.target_inventory_item?.name || 'Barang'
    const arrow = tpl.is_bidirectional ? '⇄' : '→'
    if (tpl.suggested_reversed) {
        return `${tgtName} (${tpl.target_qty}) ${arrow} ${srcName} (${tpl.source_qty})`
    }
    return `${srcName} (${tpl.source_qty}) ${arrow} ${tgtName} (${tpl.target_qty})`
}

const getMetaAvailableStock = meta => {
    if (!meta) return 0
    if (meta.available_stock !== undefined && meta.available_stock !== null) {
        return Number(meta.available_stock)
    }
    return Number(meta.current_stock ?? 0) - Math.max(0, Number(meta.reserved_stock ?? 0))
}

const oneToOneStockValidation = useInventoryStockValidation({
    rows: computed(() => form.items),
    allowNegativeStock: computed(() => props.allowNegativeStock),
    getItemId: row => row.source_inventory_item_id,
    getDemand: row => Number(row.source_qty || 0),
    getCurrentStock: row => Number(row._source_meta?.current_stock ?? 0),
    getReservedStock: row => Math.max(0, Number(row._source_meta?.reserved_stock ?? 0)),
    getAvailableStock: row => getMetaAvailableStock(row._source_meta),
    getName: row => row._source_meta?.name || 'Barang sumber',
    getUom: row => getItemUom(row._source_meta),
    enabled: () => form.conversion_type === 'one_to_one',
})

const multiSourceStockValidation = useInventoryStockValidation({
    rows: computed(() => form.sources),
    allowNegativeStock: computed(() => props.allowNegativeStock),
    getItemId: line => line.inventory_item_id,
    getDemand: line => Number(line.qty || 0),
    getCurrentStock: line => Number(line._meta?.current_stock ?? 0),
    getReservedStock: line => Math.max(0, Number(line._meta?.reserved_stock ?? 0)),
    getAvailableStock: line => getMetaAvailableStock(line._meta),
    getName: line => line._meta?.name || 'Barang sumber',
    getUom: line => getItemUom(line._meta),
    enabled: () => form.conversion_type !== 'one_to_one',
})

const hasStockShortage = computed(() =>
    form.conversion_type === 'one_to_one'
        ? oneToOneStockValidation.hasStockShortage.value
        : multiSourceStockValidation.hasStockShortage.value
)

const stockShortageSummary = computed(() =>
    form.conversion_type === 'one_to_one'
        ? oneToOneStockValidation.stockShortageSummary.value
        : multiSourceStockValidation.stockShortageSummary.value
)

const buildItemMetaFromRelation = (
    item,
    stock = 0,
    averageCost = 0,
    sellingPrice = 0,
    reservedStock = 0,
    availableStock = null
) => {
    if (!item) return null
    const cur = Number(stock || 0)
    const res = Math.max(0, Number(reservedStock || 0))
    return {
        id: item.id,
        name: item.name,
        code: item.sku || item.product_item?.sku || item.product_item?.product?.code || null,
        sku: item.sku || item.product_item?.sku || null,
        barcode: item.barcode || item.product_item?.barcode || null,
        uom: item.uom?.code || 'Pcs',
        current_stock: cur,
        reserved_stock: res,
        available_stock:
            availableStock !== null && availableStock !== undefined
                ? Number(availableStock)
                : cur - res,
        average_cost: Number(averageCost || 0),
        selling_price: Number(sellingPrice || 0),
    }
}

const estimateRowTotalCost = row => {
    const unitCost = Number(row._source_meta?.average_cost || 0)
    return Number(row.source_qty || 0) * unitCost
}

const estimateTargetUnitCost = row => {
    const total = estimateRowTotalCost(row)
    const targetQty = Number(row.target_qty || 0)
    return targetQty > 0 ? total / targetQty : 0
}

const grandTotalCost = computed(() =>
    form.items.reduce((sum, row) => sum + estimateRowTotalCost(row), 0)
)

// Many-to-One Costing Preview
const manyToOneTotalSourceCost = computed(() =>
    form.sources.reduce(
        (sum, line) => sum + Number(line.qty || 0) * Number(line._meta?.average_cost || 0),
        0
    )
)

const manyToOneTargetUnitCost = computed(() => {
    const targetQty = Number(form.targets[0]?.qty || 0)
    return targetQty > 0 ? manyToOneTotalSourceCost.value / targetQty : 0
})

// One-to-Many Costing Preview & Smart Yield Badge
const oneToManyTotalSourceCost = computed(() => {
    const src = form.sources[0]
    if (!src) return 0
    return Number(src.qty || 0) * Number(src._meta?.average_cost || 0)
})

const smartYieldStatus = computed(() => {
    if (form.conversion_type !== 'one_to_many' || form.allocation_method !== 'conversion_factor') {
        return null
    }
    const src = form.sources[0]
    const sourceQty = Number(src?.qty || 0)
    if (sourceQty <= 0) return null

    let totalEquivalent = 0
    let hasValidTarget = false
    for (const line of form.targets) {
        const qty = Number(line.qty || 0)
        const factor = Number(line.conversion_factor || 0)
        if (qty > 0 && factor > 0) {
            hasValidTarget = true
            totalEquivalent += qty / factor
        }
    }
    if (!hasValidTarget) return null

    const yieldPct = (totalEquivalent / sourceQty) * 100
    const uom = getItemUom(src?._meta)
    const eqLabel = `${Number(totalEquivalent.toFixed(4))} / ${sourceQty} ${uom}`

    if (yieldPct > 100.5) {
        return {
            badgeClass: 'bg-amber-50 border-amber-200 text-amber-800',
            icon: faTriangleExclamation,
            text: `Melebihi estimasi hasil (+${(yieldPct - 100).toFixed(1)}% • ${eqLabel})`,
        }
    }
    if (yieldPct < 99.5) {
        return {
            badgeClass: 'bg-sky-50 border-sky-200 text-sky-800',
            icon: faCircleInfo,
            text: `Tersisa ${(100 - yieldPct).toFixed(1)}% belum dipecah (${eqLabel})`,
        }
    }
    return {
        badgeClass: 'bg-emerald-50 border-emerald-200 text-emerald-800',
        icon: faCircleCheck,
        text: `Pas 100% sesuai estimasi (${eqLabel})`,
    }
})

const oneToManyPreview = computed(() => {
    if (form.conversion_type !== 'one_to_many' || form.targets.length === 0) return []
    const totalCost = oneToManyTotalSourceCost.value
    const weights = form.targets.map(line => {
        const qty = Number(line.qty || 0)
        if (qty <= 0) return 0
        if (form.allocation_method === 'conversion_factor') {
            const factor = Number(line.conversion_factor || 0)
            return factor > 0 ? qty / factor : qty
        }
        return qty * Number(line._meta?.selling_price || 0)
    })

    let effectiveWeights = weights
    if (weights.reduce((a, b) => a + b, 0) <= 0) {
        effectiveWeights = form.targets.map(l => Math.max(0, Number(l.qty || 0)))
    }
    const totalWeight = effectiveWeights.reduce((a, b) => a + b, 0)
    if (totalWeight <= 0) return form.targets.map(() => ({ ratio: 0, totalCost: 0, unitCost: 0 }))

    let maxIdx = 0
    let maxWeight = -1
    effectiveWeights.forEach((w, idx) => {
        if (w > maxWeight) {
            maxWeight = w
            maxIdx = idx
        }
    })

    let sumOther = 0
    const result = effectiveWeights.map((w, idx) => {
        const ratio = w / totalWeight
        if (idx === maxIdx) return { ratio, totalCost: 0, unitCost: 0 }
        const c = Math.round(totalCost * ratio * 10000) / 10000
        sumOther += c
        const qty = Number(form.targets[idx]?.qty || 0)
        return { ratio, totalCost: c, unitCost: qty > 0 ? c / qty : 0 }
    })

    const maxCost = Math.max(0, Math.round((totalCost - sumOther) * 10000) / 10000)
    const maxQty = Number(form.targets[maxIdx]?.qty || 0)
    result[maxIdx] = {
        ratio: effectiveWeights[maxIdx] / totalWeight,
        totalCost: maxCost,
        unitCost: maxQty > 0 ? maxCost / maxQty : 0,
    }
    return result
})

const formatCurrency = val =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val || 0))

const initMultiTypeDefaults = type => {
    form.template_id = ''
    multiTemplateMeta.value = null
    form.save_as_template = false
    form.template_name = ''

    if (type === 'many_to_one') {
        form.sources = [makeMultiLine(1), makeMultiLine(1)]
        form.targets = [makeMultiLine(1)]
    } else if (type === 'one_to_many') {
        form.allocation_method = 'conversion_factor'
        form.sources = [makeMultiLine(1)]
        form.targets = [makeMultiLine(1, 1), makeMultiLine(1, 1)]
    } else {
        form.sources = []
        form.targets = []
    }
}

const setConversionType = type => {
    if (form.conversion_type === type) return
    form.conversion_type = type
    if (type === 'one_to_one') {
        form.sources = []
        form.targets = []
        form.template_id = ''
        multiTemplateMeta.value = null
    } else {
        form.items = []
        initMultiTypeDefaults(type)
    }
}

const setCrossOutlet = val => {
    isCrossOutlet.value = val
    if (!val) {
        form.initiation_type = 'push'
        form.from_outlet_id = form.from_outlet_id || defaultOutletId.value
        form.to_outlet_id = form.from_outlet_id
    } else if (form.initiation_type === 'pull') {
        form.to_outlet_id = defaultOutletId.value
        form.from_outlet_id = ''
    } else {
        form.to_outlet_id = ''
    }
    form.items = []
    if (form.conversion_type !== 'one_to_one') {
        initMultiTypeDefaults(form.conversion_type)
    }
}

watch(
    () => form.from_outlet_id,
    val => {
        if (!isReady.value) return
        if (!isCrossOutlet.value) {
            form.to_outlet_id = val
        } else if (!isPullMode.value && form.to_outlet_id === val) {
            form.to_outlet_id = ''
        }
        form.items = []
        if (form.conversion_type !== 'one_to_one') {
            initMultiTypeDefaults(form.conversion_type)
        }
    }
)

watch(
    () => form.to_outlet_id,
    val => {
        if (!isReady.value) return
        if (isCrossOutlet.value) {
            if (isPullMode.value && form.from_outlet_id === val) {
                form.from_outlet_id = ''
            }
            form.items = []
            if (form.conversion_type !== 'one_to_one') {
                initMultiTypeDefaults(form.conversion_type)
            }
        }
    }
)

const addRow = () => {
    form.items.push({
        _key: ++rowKeyCounter,
        template_id: '',
        _ratio: null,
        _reversed: false,
        _template_meta: null,
        _source_meta: null,
        _target_meta: null,
        source_inventory_item_id: '',
        target_inventory_item_id: '',
        source_qty: 1,
        target_qty: 1,
        save_as_template: false,
        notes: '',
    })
}

const removeRow = index => {
    form.items.splice(index, 1)
}

const addMultiLine = key => {
    form[key].push(makeMultiLine(1, key === 'targets' ? 1 : null))
}

const oneToOneNav = useTableKeyboardNav({
    getRowContext: idx => {
        const row = form.items[idx]
        if (!row) return null
        return {
            index: idx,
            title: row._source_meta?.name || 'Pilih barang sumber...',
            subtitle: row._target_meta?.name ? `→ ${row._target_meta.name}` : '',
        }
    },
    onLastRowEnter: () => {
        addRow()
        oneToOneNav.focusRowFirstInput(form.items.length - 1)
    },
})

const manyToOneNav = useTableKeyboardNav({
    getRowContext: idx => {
        const line = form.sources[idx]
        if (!line) return null
        return {
            index: idx,
            title: line._meta?.name || 'Pilih barang sumber...',
            subtitle: line._meta?.sku || '',
        }
    },
    onLastRowEnter: () => {
        addMultiLine('sources')
        manyToOneNav.focusRowFirstInput(form.sources.length - 1)
    },
})

const oneToManyNav = useTableKeyboardNav({
    getRowContext: idx => {
        const line = form.targets[idx]
        if (!line) return null
        return {
            index: idx,
            title: line._meta?.name || 'Pilih barang tujuan...',
            subtitle: line._meta?.sku || '',
        }
    },
    onLastRowEnter: () => {
        addMultiLine('targets')
        oneToManyNav.focusRowFirstInput(form.targets.length - 1)
    },
})

const applyMultiTemplate = tpl => {
    if (!tpl) {
        clearMultiTemplate()
        return
    }
    multiTemplateMeta.value = tpl
    batchMultiplierEnabled.value = true
    form.save_as_template = false

    if (tpl.allocation_method) {
        form.allocation_method = tpl.allocation_method
    }

    const mapLine = l => ({
        _key: ++rowKeyCounter,
        inventory_item_id: l.inventory_item_id,
        qty: Number(l.qty || 1),
        conversion_factor: l.conversion_factor ? Number(l.conversion_factor) : null,
        _base_qty: Number(l.qty || 1),
        _auto_factor: false,
        _meta: buildItemMetaFromRelation(
            l.inventory_item,
            l.current_stock ?? 0,
            l.average_cost ?? 0,
            l.selling_price ?? 0,
            l.reserved_stock ?? 0,
            l.available_stock ?? null
        ),
        notes: '',
    })

    form.sources = (tpl.lines || []).filter(l => l.role === 'source').map(mapLine)
    form.targets = (tpl.lines || []).filter(l => l.role === 'target').map(mapLine)
}

const clearMultiTemplate = () => {
    form.template_id = ''
    multiTemplateMeta.value = null
}

const onManyToOneTargetQtyChange = () => {
    if (!form.template_id || !batchMultiplierEnabled.value) return
    const target = form.targets[0]
    const baseTarget = Number(target?._base_qty || 0)
    const currentTarget = Number(target?.qty || 0)
    if (baseTarget <= 0 || currentTarget <= 0) return

    const multiplier = currentTarget / baseTarget
    form.sources.forEach(src => {
        const baseSrc = Number(src._base_qty || 0)
        if (baseSrc > 0) {
            src.qty = Number((baseSrc * multiplier).toFixed(4))
        }
    })
}

const onOneToManySourceQtyChange = () => {
    if (!form.template_id || !batchMultiplierEnabled.value) return
    const source = form.sources[0]
    const baseSource = Number(source?._base_qty || 0)
    const currentSource = Number(source?.qty || 0)
    if (baseSource <= 0 || currentSource <= 0) return

    const multiplier = currentSource / baseSource
    form.targets.forEach(tgt => {
        const baseTgt = Number(tgt._base_qty || 0)
        if (baseTgt > 0) {
            tgt.qty = Number((baseTgt * multiplier).toFixed(4))
        }
    })
}

const resolveFactorsForTargets = async targetIndices => {
    const sourceId = form.sources[0]?.inventory_item_id
    if (!sourceId || form.conversion_type !== 'one_to_many') return

    const indices = targetIndices.filter(idx => Boolean(form.targets[idx]?.inventory_item_id))
    if (indices.length === 0) return

    const targetIds = indices.map(idx => form.targets[idx].inventory_item_id)
    try {
        const res = await axios.get(route('inventory.conversions.resolve-factors'), {
            params: {
                source_inventory_item_id: sourceId,
                target_inventory_item_ids: targetIds,
            },
        })
        const factors = res.data?.data || {}
        indices.forEach(idx => {
            const line = form.targets[idx]
            const match = factors[line.inventory_item_id]
            if (match && Number(match.conversion_factor) > 0) {
                line.conversion_factor = Number(match.conversion_factor)
                line._auto_factor = true
            }
        })
    } catch {
        // Silent fallback: user can fill factor manually
    }
}

const onOneToManySourceSelected = item => {
    form.sources[0]._meta = item
    const indices = form.targets.map((_, i) => i)
    resolveFactorsForTargets(indices)
}

const onOneToManyTargetSelected = (idx, item) => {
    form.targets[idx]._meta = item
    resolveFactorsForTargets([idx])
}

const applyTemplate = (index, tpl) => {
    const row = form.items[index]
    if (!tpl) {
        clearTemplate(index)
        return
    }

    row._template_meta = tpl
    const useReversed = Boolean(tpl.suggested_reversed && tpl.is_bidirectional)
    row._reversed = useReversed

    if (useReversed) {
        row.source_inventory_item_id = tpl.target_inventory_item_id
        row.target_inventory_item_id = tpl.source_inventory_item_id
        row.source_qty = Number(tpl.target_qty || 1)
        row.target_qty = Number(tpl.source_qty || 1)
        row._ratio = Number(tpl.source_qty) / Number(tpl.target_qty || 1)
        row._source_meta = buildItemMetaFromRelation(
            tpl.target_inventory_item,
            tpl.target_at_from_stock ?? 0,
            tpl.target_average_cost ?? 0,
            0,
            tpl.target_at_from_reserved_stock ?? 0,
            tpl.target_at_from_available_stock ?? null
        )
        row._target_meta = buildItemMetaFromRelation(
            tpl.source_inventory_item,
            tpl.source_at_to_stock ?? 0
        )
    } else {
        row.source_inventory_item_id = tpl.source_inventory_item_id
        row.target_inventory_item_id = tpl.target_inventory_item_id
        row.source_qty = Number(tpl.source_qty || 1)
        row.target_qty = Number(tpl.target_qty || 1)
        row._ratio = Number(tpl.target_qty) / Number(tpl.source_qty || 1)
        row._source_meta = buildItemMetaFromRelation(
            tpl.source_inventory_item,
            tpl.source_current_stock ?? 0,
            tpl.source_average_cost ?? 0,
            0,
            tpl.source_reserved_stock ?? 0,
            tpl.source_available_stock ?? null
        )
        row._target_meta = buildItemMetaFromRelation(
            tpl.target_inventory_item,
            tpl.target_current_stock ?? 0
        )
    }
    row.save_as_template = false
}

const clearTemplate = index => {
    const row = form.items[index]
    row.template_id = ''
    row._template_meta = null
    row._ratio = null
    row._reversed = false
}

const canFlipRow = row => Boolean(row.template_id && row._template_meta?.is_bidirectional)

const flipRow = index => {
    const row = form.items[index]
    const tpl = row._template_meta
    if (!tpl || !tpl.is_bidirectional) return

    row._reversed = !row._reversed
    if (row._reversed) {
        row.source_inventory_item_id = tpl.target_inventory_item_id
        row.target_inventory_item_id = tpl.source_inventory_item_id
        row.source_qty = Number(tpl.target_qty || 1)
        row.target_qty = Number(tpl.source_qty || 1)
        row._ratio = Number(tpl.source_qty) / Number(tpl.target_qty || 1)
        row._source_meta = buildItemMetaFromRelation(
            tpl.target_inventory_item,
            tpl.target_at_from_stock ?? 0,
            tpl.target_average_cost ?? 0,
            0,
            tpl.target_at_from_reserved_stock ?? 0,
            tpl.target_at_from_available_stock ?? null
        )
        row._target_meta = buildItemMetaFromRelation(
            tpl.source_inventory_item,
            tpl.source_at_to_stock ?? 0
        )
    } else {
        row.source_inventory_item_id = tpl.source_inventory_item_id
        row.target_inventory_item_id = tpl.target_inventory_item_id
        row.source_qty = Number(tpl.source_qty || 1)
        row.target_qty = Number(tpl.target_qty || 1)
        row._ratio = Number(tpl.target_qty) / Number(tpl.source_qty || 1)
        row._source_meta = buildItemMetaFromRelation(
            tpl.source_inventory_item,
            tpl.source_current_stock ?? 0,
            tpl.source_average_cost ?? 0,
            0,
            tpl.source_reserved_stock ?? 0,
            tpl.source_available_stock ?? null
        )
        row._target_meta = buildItemMetaFromRelation(
            tpl.target_inventory_item,
            tpl.target_current_stock ?? 0
        )
    }
}

const onSourceSelected = (index, item) => {
    const row = form.items[index]
    row._source_meta = item
    if (row.target_inventory_item_id === item?.id) {
        row.target_inventory_item_id = ''
        row._target_meta = null
    }
}

const onTargetSelected = (index, item) => {
    const row = form.items[index]
    row._target_meta = item
}

const recalculateFromSourceQty = index => {
    const row = form.items[index]
    if (row._ratio && Number(row.source_qty) > 0) {
        row.target_qty = Number((Number(row.source_qty) * row._ratio).toFixed(4))
    }
}

const submit = () => {
    if (hasStockShortage.value) {
        toastStore.error(stockShortageSummary.value || 'Stok tersedia tidak cukup.')
        return
    }
    form.is_draft = false
    if (!isCrossOutlet.value) {
        form.to_outlet_id = form.from_outlet_id
    }

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                if (!isEditMode.value) onPublished()
                forceClose()
                emit('refresh')
            }
        },
        onError: () => {
            toastStore.error('Periksa kembali isian konversi stokmu ya.')
        },
    }

    const transformed = form.transform(data => {
        const base =
            data.conversion_type === 'one_to_one'
                ? {
                      from_outlet_id: data.from_outlet_id,
                      to_outlet_id: data.to_outlet_id,
                      initiation_type: data.initiation_type || 'push',
                      conversion_type: 'one_to_one',
                      is_draft: false,
                      notes: data.notes,
                      items: data.items,
                  }
                : {
                      from_outlet_id: data.from_outlet_id,
                      to_outlet_id: data.to_outlet_id,
                      initiation_type: data.initiation_type || 'push',
                      conversion_type: data.conversion_type,
                      allocation_method:
                          data.conversion_type === 'one_to_many' ? data.allocation_method : null,
                      template_id: data.template_id || null,
                      save_as_template: Boolean(!data.template_id && data.save_as_template),
                      template_name: data.template_name || null,
                      is_draft: false,
                      notes: data.notes,
                      sources: data.sources.map(s => ({
                          inventory_item_id: s.inventory_item_id,
                          qty: Number(s.qty),
                          notes: s.notes || null,
                      })),
                      targets: data.targets.map(t => ({
                          inventory_item_id: t.inventory_item_id,
                          qty: Number(t.qty),
                          conversion_factor:
                              data.conversion_type === 'one_to_many' &&
                              data.allocation_method === 'conversion_factor'
                                  ? Number(t.conversion_factor)
                                  : null,
                          notes: t.notes || null,
                      })),
                  }
        return isEditMode.value ? base : applyDraftId(base)
    })

    if (isEditMode.value) {
        transformed.put(route('inventory.conversions.update', props.conversionId), options)
    } else {
        transformed.post(route('inventory.conversions.store'), options)
    }
}

onMounted(async () => {
    if (isEditMode.value) {
        let data = props.initialData
        if (!data) {
            isLoading.value = true
            try {
                const res = await axios.get(route('inventory.conversions.show', props.conversionId))
                data = res.data?.data
            } catch {
                toastStore.error('Gagal memuat data draf konversi stok.')
            } finally {
                isLoading.value = false
            }
        }
        if (data) {
            loadedData.value = data
            form.initiation_type = data.initiation_type || 'push'
            form.from_outlet_id = String(data.from_outlet_id)
            form.to_outlet_id = String(data.to_outlet_id)
            isCrossOutlet.value = data.from_outlet_id !== data.to_outlet_id
            form.conversion_type = data.conversion_type || 'one_to_one'
            form.allocation_method = data.allocation_method || 'conversion_factor'
            form.template_id = data.template_id || ''
            multiTemplateMeta.value = data.template || null
            form.notes = data.notes || ''

            if (form.conversion_type === 'one_to_one') {
                form.items = (data.items || []).map(i => ({
                    _key: ++rowKeyCounter,
                    template_id: i.template_id || '',
                    _ratio:
                        i.template && i.template.source_qty > 0
                            ? Number(i.template.target_qty) / Number(i.template.source_qty)
                            : null,
                    _reversed:
                        Boolean(i.template) &&
                        i.source_inventory_item_id === i.template.target_inventory_item_id,
                    _template_meta: i.template || null,
                    _source_meta: buildItemMetaFromRelation(
                        i.source_inventory_item,
                        i.current_source_stock ?? 0,
                        i.current_source_cost ?? 0,
                        0,
                        i.source_reserved_stock ?? 0,
                        i.available_source_stock ?? null
                    ),
                    _target_meta: buildItemMetaFromRelation(
                        i.target_inventory_item,
                        i.current_target_stock ?? 0,
                        0,
                        0,
                        i.target_reserved_stock ?? 0,
                        i.available_target_stock ?? null
                    ),
                    source_inventory_item_id: i.source_inventory_item_id,
                    target_inventory_item_id: i.target_inventory_item_id,
                    source_qty: Number(i.source_qty),
                    target_qty: Number(i.target_qty),
                    save_as_template: false,
                    notes: i.notes || '',
                }))
            } else {
                const mapLine = l => ({
                    _key: ++rowKeyCounter,
                    inventory_item_id: l.inventory_item_id,
                    qty: Number(l.qty),
                    conversion_factor: l.conversion_factor ? Number(l.conversion_factor) : null,
                    _base_qty: Number(l.qty),
                    _auto_factor: false,
                    _meta: buildItemMetaFromRelation(
                        l.inventory_item,
                        l.current_stock ?? 0,
                        l.current_cost ?? 0,
                        l.reference_price ?? 0,
                        l.reserved_stock ?? 0,
                        l.available_stock ?? null
                    ),
                    notes: l.notes || '',
                })
                form.sources = (data.lines || []).filter(l => l.role === 'source').map(mapLine)
                form.targets = (data.lines || []).filter(l => l.role === 'target').map(mapLine)
            }
        }
    } else if (props.initialDraft?.payload) {
        const p = props.initialDraft.payload
        if (p.initiation_type) form.initiation_type = p.initiation_type
        if (p.from_outlet_id || p.outlet_id) {
            form.from_outlet_id = String(p.from_outlet_id || p.outlet_id)
        }
        const targetOutlet = p.to_outlet_id || p.target_outlet_id
        if (targetOutlet && String(targetOutlet) !== String(form.from_outlet_id)) {
            isCrossOutlet.value = true
            form.to_outlet_id = String(targetOutlet)
        } else {
            isCrossOutlet.value = Boolean(p.is_cross_outlet)
            form.to_outlet_id = targetOutlet ? String(targetOutlet) : form.from_outlet_id
        }
        form.conversion_type = p.conversion_type || p.mode || 'one_to_one'
        if (p.allocation_method) form.allocation_method = p.allocation_method
        if (p.template_id) form.template_id = p.template_id
        if (p.save_as_template !== undefined) form.save_as_template = Boolean(p.save_as_template)
        if (p.template_name !== undefined) form.template_name = p.template_name || ''
        if (p.notes !== undefined) form.notes = p.notes || ''
        if (Array.isArray(p.items)) {
            form.items = p.items.map(i => ({ ...i, _key: ++rowKeyCounter }))
        }
        if (Array.isArray(p.input_items)) {
            form.sources = p.input_items.map(s => ({ ...s, _key: ++rowKeyCounter }))
        }
        if (Array.isArray(p.output_items)) {
            form.targets = p.output_items.map(t => ({ ...t, _key: ++rowKeyCounter }))
        }
    }

    await nextTick()
    form.defaults()
    isReady.value = true
})
</script>
