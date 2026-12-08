<template>
    <div>
        <div v-if="isLoading" class="space-y-3 animate-pulse">
            <div class="h-10 bg-slate-200 rounded"></div>
            <div class="h-40 bg-slate-200 rounded"></div>
        </div>

        <form v-else class="space-y-3" @submit.prevent="submit(false)">
            <!-- Info Alur Aktif (Terkunci mengikuti Pengaturan Inventori) -->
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

            <!-- Pilihan Arah Outlet (hanya jika Lintas Outlet diaktifkan & outlet bisnis > 1) -->
            <div
                v-if="allowCrossOutletConversion && destinationOutletCandidates.length > 1"
                class="space-y-2"
            >
                <label class="block text-xs font-semibold text-slate-700">Lokasi Konversi</label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <button
                        type="button"
                        class="text-left p-2.5 border rounded-lg outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer text-xs"
                        :class="
                            !isCrossOutlet
                                ? 'border-main bg-main/5 text-slate-900'
                                : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700'
                        "
                        @click="setCrossOutlet(false)"
                    >
                        <div class="font-bold">Dalam Outlet yang Sama</div>
                        <p class="text-[11px] text-slate-500 mt-0.5">
                            Pecah atau gabung stok langsung di satu outlet/gudang.
                        </p>
                    </button>

                    <button
                        type="button"
                        class="text-left p-2.5 border rounded-lg outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer text-xs"
                        :class="
                            isCrossOutlet
                                ? 'border-main bg-main/5 text-slate-900'
                                : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700'
                        "
                        @click="setCrossOutlet(true)"
                    >
                        <div class="font-bold">Lintas Outlet (Ke Cabang Lain)</div>
                        <p class="text-[11px] text-slate-500 mt-0.5">
                            Potong kemasan besar di asal, masukkan barang eceran di outlet tujuan.
                        </p>
                    </button>
                </div>
            </div>

            <!-- Pilihan Outlet Asal & Tujuan -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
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

            <!-- Daftar Baris Konversi -->
            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Daftar Barang Konversi</h3>
                        <p class="text-xs text-slate-500">
                            Pilih template rasio atau cari pasangan barang sumber dan barang tujuan
                            berdasarkan nama, kode, atau barcode.
                        </p>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!canAddRow"
                            @click="addRow()"
                        >
                            <FontAwesomeIcon :icon="faPlus" />
                            <span>Tambah Baris</span>
                        </button>
                    </div>
                </div>

                <div v-if="form.errors.items" class="text-danger text-xs">
                    {{ form.errors.items }}
                </div>

                <div
                    v-if="!canAddRow"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet asal{{ isCrossOutlet ? ' dan outlet tujuan' : '' }} terlebih dahulu
                    untuk mulai memilih barang.
                </div>

                <div
                    v-else-if="form.items.length === 0"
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

                <!-- Single-Line Horizontally-Scrollable Table (Rule 04) -->
                <DrawerTableContainer v-else aria-label="Daftar baris konversi stok">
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
                                <th class="px-2.5 py-2 min-w-[230px]">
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
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(row, index) in form.items"
                                :key="row._key"
                                class="align-top hover:bg-slate-50/60"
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
                                                                Stok asal:
                                                                {{
                                                                    tpl.suggested_reversed
                                                                        ? (tpl.target_at_from_stock ??
                                                                          0)
                                                                        : (tpl.source_current_stock ??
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

                                <td class="px-2 py-2">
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
                                        v-if="row._source_meta"
                                        class="text-[11px] text-slate-500 mt-0.5 whitespace-nowrap"
                                    >
                                        Stok:
                                        <span class="font-semibold text-slate-700">
                                            {{ row._source_meta.current_stock ?? 0 }}
                                            {{ getItemUom(row._source_meta) }}
                                        </span>
                                        <template v-if="canViewHpp">
                                            • HPP:
                                            {{ formatCurrency(row._source_meta.average_cost) }}
                                        </template>
                                    </div>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'source_qty_' + row._key"
                                        v-model="row.source_qty"
                                        size="sm"
                                        :min="0.0001"
                                        placeholder="1"
                                        :error="form.errors[`items.${index}.source_qty`]"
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

                <!-- Ringkasan Nilai HPP di luar container table -->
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
        </form>

        <Teleport to="#popUpFooter">
            <div class="flex items-center justify-between w-full gap-2">
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] cursor-pointer"
                    @click="handleCancel"
                >
                    Batal
                </button>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        class="btn btn-outline-main btn-sm h-[30px] cursor-pointer"
                        :disabled="form.processing || !form.isDirty || form.items.length === 0"
                        @click="submit(true)"
                    >
                        Simpan Draf
                    </button>

                    <button
                        type="button"
                        class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        :disabled="form.processing || !form.isDirty || form.items.length === 0"
                        @click="submit(false)"
                    >
                        <FontAwesomeIcon
                            v-if="form.processing"
                            :icon="faSpinner"
                            class="animate-spin"
                        />
                        <span>{{ primaryActionLabel }}</span>
                    </button>
                </div>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, nextTick } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPlus, faRepeat, faSpinner, faTrash } from '@fortawesome/free-solid-svg-icons'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { useAuth } from '@/Composable/useAuth'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useToastStore } from '@/store/toast'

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
})

