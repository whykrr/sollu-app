<template>
    <div>
        <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />

        <div
            v-if="hasActiveSessionConflict"
            class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900"
        >
            <div class="font-bold">Outlet memiliki sesi opname aktif</div>
            <p class="text-[11px] text-amber-800 mt-0.5">
                Outlet ini sedang memiliki sesi aktif
                <strong>{{ activeConflictForOutlet.opname_number }}</strong>. Selesaikan atau
                batalkan sesi tersebut terlebih dahulu sebelum memposting opname baru.
            </p>
        </div>

        <form class="space-y-3" @submit.prevent="confirmSubmit">
            <!-- Pilihan Outlet (jika multi-outlet & tidak ada selectedOutlet aktif) -->
            <div v-if="outletOptions.length > 1 && !selectedOutlet">
                <SearchableDropdownField
                    id="quick_opname_outlet_id"
                    v-model="form.outlet_id"
                    label="Pilih Outlet"
                    placeholder="Pilih Outlet..."
                    search-placeholder="Cari outlet..."
                    :options="outletOptions"
                    :error="form.errors.outlet_id"
                    required
                />
            </div>

            <!-- Blind Count Toggle -->
            <label
                for="quick_opname_blind_count"
                class="rounded-lg border border-slate-200 bg-slate-50/50 p-3 flex items-center justify-between gap-3 cursor-pointer select-none hover:bg-slate-50 transition-colors"
            >
                <div>
                    <div class="text-xs font-bold text-slate-800">
                        Mode Hitung Buta (Blind Count)
                    </div>
                    <p class="text-[11px] text-slate-500">
                        Sembunyikan angka stok sistem di formulir dan pencarian selama mencatat
                        hasil fisik.
                    </p>
                </div>
                <Switch
                    id="quick_opname_blind_count"
                    v-model="form.is_blind_count"
                    size="sm"
                />
            </label>

            <DisclosureSection
                title="Catatan Opname"
                :closed-hint="form.notes ? 'Ada catatan' : 'Opsional'"
                :default-open="Boolean(form.notes)"
            >
                <TextareaField
                    id="quick_opname_notes"
                    v-model="form.notes"
                    label="Catatan"
                    placeholder="Tambahkan keterangan hitung fisik atau alasan sesi..."
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <!-- Daftar Barang & Input Fisik -->
            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Pencatatan Fisik Cepat</h3>
                        <p class="text-xs text-slate-500">
                            Pilih barang dan isi jumlah fisik riil di rak.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!form.outlet_id"
                            @click="showItemPicker = true"
                        >
                            <FontAwesomeIcon :icon="faListCheck" />
                            <span>Pilih Banyak</span>
                        </button>
                    </div>
                </div>

                <div v-if="form.errors.items" class="text-danger text-xs">
                    {{ form.errors.items }}
                </div>
                <div v-if="form.errors.outlet_id" class="text-danger text-xs">
                    {{ form.errors.outlet_id }}
                </div>

                <div
                    v-if="!form.outlet_id"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet terlebih dahulu untuk menambahkan barang opname.
                </div>

                <DrawerTableContainer
                    v-else
                    aria-label="Daftar barang opname cepat"
                    :active-row-context="activeRowContext"
                >
                    <table
                        class="w-full text-xs text-left border-collapse"
                        :class="form.is_blind_count ? 'min-w-[540px]' : 'min-w-[740px]'"
                    >
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th
                                    v-if="!form.is_blind_count"
                                    class="px-2.5 py-2 min-w-[115px] text-right"
                                >
                                    Stok Sistem
                                </th>
                                <th class="px-2.5 py-2 min-w-[155px]">
                                    Stok Fisik <span class="text-danger">*</span>
                                </th>
                                <th
                                    v-if="!form.is_blind_count"
                                    class="px-2.5 py-2 min-w-[120px] text-right"
                                >
                                    Selisih
                                </th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in form.items"
                                :key="item.inventory_item_id || index"
                                :data-nav-row="index"
                                class="align-top whitespace-nowrap"
                                :class="rowNavClass(index)"
                            >
                                <td class="px-2.5 py-2.5 text-center font-semibold text-slate-400">
                                    {{ index + 1 }}
                                </td>
                                <td class="px-2.5 py-2 table-sticky-col">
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
                                    v-if="!form.is_blind_count"
                                    class="px-2.5 py-2.5 text-right font-semibold text-slate-700 tabular-nums"
                                >
                                    {{ formatQty(item.system_qty) }}
                                </td>
                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'quick_actual_' + index"
                                        v-model="item.actual_qty"
                                        size="sm"
                                        :select-on-focus="true"
                                        placeholder="0"
                                        min="0"
                                        step="any"
                                        :error="form.errors[`items.${index}.actual_qty`]"
                                        required
                                    />
                                </td>
                                <td
                                    v-if="!form.is_blind_count"
                                    class="px-2.5 py-2.5 text-right font-bold tabular-nums"
                                    :class="differenceColor(item.actual_qty, item.system_qty)"
                                >
                                    {{ formatDifference(item.actual_qty, item.system_qty) }}
                                </td>
                                <td class="px-2 py-2 text-center">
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
                                id="quick_opn_inline_add"
                                :trailing-colspan="form.is_blind_count ? 2 : 4"
                                :api-url="route('inventory.opnames.search-items')"
                                :api-params="searchParams"
                                search-param-name="search"
                                :limit="20"
                                :min-dropdown-width="340"
                                :disabled-ids="form.items.map(i => i.inventory_item_id)"
                                :allow-select-disabled="true"
                                placeholder="+ Ketik / pilih barang..."
                                search-placeholder="Cari nama barang, SKU, atau barcode..."
                                hint="Enter atau panah ↓/↑ untuk pindah baris cepat."
                                @select="onInlineItemSelect"
                                @duplicate="onInlineItemDuplicate"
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
                                                {{ item.uom_name || item.uom?.name || '-' }}
                                            </div>
                                        </div>
                                        <div
                                            v-if="!form.is_blind_count"
                                            class="text-right shrink-0 text-[11px] text-slate-600 tabular-nums"
                                        >
                                            Stok: {{ formatQty(item.current_stock ?? 0) }}
                                        </div>
                                    </div>
                                </template>
                            </InlineItemAddRow>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <!-- Ringkasan Opname Cepat (mask selisih bila Blind Count) -->
                <div
                    v-if="form.items.length > 0"
                    class="grid gap-2 p-3 bg-slate-50 border border-slate-200 rounded-lg text-xs"
                    :class="form.is_blind_count ? 'grid-cols-2' : 'grid-cols-2 sm:grid-cols-5'"
                >
                    <div class="text-center">
                        <div class="text-slate-500 text-[11px]">Total Barang</div>
                        <div class="font-bold text-slate-800 text-sm mt-0.5 tabular-nums">
                            {{ summary.totalItems }}
                        </div>
                    </div>
                    <div v-if="form.is_blind_count" class="text-center">
                        <div class="text-slate-500 text-[11px]">Mode</div>
                        <div class="font-bold text-slate-700 text-sm mt-0.5">Hitung Buta</div>
                    </div>
                    <template v-else>
                        <div class="text-center">
                            <div class="text-slate-500 text-[11px]">Cocok</div>
                            <div class="font-bold text-slate-700 text-sm mt-0.5 tabular-nums">
                                {{ summary.matched }}
                            </div>
                        </div>
                        <div class="text-center">
                            <div class="text-slate-500 text-[11px]">Berselisih</div>
                            <div class="font-bold text-slate-800 text-sm mt-0.5 tabular-nums">
                                {{ summary.diff }}
                            </div>
                        </div>
                        <div class="text-center">
                            <div class="text-slate-500 text-[11px]">Total Surplus</div>
                            <div class="font-bold text-emerald-600 text-sm mt-0.5 tabular-nums">
                                +{{ formatQty(summary.surplus) }}
                            </div>
                        </div>
                        <div class="text-center col-span-2 sm:col-span-1">
                            <div class="text-slate-500 text-[11px]">Total Defisit</div>
                            <div class="font-bold text-danger text-sm mt-0.5 tabular-nums">
                                -{{ formatQty(summary.shortage) }}
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </form>

        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="form.outlet_id"
            :api-url="route('inventory.opnames.search-items')"
            :extra-params="form.is_blind_count ? { hide_stock: 1 } : {}"
            :hide-stock="form.is_blind_count"
            :already-selected-ids="form.items.map(i => i.inventory_item_id)"
            title="Pilih Barang Opname Cepat"
            @close="showItemPicker = false"
            @selected="onItemsSelected"
        />

        <DraftFormFooter
            :processing="form.processing"
            :saving-draft="savingDraft"
            :show-draft-button="canUseDraft"
            @cancel="handleCancel"
            @save-draft="saveDraft()"
        >
            <template #primary>
                <button
                    type="button"
                    class="btn btn-main cursor-pointer"
                    :disabled="
                        form.processing ||
                        form.items.length === 0 ||
                        !form.outlet_id ||
                        hasActiveSessionConflict
                    "
                    @click="confirmSubmit"
                >
                    {{ primaryLabel }}
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, nextTick } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faListCheck } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useStockOpname } from '@/Composable/useStockOpname'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import { useModalStore } from '@/store/notification'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'

