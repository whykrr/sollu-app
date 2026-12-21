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
        <div
            v-if="hasStockShortage"
            class="mb-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 space-y-0.5"
        >
            <div class="font-bold">Stok Tersedia Tidak Cukup</div>
            <p class="text-rose-700">{{ stockShortageSummary }}</p>
        </div>
        <form class="space-y-3" @submit.prevent="submit()">
            <!-- Pilihan Outlet: HANYA jika buat baru, outlet user > 1 DAN tidak ada selectedOutlet aktif di sidebar -->
            <div v-if="!isEditMode && outletOptions.length > 1 && !selectedOutlet">
                <SearchableDropdownField
                    id="outlet_id"
                    v-model="form.outlet_id"
                    label="Pilih Outlet"
                    placeholder="Pilih Outlet..."
                    search-placeholder="Cari outlet..."
                    :options="outletOptions"
                    :error="form.errors.outlet_id"
                    required
                />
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
                    placeholder="Tambahkan catatan umum mengenai dokumen penyesuaian ini..."
                    :class="{ 'is-invalid': form.errors.notes }"
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Daftar Barang Penyesuaian</h3>
                        <p class="text-xs text-slate-500">
                            Pilih barang, alasan, kuantitas perubahan, dan catatan untuk
                            masing-masing item.
                        </p>
                    </div>
                    <div>
                        <button
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!form.outlet_id"
                            :title="
                                !form.outlet_id
                                    ? 'Pilih outlet terlebih dahulu'
                                    : 'Pilih beberapa barang sekaligus'
                            "
                            @click="showItemPicker = true"
                        >
                            <FontAwesomeIcon :icon="faListCheck" />
                            <span>Pilih Banyak</span>
                        </button>
                    </div>
                </div>

                <div v-if="form.errors.items" class="text-danger text-xs mb-1">
                    {{ form.errors.items }}
                </div>

                <!-- Petunjuk Jika Outlet Belum Terpilih -->
                <div
                    v-if="!form.outlet_id"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet terlebih dahulu untuk mencari barang inventori.
                </div>

                <!-- Daftar Item Penyesuaian (Hybrid Inline Entry + Single-Line Horizontal Scroll) -->
                <DrawerTableContainer
                    v-else
                    aria-label="Daftar barang penyesuaian stok"
                    :active-row-context="activeRowContext"
                >
                    <table class="w-full text-xs text-left min-w-[980px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Stok Tersedia</th>
                                <th class="px-2.5 py-2 min-w-[165px]">
                                    Alasan <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[125px]">
                                    Perubahan Qty <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[140px]">HPP / Biaya Satuan</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Proyeksi Stok</th>
                                <th class="px-2.5 py-2 min-w-[185px]">Catatan</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in form.items"
                                :key="item.inventory_item_id || index"
                                :data-nav-row="index"
                                class="align-top"
                                :class="rowNavClass(index)"
                            >
                                <td
                                    class="px-2.5 py-2.5 text-center font-semibold text-slate-400 whitespace-nowrap"
                                >
                                    {{ index + 1 }}
                                </td>

                                <td class="px-2.5 py-2 whitespace-nowrap table-sticky-col">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[220px] truncate"
                                        :title="item.name"
                                    >
                                        {{ item.name }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        SKU: {{ item.sku || '-' }} •
                                        <span class="font-medium text-slate-600">
                                            {{ item.uom || '-' }}
                                        </span>
                                    </div>
                                </td>

                                <td
                                    class="px-2.5 py-2.5 text-right font-semibold whitespace-nowrap"
                                >
                                    <div
                                        :class="
                                            getItemAvailableStock(item) <= 0
                                                ? 'text-danger'
                                                : 'text-slate-700'
                                        "
                                    >
                                        {{ getItemAvailableStock(item) }}
                                        <span class="font-normal text-slate-400">
                                            {{ item.uom || '' }}
                                        </span>
                                    </div>
                                    <div
                                        v-if="Number(item.reserved_stock || 0) > 0"
                                        class="text-[10px] font-medium text-amber-700"
                                    >
                                        Terkunci: {{ item.reserved_stock }}
                                    </div>
                                </td>

                                <td class="px-2 py-2">
                                    <DropdownField
                                        :id="'reason_' + index"
                                        v-model="item.reason"
                                        size="sm"
                                        placeholder="Pilih alasan..."
                                        :options="manualReasonOptions"
                                        :error="form.errors[`items.${index}.reason`]"
                                        required
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'qty_' + index"
                                        v-model="item.qty_change"
                                        size="sm"
                                        :select-on-focus="true"
                                        placeholder="-2 atau 5"
                                        step="any"
                                        :error="
                                            form.errors[`items.${index}.qty_change`] ||
                                            getRowStockError(index)
                                        "
                                        required
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        v-if="Number(item.qty_change) > 0"
                                        :id="'unit_cost_' + index"
                                        v-model="item.unit_cost"
                                        size="sm"
                                        :select-on-focus="true"
                                        placeholder="Auto (Moving Avg)"
                                        min="0"
                                        step="any"
                                        :error="form.errors[`items.${index}.unit_cost`]"
                                    />
                                    <div
                                        v-else
                                        class="h-[30px] flex items-center text-[11px] text-slate-400 px-2 bg-slate-50 border border-slate-200 rounded whitespace-nowrap"
                                    >
                                        Auto (Moving Avg)
                                    </div>
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-bold whitespace-nowrap">
                                    <span
                                        :class="
                                            calculateProjectedStock(item) < 0
                                                ? 'text-danger'
                                                : 'text-emerald-600'
                                        "
                                    >
                                        {{ calculateProjectedStock(item) }}
                                        <span class="font-normal text-slate-400">
                                            {{ item.uom || '' }}
                                        </span>
                                    </span>
                                </td>

                                <td class="px-2 py-2">
                                    <TextField
                                        :id="'desc_' + index"
                                        v-model="item.description"
                                        size="sm"
                                        placeholder="Catatan (opsional)"
                                        :error="form.errors[`items.${index}.description`]"
                                    />
                                </td>

                                <td class="px-2 py-2 text-center whitespace-nowrap">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Hapus item"
                                        @click="removeItem(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>

                            <InlineItemAddRow
                                id="adj_inline_add_item"
                                :trailing-colspan="7"
                                :api-url="route('api.internal.inventory-items.search')"
                                :api-params="{ outlet_id: form.outlet_id }"
                                search-param-name="search"
                                :limit="20"
                                :min-dropdown-width="340"
                                :disabled-ids="form.items.map(i => i.inventory_item_id)"
                                :allow-select-disabled="true"
                                placeholder="+ Ketik / pilih barang..."
                                search-placeholder="Cari nama barang, SKU, atau barcode..."
                                @select="item => onInlineItemSelect(item)"
                                @duplicate="item => onInlineItemDuplicate(item)"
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
                                                SKU: {{ item.sku || '-' }} •
                                                {{ item.uom?.name || item.uom_name || '-' }}
                                            </div>
                                        </div>
                                        <div
                                            class="text-right shrink-0 text-[11px] text-slate-600 tabular-nums"
                                        >
                                            <div>
                                                Tersedia:
                                                {{ item.available_stock ?? item.current_stock ?? 0 }}
                                            </div>
                                            <div
                                                v-if="Number(item.reserved_stock || 0) > 0"
                                                class="text-[10px] text-amber-700 font-medium"
                                            >
                                                Terkunci: {{ item.reserved_stock }}
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </InlineItemAddRow>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <!-- Ringkasan Total Penyesuaian -->
                <div
                    v-if="form.items.length > 0"
                    class="flex items-center justify-between p-3 bg-slate-50 border border-slate-200 rounded-lg mt-2"
                >
                    <div>
                        <div class="text-xs text-slate-500">Total Barang:</div>
                        <div class="font-bold text-xs text-slate-800">
                            {{ form.items.length }} Item
                        </div>
                    </div>
                    <div class="text-right">
                        <div class="text-xs text-slate-500">Total Perubahan Stok:</div>
                        <div
                            class="font-bold text-sm"
                            :class="netQtyChange >= 0 ? 'text-emerald-600' : 'text-danger'"
                        >
                            {{ netQtyChange >= 0 ? '+' : '' }}{{ netQtyChange }} Unit
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <!-- Reusable Multi-Select Item Picker Modal -->
        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="form.outlet_id"
            :api-url="route('api.internal.inventory-items.search')"
            :already-selected-ids="form.items.map(i => i.inventory_item_id)"
            title="Pilih Barang Penyesuaian Stok"
            @close="showItemPicker = false"
            @selected="onItemsSelected"
        />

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
                    :title="
                        isRevisingRejected
                            ? requiresSupervision
                                ? 'Ajukan ulang penyesuaian stok untuk persetujuan supervisor'
                                : 'Simpan revisi dan terapkan penyesuaian stok'
                            : requiresSupervision
                              ? 'Ajukan penyesuaian stok untuk persetujuan supervisor'
                              : 'Terapkan penyesuaian stok ke buku besar'
                    "
                    :aria-label="primaryButtonLabel"
                    :disabled="
                        form.processing ||
                        form.items.length === 0 ||
                        !form.outlet_id ||
                        hasStockShortage
                    "
                    @click="submit()"
                >
                    {{ primaryButtonLabel }}
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faListCheck } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import { useInventoryStockValidation } from '@/Composable/useInventoryStockValidation'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import TextField from '@/Components/Form/TextField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'

