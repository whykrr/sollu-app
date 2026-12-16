<template>
    <div>
        <form class="space-y-3" @submit.prevent="confirmSubmit(opname ? 'final' : 'save')">
            <!-- Info Dokumen Jika Mode Edit / Update -->
            <div
                v-if="opname"
                class="flex flex-col sm:flex-row sm:items-center justify-between p-3 bg-slate-50 border border-slate-200 rounded-lg gap-2 text-xs"
            >
                <div>
                    <div class="text-slate-500">Nomor Opname</div>
                    <div class="font-bold text-slate-800 text-sm">
                        {{ opname.opname_number }}
                    </div>
                </div>
                <div>
                    <div class="text-slate-500">Outlet</div>
                    <div class="font-semibold text-slate-800">
                        {{ opname.outlet?.name || '-' }}
                    </div>
                </div>
                <div>
                    <div class="text-slate-500">Status</div>
                    <span
                        class="badge"
                        :class="getColor('StockOpnameStatus', opname.status) || 'badge-warning'"
                    >
                        {{ getLabel('StockOpnameStatus', opname.status) }}
                    </span>
                </div>
            </div>

            <!-- Pilihan Outlet: HANYA jika buat baru, outlet user > 1 DAN tidak ada selectedOutlet aktif -->
            <div
                v-if="!opname && outletOptions.length > 1 && !selectedOutlet"
                class="grid grid-cols-1 gap-2"
            >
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

            <div
                v-if="!opname"
                class="rounded-lg border border-slate-200 bg-slate-50/50 p-3 flex items-center justify-between gap-3"
            >
                <div>
                    <div class="text-xs font-bold text-slate-800">
                        Mode Hitung Buta (Blind Count)
                    </div>
                    <p class="text-[11px] text-slate-500">
                        Sembunyikan angka stok sistem selama sesi opname berjalan agar petugas wajib
                        menghitung stok fisik riil.
                    </p>
                </div>
                <input
                    v-model="form.is_blind_count"
                    type="checkbox"
                    class="rounded border-slate-300 text-main focus:ring-main/30 h-4 w-4 cursor-pointer"
                />
            </div>

            <DisclosureSection
                title="Catatan Sesi"
                :closed-hint="form.notes ? 'Ada catatan' : 'Opsional'"
                :default-open="Boolean(form.notes)"
            >
                <TextareaField
                    id="notes"
                    v-model="form.notes"
                    label="Catatan Sesi"
                    placeholder="Tambahkan keterangan kondisi lapangan atau catatan opname..."
                    :class="{ 'is-invalid': form.errors.notes }"
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <!-- Section Daftar Barang & Input Fisik -->
            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Pencatatan Fisik Stok</h3>
                        <p class="text-xs text-slate-500">
                            Hitung dan masukkan jumlah fisik aktual untuk masing-masing barang.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!activeOutletId"
                            :title="
                                !activeOutletId
                                    ? 'Pilih outlet terlebih dahulu'
                                    : 'Pilih beberapa barang sekaligus'
                            "
                            @click="showItemPicker = true"
                        >
                            <FontAwesomeIcon :icon="faListCheck" />
                            <span>Pilih Banyak</span>
                        </button>
                        <button
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!activeOutletId || isLoadingItems"
                            @click="loadAllItems(false)"
                        >
                            <span>{{ isLoadingItems ? 'Memuat...' : 'Muat Semua Barang' }}</span>
                        </button>
                    </div>
                </div>

                <div v-if="form.errors.items" class="text-danger text-xs mb-1">
                    {{ form.errors.items }}
                </div>

                <!-- Petunjuk Jika Outlet Belum Terpilih -->
                <div
                    v-if="!activeOutletId"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet terlebih dahulu untuk memulai pencatatan fisik stok.
                </div>

                <!-- Daftar Item Opname (Hybrid Inline Entry + Single-Line Horizontal Scroll) -->
                <DrawerTableContainer
                    v-else
                    aria-label="Daftar barang stock opname"
                    :active-row-context="activeRowContext"
                >
                    <table class="w-full text-xs text-left min-w-[780px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Stok Sistem</th>
                                <th class="px-2.5 py-2 min-w-[160px]">
                                    Stok Fisik <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[125px] text-right">Selisih Fisik</th>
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

                                <td class="px-2.5 py-2.5 text-right font-semibold text-slate-700">
                                    {{ item.system_qty }}
                                    <span class="font-normal text-slate-400">
                                        {{ item.uom || '' }}
                                    </span>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'actual_' + index"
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

                                <td class="px-2.5 py-2.5 text-right font-bold">
                                    <span
                                        :class="differenceColor(item.actual_qty, item.system_qty)"
                                    >
                                        {{ formatDifference(item.actual_qty, item.system_qty) }}
                                        <span class="font-normal text-slate-400">
                                            {{ item.uom || '' }}
                                        </span>
                                    </span>
                                </td>

                                <td class="px-2 py-2 text-center">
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
                                id="opn_inline_add_item"
                                :trailing-colspan="4"
                                :api-url="route('api.internal.inventory-items.search')"
                                :api-params="{ outlet_id: activeOutletId }"
                                search-param-name="search"
                                :limit="20"
                                :min-dropdown-width="340"
                                :disabled-ids="form.items.map(i => i.inventory_item_id)"
                                :allow-select-disabled="true"
                                placeholder="+ Ketik / pilih barang..."
                                search-placeholder="Cari nama barang, SKU, atau barcode..."
                                hint="Gunakan Enter atau panah ↓/↑ untuk berpindah baris cepat."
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
                                            Stok: {{ item.current_stock ?? 0 }}
                                        </div>
                                    </div>
                                </template>
                            </InlineItemAddRow>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <!-- Tombol Muat Lebih Banyak Jika Paginasi Masih Ada -->
                <div v-if="hasMoreItems" class="text-center pt-2">
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px]"
                        :disabled="isLoadingItems"
                        @click="loadAllItems(true)"
                    >
                        {{ isLoadingItems ? 'Memuat...' : 'Muat Lebih Banyak Barang' }}
                    </button>
                </div>

                <!-- Ringkasan Total Hasil Opname -->
                <div
                    v-if="form.items.length > 0"
                    class="grid grid-cols-2 sm:grid-cols-5 gap-2 p-3 bg-slate-50 border border-slate-200 rounded-lg text-xs mt-2"
                >
                    <div class="text-center">
                        <div class="text-slate-500 text-[11px]">Total Barang</div>
                        <div class="font-bold text-slate-800 text-sm mt-0.5">
                            {{ summary.totalItems }}
                        </div>
                    </div>
                    <div class="text-center">
                        <div class="text-slate-500 text-[11px]">Cocok</div>
                        <div class="font-bold text-slate-700 text-sm mt-0.5">
                            {{ summary.matched }}
                        </div>
                    </div>
                    <div class="text-center">
                        <div class="text-slate-500 text-[11px]">Berselisih</div>
                        <div class="font-bold text-slate-800 text-sm mt-0.5">
                            {{ summary.diff }}
                        </div>
                    </div>
                    <div class="text-center">
                        <div class="text-slate-500 text-[11px]">Total Surplus</div>
                        <div class="font-bold text-emerald-600 text-sm mt-0.5">
                            +{{ summary.surplus }}
                        </div>
                    </div>
                    <div class="text-center col-span-2 sm:col-span-1">
                        <div class="text-slate-500 text-[11px]">Total Shortage</div>
                        <div class="font-bold text-danger text-sm mt-0.5">
                            -{{ summary.shortage }}
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <!-- Reusable Multi-Select Item Picker Modal -->
        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="activeOutletId"
            :already-selected-ids="form.items.map(i => i.inventory_item_id)"
            title="Pilih Barang Stok Opname"
            @close="showItemPicker = false"
            @selected="onItemsSelected"
        />

        <Teleport v-if="isMounted" to="#popUpFooter">
            <!-- Edit mode: Left: Batalkan Opname & Simpan Draf -->
            <div v-if="opname" class="mr-auto flex items-center gap-1.5">
                <button
                    v-if="canDelete"
                    type="button"
                    class="btn btn-flat text-danger cursor-pointer"
                    title="Batalkan (Hapus) sesi opname ini"
                    aria-label="Batalkan Opname"
                    :disabled="form.processing"
                    @click="confirmDelete"
                >
                    Batalkan Opname
                </button>
                <button
                    type="button"
                    class="btn btn-outline-secondary cursor-pointer"
                    title="Simpan draf hasil perhitungan fisik"
                    aria-label="Simpan Draf"
                    :disabled="form.processing || form.items.length === 0"
                    @click="executeProgressSave"
                >
                    Simpan Draf
                </button>
            </div>

            <!-- Batal button -->
            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                title="Batal dan tutup formulir"
                aria-label="Batal"
                :disabled="form.processing"
                @click="handleCancel"
            >
                Batal
            </button>

            <!-- Create mode: Mulai Hitung -->
            <button
                v-if="!opname"
                type="button"
                class="btn btn-main cursor-pointer"
                title="Mulai sesi penghitungan fisik stok"
                aria-label="Mulai Hitung"
                :disabled="form.processing || form.items.length === 0 || !activeOutletId"
                @click="confirmSubmit('save')"
            >
                Mulai Hitung
            </button>

            <!-- Edit mode: Posting -->
            <button
                v-else
                type="button"
                class="btn btn-main cursor-pointer"
                title="Posting hasil opname dan rekonsiliasi selisih"
                aria-label="Posting"
                :disabled="form.processing || form.items.length === 0"
                @click="confirmSubmit('final')"
            >
                Posting
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faListCheck } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useModalStore } from '@/store/notification'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'