const props = defineProps({
    initialDraft: { type: Object, default: null },
    opnameSettings: { type: Object, default: () => ({}) },
    requiresSupervision: { type: Boolean, default: false },
    activeSessions: { type: Array, default: () => [] },
})

const modalStore = useModalStore()
const { outlets: userOutlets, selectedOutlet } = useAuth()
const { formatQty, formatDifference, differenceColor, calculateSummary } = useStockOpname()

const showItemPicker = ref(false)
const isHydrating = ref(false)

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: store.id,
    }))
)

const initialOutletId =
    selectedOutlet.value?.id || (userOutlets.value?.length === 1 ? userOutlets.value[0].id : '')

const form = useForm({
    outlet_id: initialOutletId,
    opname_mode: 'quick',
    is_blind_count: Boolean(props.opnameSettings?.default_blind_count),
    notes: '',
    draft_id: null,
    items: [],
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

const {
    draftMeta,
    staleWarnings,
    savingDraft,
    canUseDraft,
    saveDraft,
    applyDraftId,
    onPublished,
} = useDocumentDraft({
    documentType: 'stock_opname',
    isEdit: false,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id,
    getPayload: () => ({
        outlet_id: form.outlet_id,
        is_blind_count: form.is_blind_count,
        notes: form.notes,
        items: form.items.map(i => ({
            inventory_item_id: i.inventory_item_id,
            name: i.name,
            sku: i.sku,
            uom: i.uom,
            system_qty: i.system_qty,
            actual_qty: i.actual_qty,
        })),
    }),
    getSummaryMeta: () => ({
        item_count: form.items.length,
        is_blind_count: form.is_blind_count,
    }),
})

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

const searchParams = computed(() => ({
    outlet_id: form.outlet_id,
    ...(form.is_blind_count ? { hide_stock: 1 } : {}),
}))

const activeConflictForOutlet = computed(() => {
    if (!form.outlet_id) return null
    return (
        props.activeSessions.find(s => String(s.outlet_id) === String(form.outlet_id)) || null
    )
})

const hasActiveSessionConflict = computed(() => Boolean(activeConflictForOutlet.value))

const primaryLabel = computed(() =>
    props.requiresSupervision ? 'Ajukan Persetujuan' : 'Posting & Sesuaikan Stok'
)

const summary = computed(() =>
    calculateSummary(form.items, { isBlind: form.is_blind_count })
)

onMounted(async () => {
    if (props.initialDraft?.payload) {
        isHydrating.value = true
        const p = props.initialDraft.payload
        if (p.outlet_id) form.outlet_id = p.outlet_id
        form.is_blind_count = Boolean(p.is_blind_count)
        form.notes = p.notes || ''
        if (Array.isArray(p.items)) {
            form.items = p.items.map(i => ({
                inventory_item_id: i.inventory_item_id,
                name: i.name || '-',
                sku: i.sku || '-',
                uom: i.uom || '-',
                system_qty: p.is_blind_count ? null : Number(i.system_qty ?? 0),
                actual_qty:
                    i.actual_qty !== null && i.actual_qty !== undefined && i.actual_qty !== ''
                        ? Number(i.actual_qty)
                        : '',
            }))
        }
        await nextTick()
        form.defaults()
        isHydrating.value = false
    } else {
        await nextTick()
        form.defaults()
    }
})

watch(
    () => form.outlet_id,
    (newVal, oldVal) => {
        if (!isHydrating.value && oldVal && newVal !== oldVal) {
            form.items = []
        }
    }
)

const buildRow = item => ({
    inventory_item_id: item.id,
    name: item.name,
    sku: item.sku || '-',
    uom: item.uom_name || item.uom?.name || '-',
    system_qty: form.is_blind_count ? null : Number(item.current_stock ?? 0),
    actual_qty: form.is_blind_count ? '' : Number(item.current_stock ?? 0),
})

const onInlineItemSelect = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
        return
    }
    form.items.push(buildRow(item))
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
    const existingSet = new Set(form.items.map(i => String(i.inventory_item_id)))
    const firstNewIdx = form.items.length
    newItems.forEach(item => {
        const key = String(item.id)
        if (!existingSet.has(key)) {
            existingSet.add(key)
            form.items.push(buildRow(item))
        }
    })
    if (form.items.length > firstNewIdx) {
        focusRowFirstInput(firstNewIdx)
    }
}