const props = defineProps({
    adjustment: {
        type: Object,
        default: null,
    },
    initialDraft: {
        type: Object,
        default: null,
    },
    requiresSupervision: {
        type: Boolean,
        default: false,
    },
    allowNegativeStock: {
        type: Boolean,
        default: false,
    },
})

const { outlets: userOutlets, selectedOutlet } = useAuth()
const { getOptions, enums } = useEnum()

const showItemPicker = ref(false)
const isHydratingDraft = ref(false)
const isEditMode = computed(() => Boolean(props.adjustment?.id))
const isRevisingRejected = computed(
    () =>
        props.adjustment?.status === (enums.value?.AdjustmentStatus?.Rejected || 'rejected')
)
const rejectionBannerText = computed(
    () => props.adjustment?.rejection_reason || props.adjustment?.notes || ''
)
const primaryButtonLabel = computed(() => {
    if (isRevisingRejected.value) {
        return props.requiresSupervision ? 'Ajukan Ulang' : 'Revisi & Terapkan'
    }
    return props.requiresSupervision ? 'Ajukan Persetujuan' : 'Terapkan'
})

onMounted(async () => {
    if (props.initialDraft?.payload && !isEditMode.value) {
        isHydratingDraft.value = true
        const p = props.initialDraft.payload
        if (p.outlet_id) form.outlet_id = String(p.outlet_id)
        if (p.notes !== undefined) form.notes = p.notes || ''
        if (Array.isArray(p.items)) {
            form.items = p.items.map(item => {
                const cur = Number(item.current_stock ?? 0)
                const res = Math.max(0, Number(item.reserved_stock ?? 0))
                return {
                    inventory_item_id: item.inventory_item_id || item.id,
                    name: item.name || '-',
                    sku: item.sku || '-',
                    uom: item.uom || '-',
                    current_stock: cur,
                    reserved_stock: res,
                    available_stock:
                        item.available_stock !== undefined && item.available_stock !== null
                            ? Number(item.available_stock)
                            : cur - res,
                    reason: item.reason || '',
                    qty_change: item.qty_change ?? item.qty_delta ?? '',
                    unit_cost: item.unit_cost ?? '',
                    description: item.description || '',
                }
            })
        }
        await nextTick()
        form.defaults()
        isHydratingDraft.value = false
    }
})

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: store.id,
    }))
)