const emit = defineEmits(['refresh'])

const { outlets: userOutlets, selectedOutlet, isRoot } = useAuth()
const toastStore = useToastStore()

const isLoading = ref(false)
const isReady = ref(false)
const isEditMode = computed(() => Boolean(props.conversionId))
const isCrossOutlet = ref(false)
let rowKeyCounter = 0

const outletOptions = computed(() =>
    (userOutlets.value || []).map(o => ({
        value: String(o.id),
        label: o.name,
    }))
)

const destinationOutletCandidates = computed(() => {
    const source = props.businessOutlets?.length > 0 ? props.businessOutlets : userOutlets.value || []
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

const form = useForm({
    from_outlet_id: defaultOutletId.value,
    to_outlet_id: defaultOutletId.value,
    is_draft: false,
    notes: '',
    items: [],
})

const { handleCancel, forceClose } = useFormDirtyGuard(form, isReady)

const destinationOutletOptions = computed(() =>
    destinationOutletCandidates.value.filter(o => o.value !== String(form.from_outlet_id))
)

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

const activeFlowLabel = computed(() => {
    const isReceipt = effectiveWorkflowMode.value === 'with_receipt'
    if (props.requiresSupervision) {
        return isReceipt
            ? 'Draf → Ajukan → Approval → Terima → Selesai'
            : 'Draf → Ajukan → Approval → Selesai'
    }
    return isReceipt ? 'Draf → Terapkan → Terima → Selesai' : 'Draf → Terapkan → Selesai'
})

const primaryActionLabel = computed(() => {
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

const buildItemMetaFromRelation = (item, stock = 0, averageCost = 0) => {
    if (!item) return null
    return {
        id: item.id,
        name: item.name,
        code: item.sku || item.product_item?.sku || item.product_item?.product?.code || null,
        sku: item.sku || item.product_item?.sku || null,
        barcode: item.barcode || item.product_item?.barcode || null,
        uom: item.uom?.code || 'Pcs',
        current_stock: Number(stock || 0),
        average_cost: Number(averageCost || 0),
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

const formatCurrency = val =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val || 0))

const setCrossOutlet = val => {
    isCrossOutlet.value = val
    form.to_outlet_id = val ? '' : form.from_outlet_id
    form.items = []
}

watch(
    () => form.from_outlet_id,
    val => {
        if (!isReady.value) return
        if (!isCrossOutlet.value) {
            form.to_outlet_id = val
        } else if (form.to_outlet_id === val) {
            form.to_outlet_id = ''
        }
        form.items = []
    }
)

watch(
    () => form.to_outlet_id,
    () => {
        if (!isReady.value) return
        if (isCrossOutlet.value) {
            form.items = []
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
            tpl.target_average_cost ?? 0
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
            tpl.source_average_cost ?? 0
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
            tpl.target_average_cost ?? 0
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
            tpl.source_average_cost ?? 0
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

const submit = asDraft => {
    form.is_draft = asDraft
    if (!isCrossOutlet.value) {
        form.to_outlet_id = form.from_outlet_id
    }

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            forceClose()
            emit('refresh')
        },
        onError: () => {
            toastStore.error('Periksa kembali isian konversi stokmu ya.')
        },
    }

    if (isEditMode.value) {
        form.put(route('inventory.conversions.update', props.conversionId), options)
    } else {
        form.post(route('inventory.conversions.store'), options)
    }
}

onMounted(async () => {
    if (isEditMode.value) {
        isLoading.value = true
        try {
            const res = await axios.get(route('inventory.conversions.show', props.conversionId))
            const data = res.data?.data
            if (data) {
                form.from_outlet_id = String(data.from_outlet_id)
                form.to_outlet_id = String(data.to_outlet_id)
                isCrossOutlet.value = data.from_outlet_id !== data.to_outlet_id
                form.notes = data.notes || ''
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
                        i.current_source_cost ?? 0
                    ),
                    _target_meta: buildItemMetaFromRelation(
                        i.target_inventory_item,
                        i.current_target_stock ?? 0
                    ),
                    source_inventory_item_id: i.source_inventory_item_id,
                    target_inventory_item_id: i.target_inventory_item_id,
                    source_qty: Number(i.source_qty),
                    target_qty: Number(i.target_qty),
                    save_as_template: false,
                    notes: i.notes || '',
                }))
            }
        } catch {
            toastStore.error('Gagal memuat data draf konversi stok.')
        } finally {
            isLoading.value = false
        }
    }

    await nextTick()
    form.defaults()
    isReady.value = true
})
</script>