const removeItem = idx => {
    form.items.splice(idx, 1)
}

const confirmSubmit = () => {
    if (form.items.length === 0 || !form.outlet_id) return

    const hasMissingActual = form.items.some(
        i => i.actual_qty === '' || i.actual_qty === null || i.actual_qty === undefined
    )
    if (hasMissingActual) {
        form.setError('items', 'Isi jumlah stok fisik untuk seluruh barang sebelum melanjutkan.')
        return
    }

    const title = props.requiresSupervision
        ? 'Ajukan Persetujuan Stock Opname'
        : 'Posting & Sesuaikan Saldo Stok'
    const message = props.requiresSupervision
        ? 'Hasil penghitungan fisik akan diajukan ke supervisor untuk diperiksa sebelum saldo stok diubah. Lanjutkan?'
        : 'Saldo stok persediaan di outlet ini akan langsung disesuaikan berdasarkan hasil penghitungan fisik. Lanjutkan?'

    modalStore.open({
        title,
        message,
        confirmText: props.requiresSupervision ? 'Ya, Ajukan' : 'Ya, Posting Sekarang',
        confirmButtonClass: 'btn btn-main',
        onConfirm: () => executeSubmit(),
    })
}

const executeSubmit = () => {
    form.transform(data =>
        applyDraftId({
            outlet_id: data.outlet_id,
            opname_mode: 'quick',
            is_blind_count: data.is_blind_count,
            notes: data.notes,
            items: data.items.map(i => ({
                inventory_item_id: i.inventory_item_id,
                actual_qty: Number(i.actual_qty),
            })),
        })
    ).post(route('inventory.opnames.store'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            onPublished()
            forceClose()
        },
    })
}
</script>