const manualReasonOptions = computed(() => {
    const initialStockVal = enums.value?.AdjustmentReason?.InitialStock || 'initial_stock'
    return (getOptions('AdjustmentReason') || []).filter(opt => opt.value !== initialStockVal)
})

const form = useForm({
    outlet_id:
        props.adjustment?.outlet_id ||
        selectedOutlet.value?.id ||
        (userOutlets.value?.length === 1 ? userOutlets.value[0].id : ''),
    notes: props.adjustment?.notes || '',
    is_draft: false,
    items: (props.adjustment?.items || []).map(item => {
        const cur = Number(item.current_stock ?? 0)
        const res = Math.max(0, Number(item.reserved_stock ?? 0))
        return {
            inventory_item_id: item.inventory_item_id,
            name: item.inventory_item?.name || '-',
            sku: item.inventory_item?.sku || '-',
            uom: item.inventory_item?.uom?.name || '-',
            current_stock: cur,
            reserved_stock: res,
            available_stock:
                item.available_stock !== undefined && item.available_stock !== null
                    ? Number(item.available_stock)
                    : cur - res,
            reason: item.reason || '',
            qty_change: item.qty_change ?? '',
            unit_cost: item.unit_cost ?? '',
            description: item.description || '',
        }
    }),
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
    documentType: 'stock_adjustment',
    isEdit: isEditMode,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id || null,
    getPayload: () => ({
        outlet_id: form.outlet_id || null,
        notes: form.notes || '',
        items: form.items.map(item => ({
            inventory_item_id: item.inventory_item_id,
            name: item.name,
            sku: item.sku,
            uom: item.uom,
            current_stock: Number(item.current_stock ?? 0),
            reason: item.reason || '',
            qty_delta: item.qty_change === '' ? null : Number(item.qty_change),
            qty_change: item.qty_change,
            unit_cost: item.unit_cost,
            description: item.description || '',
        })),
    }),
    getSummaryMeta: () => ({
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
                subtitle: row.sku || row.uom || '',
            }
        },
    })

