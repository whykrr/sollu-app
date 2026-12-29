<template>
    <div v-if="session" class="space-y-3">
        <!-- Session Header + Progress Bar -->
        <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-2 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold text-slate-800 text-sm">
                        {{ session.opname_number }}
                    </span>
                    <span class="badge badge-purple text-[10px]">
                        {{ session.outlet?.name || '-' }}
                    </span>
                    <span
                        class="badge text-[10px]"
                        :class="session.auto_froze_outlet ? 'badge-warning' : 'badge-info'"
                    >
                        {{ session.auto_froze_outlet ? 'Stok Dibekukan' : 'Live Opname' }}
                    </span>
                    <span v-if="blindMasked" class="badge badge-gray text-[10px]">
                        Blind Count
                    </span>
                </div>

                <div class="font-semibold text-slate-700 tabular-nums">
                    Progres: {{ session.counted_items_count }} / {{ session.total_items_count }}
                    barang ({{ progressPercent }}%)
                </div>
            </div>

            <div class="h-1.5 w-full rounded-full bg-slate-200 overflow-hidden">
                <div
                    class="h-full bg-main transition-all duration-300"
                    :style="{ width: `${progressPercent}%` }"
                />
            </div>
        </div>

        <!-- Toolbar: Search, Filter Pills, Add Items, Excel -->
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
                <button
                    v-for="tab in filterTabs"
                    :key="tab.value"
                    type="button"
                    class="px-2.5 py-1 rounded-lg text-[11px] font-semibold border cursor-pointer transition-colors"
                    :class="
                        activeFilter === tab.value
                            ? 'border-main bg-main/10 text-main'
                            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                    "
                    @click="changeFilter(tab.value)"
                >
                    {{ tab.label }}
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <input
                    v-model="searchQuery"
                    type="text"
                    placeholder="Cari nama, SKU, barcode..."
                    class="form sm w-48 sm:w-56 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main"
                />

                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="showItemPicker = true"
                >
                    <FontAwesomeIcon :icon="faPlus" />
                    <span>Tambah</span>
                </button>

                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    title="Unduh template Excel lembar hitung"
                    @click="downloadTemplate"
                >
                    <FontAwesomeIcon :icon="faDownload" />
                    <span>Template</span>
                </button>

                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    :disabled="isImporting"
                    title="Impor hasil hitung dari Excel / CSV"
                    @click="triggerFileInput"
                >
                    <FontAwesomeIcon
                        :icon="isImporting ? faSpinner : faUpload"
                        :class="{ 'animate-spin': isImporting }"
                    />
                    <span>{{ isImporting ? 'Mengimpor...' : 'Impor Excel' }}</span>
                </button>
                <input
                    ref="fileInputRef"
                    type="file"
                    accept=".xlsx,.xls,.csv"
                    class="hidden"
                    @change="onExcelFileSelected"
                />
            </div>
        </div>

        <!-- Import Result Banner -->
        <div
            v-if="importSummary"
            class="rounded-lg border px-3 py-2 text-xs space-y-1"
            :class="
                importSummary.failed_rows?.length > 0
                    ? 'border-amber-200 bg-amber-50 text-amber-900'
                    : 'border-emerald-200 bg-emerald-50 text-emerald-900'
            "
        >
            <div class="flex items-center justify-between gap-2">
                <span class="font-bold">
                    Impor Excel: {{ importSummary.updated_count }} diperbarui,
                    {{ importSummary.skipped_count }} dilewati
                    <span v-if="importSummary.failed_rows?.length">
                        , {{ importSummary.failed_rows.length }} gagal
                    </span>
                </span>
                <button
                    type="button"
                    class="text-[11px] underline cursor-pointer"
                    @click="importSummary = null"
                >
                    Tutup
                </button>
            </div>
            <ul
                v-if="importSummary.failed_rows?.length"
                class="list-disc pl-4 text-[11px] space-y-0.5 max-h-24 overflow-auto"
            >
                <li v-for="(f, idx) in importSummary.failed_rows.slice(0, 20)" :key="idx">
                    Baris {{ f.row }} ({{ f.identifier }}): {{ f.reason }}
                </li>
            </ul>
        </div>

        <!-- Error Banner -->
        <div
            v-if="worksheetError"
            class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800"
        >
            {{ worksheetError }}
        </div>

        <!-- Dirty Changes Indicator -->
        <div
            v-if="dirtyCount > 0"
            class="rounded-lg border border-sky-200 bg-sky-50 px-3 py-1.5 text-[11px] text-sky-900 flex items-center justify-between"
        >
            <span>
                Ada <strong>{{ dirtyCount }}</strong> perubahan pada halaman ini yang belum
                disimpan.
            </span>
            <button
                type="button"
                class="btn btn-main btn-sm !h-[26px] !px-2.5 text-[11px] cursor-pointer"
                :disabled="isSaving"
                @click="saveDirtyChanges()"
            >
                {{ isSaving ? 'Menyimpan...' : 'Simpan Sekarang' }}
            </button>
        </div>

        <!-- Paginated Worksheet Table -->
        <div v-if="isLoading" class="py-10 text-center text-xs text-slate-500">
            <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-main text-base mb-2" />
            <div>Memuat lembar hitung...</div>
        </div>

        <DrawerTableContainer
            v-else
            aria-label="Lembar hitung stock opname"
            :active-row-context="activeRowContext"
        >
            <table
                class="w-full text-xs text-left border-collapse"
                :class="blindMasked ? 'min-w-[560px]' : 'min-w-[780px]'"
            >
                <thead
                    class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                >
                    <tr>
                        <th class="px-2.5 py-2 w-10 text-center">#</th>
                        <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                        <th v-if="!blindMasked" class="px-2.5 py-2 min-w-[105px] text-right">
                            Stok Sistem
                        </th>
                        <th class="px-2.5 py-2 min-w-[155px]">Stok Fisik</th>
                        <th v-if="!blindMasked" class="px-2.5 py-2 min-w-[105px] text-right">
                            Selisih
                        </th>
                        <th class="px-2.5 py-2 min-w-[105px]">Status Hitung</th>
                        <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                    <tr v-if="rows.length === 0">
                        <td
                            :colspan="blindMasked ? 5 : 7"
                            class="px-4 py-8 text-center text-slate-400"
                        >
                            Tidak ada barang pada filter ini.
                        </td>
                    </tr>
                    <tr
                        v-for="(row, index) in rows"
                        :key="row.inventory_item_id"
                        :data-nav-row="index"
                        class="align-top whitespace-nowrap"
                        :class="[
                            rowNavClass(index),
                            dirtyMap.has(row.inventory_item_id) ? 'bg-amber-50/40' : '',
                        ]"
                    >
                        <td class="px-2.5 py-2.5 text-center font-semibold text-slate-400">
                            {{ (meta.from || 1) + index }}
                        </td>
                        <td class="px-2.5 py-2 table-sticky-col">
                            <div
                                class="font-semibold text-slate-800 max-w-[220px] truncate"
                                :title="row.inventory_item?.name"
                            >
                                {{ row.inventory_item?.name || '-' }}
                            </div>
                            <div class="text-[11px] text-slate-400">
                                SKU: {{ row.inventory_item?.sku || '-' }} •
                                <span class="font-medium text-slate-600">
                                    {{ row.inventory_item?.uom?.name || '-' }}
                                </span>
                            </div>
                        </td>
                        <td
                            v-if="!blindMasked"
                            class="px-2.5 py-2.5 text-right font-semibold text-slate-700 tabular-nums"
                        >
                            {{ formatQty(row.system_qty) }}
                        </td>
                        <td class="px-2 py-2">
                            <NumberField
                                :id="'ws_actual_' + row.inventory_item_id"
                                :model-value="getInputValue(row)"
                                size="sm"
                                :select-on-focus="true"
                                placeholder="Belum dihitung"
                                min="0"
                                step="any"
                                @update:model-value="val => onActualChange(row, val)"
                            />
                        </td>
                        <td
                            v-if="!blindMasked"
                            class="px-2.5 py-2.5 text-right font-bold tabular-nums"
                            :class="differenceColor(getInputValue(row), row.system_qty)"
                        >
                            {{ formatDifference(getInputValue(row), row.system_qty) }}
                        </td>
                        <td class="px-2.5 py-2.5">
                            <span
                                v-if="dirtyMap.has(row.inventory_item_id)"
                                class="badge badge-warning text-[10px]"
                            >
                                Belum Disimpan
                            </span>
                            <span
                                v-else-if="row.actual_qty !== null && row.actual_qty !== undefined"
                                class="badge badge-success text-[10px]"
                            >
                                Terhitung
                            </span>
                            <span v-else class="badge badge-gray text-[10px]"> Belum </span>
                        </td>
                        <td class="px-2 py-2 text-center">
                            <button
                                type="button"
                                tabindex="-1"
                                class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                title="Hapus barang dari sesi"
                                @click="removeRow(row)"
                            >
                                <FontAwesomeIcon :icon="faTrash" />
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </DrawerTableContainer>

        <!-- Server Pagination Controls -->
        <div
            v-if="meta.last_page > 1"
            class="flex items-center justify-between text-xs text-slate-600 pt-1"
        >
            <div>
                Menampilkan {{ meta.from || 0 }}–{{ meta.to || 0 }} dari {{ meta.total || 0 }}
                barang
            </div>
            <div class="flex items-center gap-1.5">
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm !h-[28px] !px-2.5 cursor-pointer"
                    :disabled="meta.current_page <= 1 || isLoading"
                    @click="goToPage(meta.current_page - 1)"
                >
                    Sebelumnya
                </button>
                <span class="px-2 tabular-nums">
                    Hal {{ meta.current_page }} / {{ meta.last_page }}
                </span>
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm !h-[28px] !px-2.5 cursor-pointer"
                    :disabled="meta.current_page >= meta.last_page || isLoading"
                    @click="goToPage(meta.current_page + 1)"
                >
                    Berikutnya
                </button>
            </div>
        </div>

        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="session.outlet_id"
            :api-url="route('inventory.opnames.search-items')"
            :extra-params="blindMasked ? { hide_stock: 1 } : {}"
            :hide-stock="blindMasked"
            title="Tambah Barang ke Sesi Opname"
            @close="showItemPicker = false"
            @selected="onAddSelectedItems"
        />

        <LiveReconciliationModal
            :show="showPreviewModal"
            :preview="reconciliationPreview"
            :is-loading="loadingPreview"
            :submitting="isFinalizing"
            :allow-recount="true"
            :confirm-label="
                reconciliationPreview?.requires_supervision
                    ? 'Ya, Ajukan Persetujuan'
                    : 'Ya, Selesaikan & Posting'
            "
            @close="showPreviewModal = false"
            @recount="onRecountItem"
            @confirm="executeFinalize"
        />

        <Teleport v-if="isMounted" to="#popUpFooter">
            <div class="mr-auto flex items-center gap-1.5">
                <button
                    v-if="session.can_delete"
                    type="button"
                    class="btn btn-flat text-danger cursor-pointer"
                    :disabled="isSaving || isFinalizing"
                    @click="confirmDeleteSession"
                >
                    Batalkan Sesi
                </button>
                <button
                    type="button"
                    class="btn btn-outline-secondary cursor-pointer"
                    :disabled="isSaving || dirtyCount === 0"
                    @click="saveDirtyChanges()"
                >
                    {{ isSaving ? 'Menyimpan...' : `Simpan Progres${dirtyCount > 0 ? ` (${dirtyCount})` : ''}` }}
                </button>
            </div>

            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                :disabled="isSaving || isFinalizing"
                @click="popUpStore.close()"
            >
                Tutup
            </button>

            <button
                type="button"
                class="btn btn-main cursor-pointer"
                :disabled="isSaving || isFinalizing || session.total_items_count === 0"
                @click="openFinalizePreview"
            >
                Finalisasi &amp; Rekonsiliasi
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { debounce } from 'lodash'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faPlus,
    faTrash,
    faDownload,
    faUpload,
    faSpinner,
} from '@fortawesome/free-solid-svg-icons'
import { useStockOpname } from '@/Composable/useStockOpname'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'
import { useToastStore } from '@/store/toast'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'
import LiveReconciliationModal from './LiveReconciliationModal.vue'

