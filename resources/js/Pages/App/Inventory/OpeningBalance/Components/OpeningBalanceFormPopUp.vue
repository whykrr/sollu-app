<template>
    <div>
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
        <form class="space-y-4" @submit.prevent="submit()">
            <!-- Info Banner Non-P&L -->
            <div
                class="rounded-lg border border-sky-200 bg-sky-50/70 px-3 py-2 text-xs text-sky-900 flex items-start gap-2"
            >
                <FontAwesomeIcon :icon="faCircleInfo" class="mt-0.5 text-sky-600 shrink-0" />
                <div>
                    Seluruh mutasi pada dokumen ini dicatat ke
                    <strong>Ekuitas Saldo Awal (Non-P&amp;L)</strong> — tidak memengaruhi Laba Kotor
                    maupun Laba Bersih operasional.
                </div>
            </div>

            <!-- Header Metadata -->
            <div
                class="grid grid-cols-1 gap-3"
                :class="showOutletField ? 'md:grid-cols-3' : 'md:grid-cols-2'"
            >
                <SearchableDropdownField
                    v-if="showOutletField"
                    id="ob_outlet_id"
                    v-model="form.outlet_id"
                    label="Outlet"
                    placeholder="Pilih outlet..."
                    :options="outletOptions"
                    :disabled="Boolean(document)"
                    :error="form.errors.outlet_id"
                    required
                />

                <DropdownField
                    id="ob_mode"
                    v-model="form.mode"
                    label="Tipe Dokumen"
                    :options="modeOptions"
                    :error="form.errors.mode"
                    required
                    @change="onModeChange"
                />

                <EffectiveDateTimeField
                    v-model="form.effective_date"
                    :error="form.errors.effective_date"
                    @change="refreshEffectiveSnapshots"
                />
            </div>

            <!-- Cari & Tambah Barang (Hybrid Inline Entry) -->
            <div class="space-y-2 border-t border-slate-200 pt-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h4 class="text-xs font-bold text-slate-800">Daftar Barang</h4>
                        <p class="text-[11px] text-slate-500">
                            Ubah <strong>Stok Target</strong> atau
                            <strong>Selisih (Delta)</strong> secara sinkron. Kosongkan
                            <strong>HPP Baru</strong> jika tidak ingin mengubah harga modal.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer self-start sm:self-auto"
                        :disabled="!form.outlet_id"
                        @click="showItemPicker = true"
                    >
                        <FontAwesomeIcon :icon="faListCheck" />
                        <span>Pilih Banyak</span>
                    </button>
                </div>

                <div v-if="form.errors.items" class="text-xs text-danger">
                    {{ form.errors.items }}
                </div>

                <div
                    v-if="!form.outlet_id"
                    class="py-6 text-center text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet terlebih dahulu untuk mulai mencari barang.
                </div>

                <DrawerTableContainer
                    v-else
                    aria-label="Daftar item saldo awal"
                    :active-row-context="activeRowContext"
                >
                    <table class="w-full text-xs text-left min-w-[780px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th class="px-2.5 py-2 text-right">Stok per Tgl Efektif</th>
                                <th v-if="!isCostOnly" class="px-2.5 py-2 text-right w-28">
                                    Stok Target
                                </th>
                                <th v-if="!isCostOnly" class="px-2.5 py-2 text-right w-28">
                                    Selisih (Delta)
                                </th>
                                <th v-if="canViewCost" class="px-2.5 py-2 text-right">HPP Lama</th>
                                <th v-if="canViewCost" class="px-2.5 py-2 text-right w-32">
                                    HPP Baru (Opsional)
                                </th>
                                <th v-if="canViewCost" class="px-2.5 py-2 text-right">
                                    Δ Nilai Aset
                                </th>
                                <th class="px-2.5 py-2 w-10"></th>
                            </tr>
                        </thead>
                        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(row, idx) in form.items"
                                :key="row.inventory_item_id"
                                :data-nav-row="idx"
                                :class="rowNavClass(idx)"
                            >
                                <td class="px-2.5 py-2 align-top table-sticky-col">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[220px] truncate"
                                        :title="row.name"
                                    >
                                        {{ row.name }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        {{ row.sku || '-' }} • {{ row.uom_name }}
                                    </div>
                                </td>
                                <td
                                    class="px-2.5 py-2 text-right tabular-nums text-slate-600 align-top pt-3 whitespace-nowrap"
                                >
                                    {{ row.current_stock }}
                                </td>
                                <td v-if="!isCostOnly" class="px-2 py-2 align-top">
                                    <NumberField
                                        :id="'ob_target_' + idx"
                                        :model-value="row.target_qty"
                                        size="sm"
                                        :select-on-focus="true"
                                        class="text-right"
                                        @update:model-value="val => onTargetInput(idx, val)"
                                    />
                                </td>
                                <td v-if="!isCostOnly" class="px-2 py-2 align-top">
                                    <NumberField
                                        :id="'ob_delta_' + idx"
                                        :model-value="row.qty_delta"
                                        size="sm"
                                        :select-on-focus="true"
                                        class="text-right"
                                        @update:model-value="val => onDeltaInput(idx, val)"
                                    />
                                </td>
                                <td
                                    v-if="canViewCost"
                                    class="px-2.5 py-2 text-right tabular-nums text-slate-500 align-top pt-3 whitespace-nowrap"
                                >
                                    {{ formatIDR(row.old_average_cost || 0) }}
                                </td>
                                <td v-if="canViewCost" class="px-2 py-2 align-top">
                                    <NumberField
                                        :id="'ob_cost_' + idx"
                                        v-model="row.new_average_cost"
                                        size="sm"
                                        :select-on-focus="true"
                                        placeholder="Tetap"
                                    />
                                </td>
                                <td
                                    v-if="canViewCost"
                                    class="px-2.5 py-2 text-right tabular-nums font-semibold align-top pt-3 whitespace-nowrap"
                                    :class="
                                        rowValueDelta(row) > 0
                                            ? 'text-emerald-700'
                                            : rowValueDelta(row) < 0
                                              ? 'text-danger'
                                              : 'text-slate-400'
                                    "
                                >
                                    {{ rowValueDelta(row) > 0 ? '+' : ''
                                    }}{{ formatIDR(rowValueDelta(row)) }}
                                </td>
                                <td class="px-2 py-2 text-center align-top pt-2.5">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="text-slate-400 hover:text-danger cursor-pointer"
                                        title="Hapus baris"
                                        @click="removeItem(idx)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>

                            <InlineItemAddRow
                                id="ob_inline_add_item"
                                :has-index-column="false"
                                :trailing-colspan="inlineTrailingColspan"
                                :api-url="route('inventory.opening-balances.search-items')"
                                :api-params="{
                                    outlet_id: form.outlet_id,
                                    effective_date: form.effective_date,
                                }"
                                search-param-name="search"
                                :limit="25"
                                :min-dropdown-width="340"
                                :disabled-ids="form.items.map(i => i.inventory_item_id)"
                                :allow-select-disabled="true"
                                placeholder="+ Ketik / pilih barang..."
                                search-placeholder="Cari nama barang / SKU / barcode..."
                                @select="item => addItem(item, { focusNew: true })"
                                @duplicate="item => addItem(item, { focusNew: true })"
                            >
                                <template #option="{ item }">
                                    <div class="flex items-center justify-between gap-2 w-full">
                                        <div class="min-w-0">
                                            <div
                                                class="font-semibold text-slate-800 truncate text-xs"
                                            >
                                                {{ item.name }}
                                            </div>
                                            <div class="text-[11px] text-slate-400">
                                                SKU: {{ item.sku || '-' }} • {{ item.uom_name }}
                                            </div>
                                        </div>
                                        <div
                                            class="text-right shrink-0 text-[11px] text-slate-600 tabular-nums"
                                        >
                                            <div>
                                                Stok:
                                                {{ item.effective_stock ?? item.current_stock }}
                                            </div>
                                            <div v-if="canViewCost">
                                                HPP:
                                                {{
                                                    formatIDR(
                                                        item.effective_average_cost ??
                                                            item.average_cost ??
                                                            0
                                                    )
                                                }}
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </InlineItemAddRow>
                        </tbody>
                        <tfoot
                            v-if="canViewCost && form.items.length > 0"
                            class="bg-slate-50 border-t border-slate-200"
                        >
                            <tr>
                                <td
                                    :colspan="isCostOnly ? 3 : 5"
                                    class="px-2.5 py-2 text-right font-bold text-slate-700"
                                >
                                    Total Perubahan Nilai Aset (Non-P&amp;L)
                                </td>
                                <td
                                    class="px-2.5 py-2 text-right font-bold tabular-nums"
                                    :class="
                                        totalValueDelta >= 0 ? 'text-emerald-700' : 'text-danger'
                                    "
                                >
                                    {{ totalValueDelta > 0 ? '+' : ''
                                    }}{{ formatIDR(totalValueDelta) }}
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </DrawerTableContainer>

                <ItemPickerModal
                    :show="showItemPicker"
                    :outlet-id="form.outlet_id"
                    :api-url="route('inventory.opening-balances.search-items')"
                    :extra-params="{ effective_date: form.effective_date }"
                    :already-selected-ids="form.items.map(i => i.inventory_item_id)"
                    title="Pilih Banyak Barang Saldo Awal"
                    @close="showItemPicker = false"
                    @selected="onBulkItemsSelected"
                />
            </div>

            <!-- Owner-only Retroactive COGS Recalculation -->
            <div
                v-if="canRetroactiveCogs && hasCostChanges"
                class="rounded-xl border border-amber-200 bg-amber-50/60 p-3 space-y-2.5"
            >
                <label class="flex items-start justify-between gap-3 cursor-pointer">
                    <div class="space-y-0.5">
                        <div class="text-xs font-bold text-amber-900">
                            Rekalkulasi COGS Penjualan Retroaktif (Khusus Pemilik)
                        </div>
                        <p class="text-[11px] text-amber-800 leading-relaxed">
                            Default perubahan HPP bersifat <strong>prospektif</strong> (hanya
                            berlaku untuk penjualan berikutnya). Aktifkan opsi ini hanya jika HPP
                            awal sebelumnya salah input (mis. Rp 0) dan kamu ingin menghitung ulang
                            HPP transaksi penjualan yang sudah lewat tanpa mengubah nominal struk
                            pelanggan.
                        </p>
                    </div>
                    <Switch v-model="form.recalculate_retroactive_cogs" size="sm" />
                </label>

                <div
                    v-if="form.recalculate_retroactive_cogs"
                    class="grid grid-cols-1 sm:grid-cols-3 gap-2 pt-2 border-t border-amber-200/80"
                >
                    <TextField
                        id="ob_retro_from"
                        v-model="form.retroactive_from_date"
                        type="date"
                        label="Dari Tanggal"
                        size="sm"
                        @update:model-value="previewSales"
                    />
                    <TextField
                        id="ob_retro_to"
                        v-model="form.retroactive_to_date"
                        type="date"
                        label="Sampai Tanggal"
                        size="sm"
                        @update:model-value="previewSales"
                    />
                    <div class="flex items-end">
                        <div
                            class="text-[11px] text-amber-900 bg-white border border-amber-200 rounded px-2.5 py-1.5 w-full h-[30px] flex items-center"
                        >
                            Terdampak:&nbsp;<strong>{{
                                affectedSalesPreview.transaction_count
                            }}</strong
                            >&nbsp;transaksi ({{ affectedSalesPreview.item_line_count }} baris item)
                        </div>
                    </div>
                </div>
            </div>

            <TextareaField
                id="ob_notes"
                v-model="form.notes"
                label="Catatan / Alasan Koreksi"
                placeholder="Contoh: Koreksi salah input stok awal saat migrasi dari aplikasi lama..."
                :error="form.errors.notes"
                rows="2"
            />
        </form>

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
                    class="btn btn-main cursor-pointer"
                    :disabled="form.processing || form.items.length === 0"
                    @click="submit()"
                >
                    {{ primaryButtonLabel }}
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { faCircleInfo, faListCheck, faTrash } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextField from '@/Components/Form/TextField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'
import EffectiveDateTimeField from './EffectiveDateTimeField.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatISODate, formatISOTime } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'