// Watch outlet changes on create mode: reset items if outlet changes
watch(
    () => form.outlet_id,
    (newVal, oldVal) => {
        if (!isEditMode.value && !isHydratingDraft.value && oldVal && newVal !== oldVal) {
            form.items = []
        }
    }
)

const getItemAvailableStock = item => {
    if (item?.available_stock !== undefined && item?.available_stock !== null) {
        return Number(item.available_stock)
    }
    return Number(item?.current_stock ?? 0) - Math.max(0, Number(item?.reserved_stock ?? 0))
}

const {
    hasStockShortage,
    stockShortageSummary,
    getRowError: getRowStockError,
} = useInventoryStockValidation({
    rows: computed(() => form.items),
    allowNegativeStock: computed(() => props.allowNegativeStock),
    getDemand: row => {
        const delta = Number(row?.qty_change || 0)
        return delta < 0 ? Math.abs(delta) : 0
    },
    getAvailableStock: getItemAvailableStock,
})

const calculateProjectedStock = item => {
    const current = getItemAvailableStock(item)
    const change = Number(item.qty_change || 0)
    return current + change
}

const netQtyChange = computed(() => {
    return form.items.reduce((sum, item) => sum + Number(item.qty_change || 0), 0)
})

const buildAdjustmentRow = item => {
    const cur = Number(item.current_stock ?? 0)
    const res = Math.max(0, Number(item.reserved_stock ?? 0))
    return {
        inventory_item_id: item.id,
        name: item.name,
        sku: item.sku || '-',
        uom: item.uom?.name || item.uom_name || '-',
        current_stock: cur,
        reserved_stock: res,
        available_stock:
            item.available_stock !== undefined && item.available_stock !== null
                ? Number(item.available_stock)
                : cur - res,
        reason: '',
        qty_change: '',
        unit_cost: '',
        description: '',
    }
}

const onInlineItemSelect = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
        return
    }
    form.items.push(buildAdjustmentRow(item))
    focusRowFirstInput(form.items.length - 1)
}

const onInlineItemDuplicate = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
    }
}

const onItemsSelected = newItems => {
    if (!Array.isArray(newItems) || newItems.length === 0) return
    const firstNewIdx = form.items.length
    newItems.forEach(item => {
        const exists = form.items.find(i => String(i.inventory_item_id) === String(item.id))
        if (!exists) {
            form.items.push(buildAdjustmentRow(item))
        }
    })
    if (form.items.length > firstNewIdx) {
        focusRowFirstInput(firstNewIdx)
    }
}

const removeItem = index => {
    form.items.splice(index, 1)
}

const submit = () => {
    if (hasStockShortage.value) return
    form.is_draft = false
    if (isEditMode.value) {
        form.put(route('inventory.adjustments.update', props.adjustment.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => forceClose(),
        })
        return
    }

    form.transform(data => applyDraftId({ ...data, is_draft: false }))
    form.post(route('inventory.adjustments.store'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                onPublished()
                forceClose()
            }
        },
    })
}
</script>