const props = defineProps({
    opname: {
        type: Object,
        default: null,
    },
})

const page = usePage()
const modalStore = useModalStore()
const { outlets: userOutlets, selectedOutlet } = useAuth()
const { getLabel, getColor } = useEnum()

const can = permission => {
    return (
        page.props.auth?.permissions?.includes(permission) ||
        page.props.auth?.permissions?.includes('inventory.*') ||
        page.props.auth?.permissions?.includes('business.*') ||
        Boolean(page.props.auth?.user?.is_root_user)
    )
}
const canDelete = computed(() => can('inventory.opname.delete'))

const confirmDelete = () => {
    if (!props.opname?.id) return
    modalStore.openModalDelete(route('inventory.opnames.destroy', props.opname.id))
}

const isMounted = ref(false)
const showItemPicker = ref(false)
const currentPage = ref(1)
const hasMoreItems = ref(false)
const isLoadingItems = ref(false)

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: store.id,
    }))
)

const initialOutletId = props.opname
    ? props.opname.outlet_id
    : selectedOutlet.value?.id || (userOutlets.value?.length === 1 ? userOutlets.value[0].id : '')

const form = useForm({
    outlet_id: initialOutletId,
    notes: props.opname?.notes || '',
    is_blind_count: Boolean(props.opname?.is_blind_count),
    is_final: true,
    items: [],
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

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

const activeOutletId = computed(() => props.opname?.outlet_id || form.outlet_id)

onMounted(() => {
    isMounted.value = true
    currentPage.value = 1
    hasMoreItems.value = false

    if (props.opname && props.opname.items) {
        form.items = props.opname.items.map(i => ({
            inventory_item_id: i.inventory_item_id,
            name: i.inventory_item?.name || '-',
            sku: i.inventory_item?.sku || '-',
            uom: i.inventory_item?.uom?.name || '-',
            system_qty: Number(i.system_qty ?? 0),
            actual_qty: Number(i.actual_qty ?? i.system_qty ?? 0),
        }))
        form.defaults()
    }
})

// Watch outlet change on create mode: reset items
watch(
    () => form.outlet_id,
    (newVal, oldVal) => {
        if (oldVal && newVal !== oldVal && !props.opname) {
            form.items = []
        }
    }
)

const summary = computed(() => {
    let totalItems = form.items.length
    let matched = 0
    let diffCount = 0
    let surplus = 0
    let shortage = 0

    form.items.forEach(item => {
        const diff = Number(item.actual_qty || 0) - Number(item.system_qty || 0)
        if (diff === 0) {
            matched++
        } else {
            diffCount++
            if (diff > 0) surplus += diff
            if (diff < 0) shortage += Math.abs(diff)
        }
    })

    return {
        totalItems,
        matched,
        diff: diffCount,
        surplus: Number(surplus.toFixed(2)),
        shortage: Number(shortage.toFixed(2)),
    }
})

const buildOpnameRow = item => ({
    inventory_item_id: item.id,
    name: item.name,
    sku: item.sku || '-',
    uom: item.uom?.name || item.uom_name || '-',
    system_qty: Number(item.current_stock ?? 0),
    actual_qty: Number(item.current_stock ?? 0),
})

const onInlineItemSelect = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
        return
    }
    form.items.push(buildOpnameRow(item))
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
            form.items.push(buildOpnameRow(item))
        }
    })
    if (form.items.length > firstNewIdx) {
        focusRowFirstInput(firstNewIdx)
    }
}

