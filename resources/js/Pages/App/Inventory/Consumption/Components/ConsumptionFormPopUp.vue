<template>
    <div class="space-y-3">
        <div
            v-if="errorMessage"
            class="p-3 rounded-lg bg-red-50 border border-red-200 text-xs text-red-700"
        >
            {{ errorMessage }}
        </div>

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
            class="p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-800 space-y-0.5"
        >
            <div class="font-bold">Stok Tersedia Tidak Cukup</div>
            <p class="text-rose-700">{{ stockShortageSummary }}</p>
        </div>

        <form class="space-y-3" @submit.prevent="submit()">
            <!-- Outlet hanya tampil jika buat baru, multi-outlet, & tidak ada selectedOutlet aktif -->
            <div v-if="!isEditMode && outletOptions.length > 1 && !selectedOutlet">
                <SearchableDropdownField
                    id="consumption_outlet_id"
                    v-model="form.outlet_id"
                    label="Pilih Outlet"
                    placeholder="Pilih outlet..."
                    search-placeholder="Cari outlet..."
                    size="sm"
                    :options="outletOptions"
                    :error="form.errors.outlet_id"
                    required
                />
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <DropdownField
                    id="consumption_category"
                    v-model="form.category"
                    label="Kategori Tujuan"
                    size="sm"
                    placeholder="Pilih kategori..."
                    :options="categoryOptions"
                    :error="form.errors.category"
                    required
                />

                <TextField
                    id="consumption_date"
                    v-model="form.consumption_date"
                    type="datetime-local"
                    label="Tanggal Pemakaian"
                    size="sm"
                    :error="form.errors.consumption_date"
                />
            </div>

            <DisclosureSection
                title="Penerima, Departemen & Catatan"
                :closed-hint="optionalHint"
                :default-open="Boolean(form.recipient_name || form.department_name || form.notes)"
                :error="
                    Boolean(
                        form.errors.recipient_name ||
                        form.errors.department_name ||
                        form.errors.notes
                    )
                "
            >
                <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                    <TextField
                        id="recipient_name"
                        v-model="form.recipient_name"
                        label="Penerima / PIC"
                        size="sm"
                        placeholder="Nama penerima atau penanggung jawab"
                        :error="form.errors.recipient_name"
                    />
                    <TextField
                        id="department_name"
                        v-model="form.department_name"
                        label="Departemen / Divisi"
                        size="sm"
                        placeholder="Marketing, HR, Dapur, dll."
                        :error="form.errors.department_name"
                    />
                </div>
                <TextareaField
                    id="consumption_notes"
                    v-model="form.notes"
                    label="Catatan Dokumen"
                    placeholder="Keterangan tambahan penggunaan barang..."
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <!-- Daftar Item -->
            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Daftar Barang Dipakai</h3>
                        <p class="text-xs text-slate-500">
                            Pilih barang non-penjualan yang dikeluarkan untuk kebutuhan internal
                            atau operasional.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer self-start sm:self-auto"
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

                <div v-if="form.errors.items" class="text-danger text-xs">
                    {{ form.errors.items }}
                </div>

                <div
                    v-if="!form.outlet_id"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet terlebih dahulu untuk mencari barang inventori.
                </div>

                <DrawerTableContainer
                    v-else
                    aria-label="Daftar barang pemakaian internal"
                    :active-row-context="activeRowContext"
                >
                    <table class="w-full text-xs text-left min-w-[680px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Stok Tersedia</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">
                                    Qty <span class="text-danger">*</span>
                                </th>
                                <th v-if="canViewCost" class="px-2.5 py-2 min-w-[115px] text-right">
                                    Est. HPP
                                </th>
                                <th class="px-2.5 py-2 min-w-[175px]">Keterangan</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(row, index) in form.items"
                                :key="row.inventory_item_id"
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
                                        :title="row.name"
                                    >
                                        {{ row.name }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        {{ row.sku || '-' }} • {{ row.uom_name || 'Pcs' }}
                                    </div>
                                </td>
                                <td class="px-2.5 py-2.5 text-right tabular-nums whitespace-nowrap">
                                    <div
                                        class="font-semibold"
                                        :class="
                                            getRowAvailableStock(row) <= 0
                                                ? 'text-danger'
                                                : 'text-slate-700'
                                        "
                                    >
                                        {{ getRowAvailableStock(row) }}
                                        <span class="font-normal text-slate-400">
                                            {{ row.uom_name || 'Pcs' }}
                                        </span>
                                    </div>
                                    <div
                                        v-if="Number(row.reserved_stock || 0) > 0"
                                        class="text-[10px] font-medium text-amber-700"
                                    >
                                        Terkunci: {{ row.reserved_stock }}
                                    </div>
                                </td>
                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'cons_qty_' + index"
                                        v-model="row.qty"
                                        size="sm"
                                        :select-on-focus="true"
                                        placeholder="1"
                                        min="0.01"
                                        step="any"
                                        :error="
                                            form.errors[`items.${index}.qty`] ||
                                            getRowStockError(index)
                                        "
                                        required
                                    />
                                </td>
                                <td
                                    v-if="canViewCost"
                                    class="px-2.5 py-2.5 text-right tabular-nums text-slate-700 whitespace-nowrap"
                                >
                                    {{
                                        formatIDR(Number(row.qty || 0) * Number(row.unit_cost || 0))
                                    }}
                                </td>
                                <td class="px-2 py-2">
                                    <TextField
                                        :id="'cons_note_' + index"
                                        v-model="row.notes"
                                        size="sm"
                                        placeholder="Opsional"
                                        :error="form.errors[`items.${index}.notes`]"
                                    />
                                </td>
                                <td class="px-2 py-2 text-center whitespace-nowrap">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Hapus barang"
                                        @click="removeItem(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>

                            <InlineItemAddRow
                                id="cons_inline_add_item"
                                :trailing-colspan="canViewCost ? 5 : 4"
                                :api-url="route('inventory.consumptions.search-items')"
                                :api-params="{ outlet_id: form.outlet_id }"
                                search-param-name="search"
                                :limit="25"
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
                                                {{ item.uom?.name || item.uom_name || 'Pcs' }}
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

                <!-- Ringkasan Total -->
                <div
                    v-if="form.items.length > 0"
                    class="flex items-center justify-between p-3 bg-slate-50 border border-slate-200 rounded-lg text-xs"
                >
                    <div>
                        <div class="text-slate-500">Total Barang</div>
                        <div class="font-bold text-slate-800">{{ form.items.length }} Item</div>
                    </div>
                    <div v-if="canViewCost" class="text-right">
                        <div class="text-slate-500">Estimasi Beban (OPEX)</div>
                        <div class="font-bold text-danger tabular-nums">
                            {{ formatIDR(estimatedTotalCost) }}
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="form.outlet_id"
            :api-url="route('inventory.consumptions.search-items')"
            :already-selected-ids="form.items.map(i => i.inventory_item_id)"
            title="Pilih Barang Pemakaian Internal"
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
                    :disabled="isSubmitDisabled"
                    @click="submit()"
                >
                    {{ primaryButtonLabel }}
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faListCheck, faTrash } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import TextField from '@/Components/Form/TextField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import { useInventoryStockValidation } from '@/Composable/useInventoryStockValidation'