const props = defineProps({
    opname: { type: Object, required: true },
})

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const toastStore = useToastStore()
const { formatQty, formatDifference, differenceColor, isBlindMasked, extractValidationMessage } =
    useStockOpname()

const isMounted = ref(false)
const session = ref({ ...props.opname })
const rows = ref([])
const meta = reactive({ current_page: 1, last_page: 1, per_page: 50, total: 0, from: 0, to: 0 })
const activeFilter = ref('all')
const searchQuery = ref('')
const isLoading = ref(false)
const isSaving = ref(false)
const isImporting = ref(false)
const isFinalizing = ref(false)
const worksheetError = ref('')
const importSummary = ref(null)
const showItemPicker = ref(false)
const fileInputRef = ref(null)

// Track only dirty edits on current session (delta-save)
const dirtyMap = ref(new Map())

const showPreviewModal = ref(false)
const loadingPreview = ref(false)
const reconciliationPreview = ref(null)

const blindMasked = computed(() => isBlindMasked(session.value))

const filterTabs = computed(() => {
    const tabs = [
        { value: 'all', label: 'Semua' },
        { value: 'uncounted', label: 'Belum Dihitung' },
        { value: 'counted', label: 'Sudah Dihitung' },
    ]
    if (!blindMasked.value) {
        tabs.push({ value: 'variance', label: 'Berselisih' })
    }
    return tabs
})