const loadAllItems = async (isLoadMore = false) => {
    const outletId = activeOutletId.value
    if (!outletId) return

    if (!isLoadMore) {
        currentPage.value = 1
    }

    isLoadingItems.value = true
    try {
        const response = await axios.get(route('api.internal.inventory-items.partial'), {
            params: {
                outlet_id: outletId,
                page: currentPage.value,
                limit: 50,
            },
        })

        const newItems = response.data.data || []
        const meta = response.data.meta || {}

        newItems.forEach(i => {
            if (!form.items.find(existing => existing.inventory_item_id === i.id)) {
                form.items.push({
                    inventory_item_id: i.id,
                    name: i.name,
                    sku: i.sku || '-',
                    uom: i.uom?.name || '-',
                    system_qty: Number(i.current_stock ?? 0),
                    actual_qty: Number(i.current_stock ?? 0),
                })
            }
        })

        hasMoreItems.value = meta.current_page < meta.last_page
        if (hasMoreItems.value) {
            currentPage.value++
        }
    } catch (error) {
        console.error('Error loading items:', error)
    } finally {
        isLoadingItems.value = false
    }
}

const removeItem = index => {
    form.items.splice(index, 1)
}

const differenceColor = (actual, system) => {
    const diff = Number(actual || 0) - Number(system || 0)
    if (diff > 0) return 'text-emerald-600'
    if (diff < 0) return 'text-danger'
    return 'text-slate-400'
}