const props = defineProps({
    document: { type: Object, default: null },
    initialDraft: { type: Object, default: null },
    outlets: { type: Array, default: () => [] },
    requiresSupervision: { type: Boolean, default: false },
    canRetroactiveCogs: { type: Boolean, default: false },
    canViewCost: { type: Boolean, default: true },
})

const { selectedOutlet } = useAuth()
const { getOptions } = useEnum()

const showItemPicker = ref(false)
const isEditMode = computed(() => Boolean(props.document?.id))
const isRevisingRejected = computed(() => props.document?.status === 'rejected')
const rejectionBannerText = computed(() => props.document?.rejection_reason || '')
const primaryButtonLabel = computed(() => {
    if (isRevisingRejected.value) {
        return props.requiresSupervision ? 'Ajukan Ulang' : 'Revisi & Terapkan'
    }
    return props.requiresSupervision ? 'Ajukan Persetujuan' : 'Simpan & Terapkan'
})
const affectedSalesPreview = ref({ transaction_count: 0, item_line_count: 0 })

const now = new Date()
const today = formatISODate(now)
const initialEffectiveDate = props.document?.effective_date
    ? `${formatISODate(props.document.effective_date)} ${formatISOTime(props.document.effective_date) || '23:59'}`
    : `${today} ${formatISOTime(now)}`