const progressPercent = computed(() => {
    const total = Number(session.value?.total_items_count ?? 0)
    if (total <= 0) return 0
    return Math.min(100, Math.round((Number(session.value?.counted_items_count ?? 0) / total) * 100))
})

const dirtyCount = computed(() => dirtyMap.value.size)

const { tableBodyRef, activeRowContext, rowNavClass } = useTableKeyboardNav({
    getRowContext: idx => {
        const row = rows.value[idx]
        if (!row) return null
        return {
            index: idx,
            title: row.inventory_item?.name || '-',
            subtitle: row.inventory_item?.sku || '',
        }
    },
})

const getInputValue = row => {
    if (dirtyMap.value.has(row.inventory_item_id)) {
        return dirtyMap.value.get(row.inventory_item_id)
    }
    return row.actual_qty === null || row.actual_qty === undefined ? '' : row.actual_qty
}

const onActualChange = (row, val) => {
    const next = new Map(dirtyMap.value)
    if (val === '' || val === null || val === undefined) {
        next.set(row.inventory_item_id, '')
    } else if (val === '-' || val === '.' || val === '-.') {
        return
    } else {
        const num = Number(val)
        if (!Number.isNaN(num) && num >= 0) {
            next.set(row.inventory_item_id, num)
        }
    }
    dirtyMap.value = next
}