const formatDifference = (actual, system) => {
    const diff = Number(actual || 0) - Number(system || 0)
    const formatted = Math.abs(diff)
    if (diff > 0) return '+' + formatted
    if (diff < 0) return '-' + formatted
    return '0'
}

const executeProgressSave = () => {
    form.is_final = false
    form.put(route('inventory.opnames.update', props.opname.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => forceClose(),
    })
}

const confirmSubmit = type => {
    if (type === 'save') {
        modalStore.open({
            title: 'Mulai Sesi Stok Opname',
            message:
                'Sesi stok opname akan dibuat dengan status Sedang Berjalan. Kamu dapat mencatat dan melengkapi penghitungan fisik.',
            confirmText: 'Mulai Opname',
            confirmButtonClass: 'btn btn-main',
            onConfirm: () => executeSubmit(false),
        })
    } else {
        modalStore.open({
            title: 'Selesaikan Stok Opname',
            message:
                'Hasil penghitungan fisik akan difinalisasi. Jika supervisi aktif, dokumen akan diajukan ke supervisor. Lanjutkan?',
            confirmText: 'Ya, Selesaikan',
            confirmButtonClass: 'btn btn-main',
            onConfirm: () => executeSubmit(true),
        })
    }
}

const executeSubmit = (isFinal = true) => {
    form.is_final = isFinal
    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => forceClose(),
    }

    if (props.opname) {
        form.put(route('inventory.opnames.update', props.opname.id), options)
    } else {
        form.post(route('inventory.opnames.store'), options)
    }
}
</script>