const showOutletField = computed(
    () => !selectedOutlet.value && (props.outlets?.length ?? 0) > 1
)

const outletOptions = computed(() =>
    (props.outlets || []).map(o => ({ value: String(o.id), label: o.name }))
)
const modeOptions = computed(() => getOptions('OpeningBalanceMode'))

const form = useForm({
    outlet_id: props.document?.outlet_id
        ? String(props.document.outlet_id)
        : selectedOutlet.value?.id
          ? String(selectedOutlet.value.id)
          : props.outlets?.length === 1
            ? String(props.outlets[0].id)
            : '',
    mode: props.document?.mode || 'migration_correction',
    effective_date: initialEffectiveDate,
    is_draft: false,
    recalculate_retroactive_cogs: Boolean(props.document?.recalculate_retroactive_cogs),
    retroactive_from_date: props.document?.retroactive_from_date?.slice(0, 10) || today,
    retroactive_to_date: props.document?.retroactive_to_date?.slice(0, 10) || today,
    notes: props.document?.notes || '',
    items: (props.document?.items || []).map(i => ({
        inventory_item_id: i.inventory_item_id,
        name: i.inventory_item?.name || '-',
        sku: i.inventory_item?.product_item?.sku || '',
        uom_name: i.inventory_item?.uom?.name || 'Pcs',
        input_mode: i.input_mode || 'target',
        current_stock: Number(i.system_qty_snapshot ?? 0),
        target_qty:
            i.target_qty !== null ? Number(i.target_qty) : Number(i.system_qty_snapshot ?? 0),
        qty_delta: Number(i.qty_delta ?? 0),
        old_average_cost: Number(i.old_average_cost ?? 0),
        new_average_cost: i.new_average_cost !== null ? Number(i.new_average_cost) : '',
        notes: i.notes || '',
    })),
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
    documentType: 'opening_balance',
    isEdit: isEditMode,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id || null,
    getPayload: () => ({
        outlet_id: form.outlet_id || null,
        mode: form.mode,
        effective_date: form.effective_date,
        recalculate_retroactive_cogs: form.recalculate_retroactive_cogs,
        retroactive_from_date: form.retroactive_from_date,
        retroactive_to_date: form.retroactive_to_date,
        notes: form.notes || '',
        items: form.items.map(r => ({ ...r })),
    }),
    getSummaryMeta: () => ({
        mode: form.mode,
        item_count: form.items.length,
    }),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const { tableBodyRef, activeRowContext, focusRowFirstInput, focusRowByDuplicate, rowNavClass } =
    useTableKeyboardNav({
        getRowContext: idx => {
            const row = form.items[idx]
            if (!row) return null
            return {
                index: idx,
                title: row.name,
                subtitle: row.sku || row.uom_name || '',
            }
        },
    })

const isCostOnly = computed(() => form.mode === 'cost_revaluation')

const inlineTrailingColspan = computed(() => {
    let cols = 2 // Stok per Tgl Efektif + Aksi
    if (!isCostOnly.value) cols += 2 // Stok Target + Delta
    if (props.canViewCost) cols += 3 // HPP Lama + HPP Baru + Delta Nilai
    return cols
})

const hasCostChanges = computed(() =>
    form.items.some(
        r =>
            r.new_average_cost !== '' &&
            r.new_average_cost !== null &&
            Math.abs(Number(r.new_average_cost) - Number(r.old_average_cost || 0)) >= 0.0001
    )
)

let snapshotAbortController = null

onBeforeUnmount(() => {
    snapshotAbortController?.abort()
})

const onModeChange = () => {
    if (form.mode === 'cost_revaluation') {
        form.items.forEach(row => {
            row.input_mode = 'cost_only'
            row.target_qty = row.current_stock
            row.qty_delta = 0
        })
    } else {
        form.items.forEach(row => {
            if (row.input_mode === 'cost_only') row.input_mode = 'target'
        })
    }
}

const refreshEffectiveSnapshots = async () => {
    snapshotAbortController?.abort()
    if (!form.outlet_id || !form.effective_date || form.items.length === 0) return
    const controller = new AbortController()
    snapshotAbortController = controller
    try {
        const res = await axios.get(route('inventory.opening-balances.search-items'), {
            params: {
                outlet_id: form.outlet_id,
                effective_date: form.effective_date,
                item_ids: form.items.map(r => r.inventory_item_id),
            },
            signal: controller.signal,
        })
        if (snapshotAbortController !== controller) return
        const byId = new Map((res.data || []).map(entry => [entry.id, entry]))
        form.items.forEach(row => {
            const snap = byId.get(row.inventory_item_id)
            if (!snap) return
            const nextStock = Number(snap.effective_stock ?? 0)
            row.current_stock = nextStock
            if (snap.effective_average_cost !== undefined) {
                row.old_average_cost = Number(snap.effective_average_cost || 0)
            }
            if (row.input_mode === 'target') {
                row.qty_delta = Number((Number(row.target_qty ?? 0) - nextStock).toFixed(4))
            } else if (row.input_mode === 'delta') {
                row.target_qty = Number((nextStock + Number(row.qty_delta ?? 0)).toFixed(4))
            } else {
                row.target_qty = nextStock
            }
        })
    } catch (err) {
        if (!axios.isCancel(err)) {
            // Keep existing snapshot values if request fails
        }
    }
}

const addItem = (item, { focusNew = false } = {}) => {
    const existingIdx = form.items.findIndex(r => String(r.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        if (focusNew) {
            focusRowByDuplicate(existingIdx, 0)
        }
        return
    }
    const effectiveStock = Number(item.effective_stock ?? item.current_stock ?? 0)
    const effectiveCost = Number(item.effective_average_cost ?? item.average_cost ?? 0)
    form.items.push({
        inventory_item_id: item.id,
        name: item.name,
        sku: item.sku || '',
        uom_name: item.uom_name || item.uom?.name || 'Pcs',
        input_mode: isCostOnly.value ? 'cost_only' : 'target',
        current_stock: effectiveStock,
        target_qty: effectiveStock,
        qty_delta: 0,
        old_average_cost: effectiveCost,
        new_average_cost: '',
        notes: '',
    })
    if (focusNew) {
        focusRowFirstInput(form.items.length - 1)
    }
}

const onBulkItemsSelected = newItems => {
    if (!Array.isArray(newItems) || newItems.length === 0) return
    const firstNewIdx = form.items.length
    newItems.forEach(item => addItem(item, { focusNew: false }))
    if (form.items.length > firstNewIdx) {
        focusRowFirstInput(firstNewIdx)
    }
}

const removeItem = idx => {
    form.items.splice(idx, 1)
}

const onTargetInput = (idx, raw) => {
    const row = form.items[idx]
    row.input_mode = 'target'
    row.target_qty = raw
    if (raw === '' || raw === '-' || raw === '.' || raw === '-.') {
        row.qty_delta = Number((0 - Number(row.current_stock || 0)).toFixed(4))
        return
    }
    const target = Number(raw)
    if (!Number.isNaN(target)) {
        row.qty_delta = Number((target - Number(row.current_stock || 0)).toFixed(4))
    }
}

const onDeltaInput = (idx, raw) => {
    const row = form.items[idx]
    row.input_mode = 'delta'
    row.qty_delta = raw
    if (raw === '' || raw === '-' || raw === '.' || raw === '-.') {
        row.target_qty = Number(row.current_stock || 0)
        return
    }
    const delta = Number(raw)
    if (!Number.isNaN(delta)) {
        row.target_qty = Number((Number(row.current_stock || 0) + delta).toFixed(4))
    }
}

const rowValueDelta = row => {
    const oldVal = Math.max(0, Number(row.current_stock || 0) * Number(row.old_average_cost || 0))
    const newQty = Math.max(0, Number(row.current_stock || 0) + Number(row.qty_delta || 0))
    const newCost =
        row.new_average_cost !== '' && row.new_average_cost !== null
            ? Number(row.new_average_cost)
            : Number(row.old_average_cost || 0)
    return newQty * newCost - oldVal
}

const totalValueDelta = computed(() => form.items.reduce((sum, r) => sum + rowValueDelta(r), 0))

const previewSales = async () => {
    if (!form.outlet_id || !form.recalculate_retroactive_cogs || form.items.length === 0) return
    try {
        const res = await axios.post(route('inventory.opening-balances.preview-affected-sales'), {
            outlet_id: form.outlet_id,
            item_ids: form.items.map(i => i.inventory_item_id),
            from_date: form.retroactive_from_date,
            to_date: form.retroactive_to_date,
        })
        affectedSalesPreview.value = res.data || { transaction_count: 0, item_line_count: 0 }
    } catch {
        affectedSalesPreview.value = { transaction_count: 0, item_line_count: 0 }
    }
}

const submit = () => {
    form.is_draft = false
    const payloadTransform = data => {
        const mapped = {
            ...data,
            is_draft: false,
            items: data.items.map(r => ({
                inventory_item_id: r.inventory_item_id,
                input_mode: isCostOnly.value ? 'cost_only' : r.input_mode,
                target_qty: isCostOnly.value ? null : Number(r.target_qty || 0),
                qty_delta: isCostOnly.value ? 0 : Number(r.qty_delta || 0),
                new_average_cost:
                    r.new_average_cost !== '' && r.new_average_cost !== null
                        ? Number(r.new_average_cost)
                        : null,
                notes: r.notes || null,
            })),
        }
        return isEditMode.value ? mapped : applyDraftId(mapped)
    }

    const options = {
        preserveScroll: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                if (!isEditMode.value) onPublished()
                forceClose()
            }
        },
    }

    if (props.document?.id) {
        form.transform(payloadTransform).put(
            route('inventory.opening-balances.update', props.document.id),
            options
        )
    } else {
        form.transform(payloadTransform).post(route('inventory.opening-balances.store'), options)
    }
}

onMounted(async () => {
    if (props.initialDraft?.payload && !isEditMode.value) {
        const p = props.initialDraft.payload
        if (p.outlet_id) form.outlet_id = String(p.outlet_id)
        if (p.mode) form.mode = p.mode
        if (p.effective_date) form.effective_date = p.effective_date
        if (p.recalculate_retroactive_cogs !== undefined) {
            form.recalculate_retroactive_cogs = Boolean(p.recalculate_retroactive_cogs)
        }
        if (p.retroactive_from_date) form.retroactive_from_date = p.retroactive_from_date
        if (p.retroactive_to_date) form.retroactive_to_date = p.retroactive_to_date
        if (p.notes !== undefined) form.notes = p.notes || ''
        if (Array.isArray(p.items)) {
            form.items = p.items.map(i => ({
                inventory_item_id: i.inventory_item_id,
                name: i.name || '-',
                sku: i.sku || '',
                uom_name: i.uom_name || 'Pcs',
                input_mode: i.input_mode || 'target',
                current_stock: Number(i.current_stock ?? 0),
                target_qty: i.target_qty ?? 0,
                qty_delta: Number(i.qty_delta ?? 0),
                old_average_cost: Number(i.old_average_cost ?? 0),
                new_average_cost: i.new_average_cost ?? i.unit_cost ?? '',
                notes: i.notes || '',
            }))
        }
        await nextTick()
        form.defaults()
    }
})
</script>