const fetchItems = async (page = 1) => {
    isLoading.value = true
    worksheetError.value = ''
    try {
        const res = await axios.get(route('inventory.opnames.items.index', session.value.id), {
            params: {
                page,
                per_page: 50,
                filter: activeFilter.value,
                search: searchQuery.value || undefined,
            },
        })
        rows.value = res.data?.data || []
        Object.assign(meta, res.data?.meta || {})
        if (res.data?.opname) {
            session.value = { ...session.value, ...res.data.opname }
        }
    } catch (err) {
        worksheetError.value = extractValidationMessage(err, 'Gagal memuat lembar hitung.')
    } finally {
        isLoading.value = false
    }
}

const saveDirtyChanges = async ({ silent = false } = {}) => {
    if (dirtyMap.value.size === 0) return true
    isSaving.value = true
    worksheetError.value = ''

    const payloadItems = Array.from(dirtyMap.value.entries()).map(([id, val]) => ({
        inventory_item_id: id,
        actual_qty: val === '' ? null : Number(val),
    }))

    try {
        const res = await axios.patch(route('inventory.opnames.items.save', session.value.id), {
            expected_version: session.value.version,
            items: payloadItems,
        })
        dirtyMap.value = new Map()
        if (res.data?.data) {
            session.value = { ...session.value, ...res.data.data }
        }
        if (!silent) {
            toastStore.success(res.data?.message || 'Progres hitung tersimpan.')
        }
        await fetchItems(meta.current_page)
        return true
    } catch (err) {
        worksheetError.value = extractValidationMessage(err, 'Gagal menyimpan progres hitung.')
        return false
    } finally {
        isSaving.value = false
    }
}

const goToPage = async page => {
    if (dirtyMap.value.size > 0) {
        const ok = await saveDirtyChanges({ silent: true })
        if (!ok) return
    }
    fetchItems(page)
}

const changeFilter = async filterVal => {
    if (dirtyMap.value.size > 0) {
        const ok = await saveDirtyChanges({ silent: true })
        if (!ok) return
    }
    activeFilter.value = filterVal
    fetchItems(1)
}

const debouncedSearch = debounce(async () => {
    if (dirtyMap.value.size > 0) {
        await saveDirtyChanges({ silent: true })
    }
    fetchItems(1)
}, 350)

watch(searchQuery, () => debouncedSearch())