const props = defineProps({
    document: { type: Object, default: null },
    initialDraft: { type: Object, default: null },
    outlets: { type: Array, default: () => [] },
    requiresSupervision: { type: Boolean, default: false },
    canViewCost: { type: Boolean, default: true },
    allowNegativeStock: { type: Boolean, default: false },
})

const { selectedOutlet } = useAuth()
const { getOptions, enums } = useEnum()

const isReady = ref(false)
const showItemPicker = ref(false)
const errorMessage = ref('')

const isEditMode = computed(() => Boolean(props.document?.id))
const isRevisingRejected = computed(() => props.document?.status === 'rejected')
const rejectionBannerText = computed(() => props.document?.rejection_reason || '')
const primaryButtonLabel = computed(() => {
    if (isRevisingRejected.value) {
        return props.requiresSupervision ? 'Ajukan Ulang' : 'Revisi & Terapkan'
    }
    return props.requiresSupervision ? 'Ajukan Persetujuan' : 'Simpan & Terapkan'
})

const toDateTimeLocal = value => {
    if (!value) return ''
    const d = new Date(value)
    if (Number.isNaN(d.getTime())) {
        return String(value).slice(0, 16).replace(' ', 'T')
    }
    const pad = n => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

const outletOptions = computed(() =>
    (props.outlets || []).map(o => ({
        value: String(o.id),
        label: o.name,
    }))
)

const categoryOptions = computed(() => getOptions('StockConsumptionCategory') || [])
const defaultCategory = computed(
    () => props.document?.category || enums.value?.StockConsumptionCategory?.Operational || ''
)

const defaultOutletId = computed(() => {
    if (props.document?.outlet_id) return String(props.document.outlet_id)
    if (selectedOutlet.value?.id) return String(selectedOutlet.value.id)
    if (props.outlets?.length === 1) return String(props.outlets[0].id)
    return ''
})

const form = useForm({
    outlet_id: defaultOutletId.value,
    category: defaultCategory.value,
    consumption_date: toDateTimeLocal(props.document?.consumption_date),
    recipient_name: props.document?.recipient_name || '',
    department_name: props.document?.department_name || '',
    notes: props.document?.notes || '',
    is_draft: false,
    items: (props.document?.items || []).map(i => {
        const cur = Number(i.current_stock ?? 0)
        const res = Math.max(0, Number(i.reserved_stock ?? 0))
        return {
            inventory_item_id: String(i.inventory_item_id),
            name: i.inventory_item?.name || 'Item',
            sku: i.inventory_item?.product_item?.sku || '-',
            uom_name: i.inventory_item?.uom?.name || 'Pcs',
            current_stock: cur,
            reserved_stock: res,
            available_stock:
                i.available_stock !== undefined && i.available_stock !== null
                    ? Number(i.available_stock)
                    : cur - res,
            qty: Number(i.qty),
            unit_cost: Number(i.unit_cost || 0),
            notes: i.notes || '',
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
    documentType: 'stock_consumption',
    isEdit: isEditMode,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id || null,
    getPayload: () => ({
        outlet_id: form.outlet_id || null,
        category: form.category || '',
        consumption_date: form.consumption_date || null,
        recipient_name: form.recipient_name || '',
        department_name: form.department_name || '',
        notes: form.notes || '',
        items: form.items.map(r => ({
            inventory_item_id: r.inventory_item_id,
            name: r.name,
            sku: r.sku,
            uom_name: r.uom_name,
            qty: r.qty,
            unit_cost: r.unit_cost,
            notes: r.notes || '',
        })),
    }),
    getSummaryMeta: () => ({
        item_count: form.items.length,
        estimated_total: estimatedTotalCost.value || null,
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

const optionalHint = computed(() => {
    const filled = [form.recipient_name, form.department_name, form.notes].filter(Boolean).length
    return filled > 0 ? `${filled} terisi` : 'Opsional'
})

const estimatedTotalCost = computed(() =>
    form.items.reduce(
        (sum, row) => sum + Math.max(0, Number(row.qty || 0)) * Number(row.unit_cost || 0),
        0
    )
)

const getRowAvailableStock = row => {
    if (row?.available_stock !== undefined && row?.available_stock !== null) {
        return Number(row.available_stock)
    }
    return Number(row?.current_stock ?? 0) - Math.max(0, Number(row?.reserved_stock ?? 0))
}

const {
    hasStockShortage,
    stockShortageSummary,
    getRowError: getRowStockError,
} = useInventoryStockValidation({
    rows: computed(() => form.items),
    allowNegativeStock: computed(() => props.allowNegativeStock),
    getAvailableStock: getRowAvailableStock,
})

const isSubmitDisabled = computed(
    () =>
        form.processing ||
        !isReady.value ||
        !form.outlet_id ||
        form.items.length === 0 ||
        (!isRevisingRejected.value && !form.isDirty) ||
        hasStockShortage.value
)

watch(
    () => form.outlet_id,
    (newVal, oldVal) => {
        if (!isEditMode.value && isReady.value && oldVal && newVal !== oldVal) {
            form.items = []
        }
    }
)

const buildConsumptionRow = item => {
    const cur = Number(item.current_stock ?? 0)
    const res = Math.max(0, Number(item.reserved_stock ?? 0))
    return {
        inventory_item_id: String(item.id),
        name: item.name,
        sku: item.sku || '-',
        uom_name: item.uom?.name || item.uom_name || 'Pcs',
        current_stock: cur,
        reserved_stock: res,
        available_stock:
            item.available_stock !== undefined && item.available_stock !== null
                ? Number(item.available_stock)
                : cur - res,
        qty: 1,
        unit_cost: Number(item.average_cost || 0),
        notes: '',
    }
}

const onInlineItemSelect = item => {
    const existingIdx = form.items.findIndex(r => String(r.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
        return
    }
    form.items.push(buildConsumptionRow(item))
    focusRowFirstInput(form.items.length - 1)
}

const onInlineItemDuplicate = item => {
    const existingIdx = form.items.findIndex(r => String(r.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
    }
}

const onItemsSelected = newItems => {
    if (!Array.isArray(newItems) || newItems.length === 0) return
    const firstNewIdx = form.items.length
    newItems.forEach(item => {
        const exists = form.items.some(r => String(r.inventory_item_id) === String(item.id))
        if (!exists) {
            form.items.push(buildConsumptionRow(item))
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
    errorMessage.value = ''
    if (form.items.length === 0) {
        errorMessage.value = 'Tambahkan minimal 1 barang terlebih dahulu.'
        return
    }
    if (hasStockShortage.value) {
        errorMessage.value = stockShortageSummary.value || 'Stok tersedia tidak cukup.'
        return
    }

    form.transform(data =>
        applyDraftId({
            outlet_id: data.outlet_id,
            category: data.category,
            consumption_date: data.consumption_date || null,
            recipient_name: data.recipient_name || null,
            department_name: data.department_name || null,
            notes: data.notes || null,
            is_draft: false,
            items: data.items.map(r => ({
                inventory_item_id: r.inventory_item_id,
                qty: Number(r.qty),
                notes: r.notes || null,
            })),
        })
    )

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                onPublished()
                forceClose()
            }
        },
        onError: errs => {
            errorMessage.value = Object.values(errs).flat().join(' ')
        },
    }

    if (isEditMode.value) {
        form.put(route('inventory.consumptions.update', props.document.id), options)
    } else {
        form.post(route('inventory.consumptions.store'), options)
    }
}

onMounted(async () => {
    if (props.initialDraft?.payload && !isEditMode.value) {
        const p = props.initialDraft.payload
        if (p.outlet_id) form.outlet_id = String(p.outlet_id)
        if (p.category) form.category = p.category
        if (p.consumption_date) form.consumption_date = toDateTimeLocal(p.consumption_date)
        if (p.recipient_name !== undefined) form.recipient_name = p.recipient_name || ''
        if (p.department_name !== undefined) form.department_name = p.department_name || ''
        if (p.notes !== undefined) form.notes = p.notes || ''
        if (Array.isArray(p.items)) {
            form.items = p.items.map(r => {
                const cur = Number(r.current_stock ?? 0)
                const res = Math.max(0, Number(r.reserved_stock ?? 0))
                return {
                    inventory_item_id: String(r.inventory_item_id || r.id || ''),
                    name: r.name || 'Item',
                    sku: r.sku || '-',
                    uom_name: r.uom_name || 'Pcs',
                    current_stock: cur,
                    reserved_stock: res,
                    available_stock:
                        r.available_stock !== undefined && r.available_stock !== null
                            ? Number(r.available_stock)
                            : cur - res,
                    qty: Number(r.qty ?? 1),
                    unit_cost: Number(r.unit_cost ?? 0),
                    notes: r.notes || '',
                }
            })
        }
    }
    if (!form.category && enums.value?.StockConsumptionCategory?.Operational) {
        form.category = enums.value.StockConsumptionCategory.Operational
    }
    await nextTick()
    form.defaults()
    isReady.value = true
})
</script>