const onAddSelectedItems = async items => {
    if (!Array.isArray(items) || items.length === 0) return
    worksheetError.value = ''
    try {
        const res = await axios.post(route('inventory.opnames.items.add', session.value.id), {
            expected_version: session.value.version,
            inventory_item_ids: items.map(i => i.id),
        })
        if (res.data?.data) {
            session.value = { ...session.value, ...res.data.data }
        }
        toastStore.success(res.data?.message || 'Barang berhasil ditambahkan.')
        await fetchItems(meta.current_page)
    } catch (err) {
        worksheetError.value = extractValidationMessage(err, 'Gagal menambahkan barang.')
    }
}

const removeRow = row => {
    modalStore.confirm({
        title: 'Hapus Barang dari Sesi',
        message: `Hapus "${row.inventory_item?.name}" dari sesi opname ini?`,
        type: 'danger',
        confirmText: 'Ya, Hapus',
        onConfirm: async () => {
            try {
                const res = await axios.delete(
                    route('inventory.opnames.items.destroy', [
                        session.value.id,
                        row.inventory_item_id,
                    ]),
                    { data: { expected_version: session.value.version } }
                )
                const next = new Map(dirtyMap.value)
                next.delete(row.inventory_item_id)
                dirtyMap.value = next
                if (res.data?.data) {
                    session.value = { ...session.value, ...res.data.data }
                }
                await fetchItems(meta.current_page)
            } catch (err) {
                worksheetError.value = extractValidationMessage(err, 'Gagal menghapus barang.')
            }
        },
    })
}

const downloadTemplate = () => {
    window.open(route('inventory.opnames.export-template', session.value.id), '_blank')
}

const triggerFileInput = () => {
    fileInputRef.value?.click()
}

const onExcelFileSelected = async event => {
    const file = event.target.files?.[0]
    if (!file) return
    event.target.value = ''

    if (dirtyMap.value.size > 0) {
        const ok = await saveDirtyChanges({ silent: true })
        if (!ok) return
    }

    isImporting.value = true
    worksheetError.value = ''
    importSummary.value = null

    const formData = new FormData()
    formData.append('file', file)
    formData.append('expected_version', String(session.value.version || 1))

    try {
        const res = await axios.post(
            route('inventory.opnames.import-excel', session.value.id),
            formData,
            { headers: { 'Content-Type': 'multipart/form-data' } }
        )
        importSummary.value = res.data?.data || null
        if (res.data?.data) {
            session.value = {
                ...session.value,
                version: res.data.data.version,
                total_items_count: res.data.data.total_items_count,
                counted_items_count: res.data.data.counted_items_count,
            }
        }
        toastStore.success(res.data?.message || 'Impor Excel selesai.')
        await fetchItems(1)
    } catch (err) {
        worksheetError.value = extractValidationMessage(err, 'Gagal mengimpor file Excel.')
    } finally {
        isImporting.value = false
    }
}

const openFinalizePreview = async () => {
    if (dirtyMap.value.size > 0) {
        const ok = await saveDirtyChanges({ silent: true })
        if (!ok) return
    }

    showPreviewModal.value = true
    loadingPreview.value = true
    reconciliationPreview.value = null
    worksheetError.value = ''

    try {
        const res = await axios.get(
            route('inventory.opnames.reconciliation-preview', session.value.id)
        )
        reconciliationPreview.value = res.data?.data || null
    } catch (err) {
        showPreviewModal.value = false
        worksheetError.value = extractValidationMessage(
            err,
            'Gagal memuat pratinjau rekonsiliasi.'
        )
    } finally {
        loadingPreview.value = false
    }
}

const onRecountItem = item => {
    showPreviewModal.value = false
    activeFilter.value = 'all'
    searchQuery.value = item.sku || item.name || ''
}

const executeFinalize = async () => {
    isFinalizing.value = true
    worksheetError.value = ''
    try {
        const res = await axios.post(route('inventory.opnames.finalize', session.value.id), {
            expected_version: session.value.version,
        })
        showPreviewModal.value = false
        toastStore.success(res.data?.message || 'Stock opname berhasil difinalisasi.')
        router.reload({ only: ['opnames', 'activeSessions'] })
        popUpStore.close()
    } catch (err) {
        showPreviewModal.value = false
        worksheetError.value = extractValidationMessage(err, 'Gagal memfinalisasi opname.')
    } finally {
        isFinalizing.value = false
    }
}

const confirmDeleteSession = () => {
    modalStore.openModalDelete(route('inventory.opnames.destroy', session.value.id))
}

onMounted(() => {
    isMounted.value = true
    fetchItems(1)
})
</script>
