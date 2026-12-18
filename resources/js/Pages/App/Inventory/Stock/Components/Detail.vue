<template>
    <div class="space-y-2.5 sm:space-y-3">
        <!-- Skeleton Loading -->
        <div
            v-if="loading"
            class="p-3 border border-neutral-200 rounded-xl bg-white animate-pulse space-y-2.5"
        >
            <div class="flex flex-wrap gap-2">
                <div class="h-4 bg-neutral-200 rounded w-24"></div>
                <div class="h-4 bg-neutral-200 rounded w-20"></div>
                <div class="h-4 bg-neutral-200 rounded w-16"></div>
            </div>
            <div class="flex items-center justify-between gap-3 pt-2 border-t border-neutral-100">
                <div class="space-y-1.5">
                    <div class="h-3 bg-neutral-200 rounded w-24"></div>
                    <div class="h-7 bg-neutral-200 rounded w-32"></div>
                </div>
                <div class="h-9 bg-neutral-200 rounded-lg w-32"></div>
            </div>
            <div v-if="effectiveCanViewCost" class="grid grid-cols-3 gap-2 pt-2">
                <div class="h-12 bg-neutral-200 rounded-lg"></div>
                <div class="h-12 bg-neutral-200 rounded-lg"></div>
                <div class="h-12 bg-neutral-200 rounded-lg"></div>
            </div>
        </div>

        <template v-else-if="headerData">
            <!-- Compact Header Info Strip -->
            <div class="p-2.5 sm:p-3.5 rounded-xl border border-neutral-200 bg-white space-y-2.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div
                        class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] sm:text-xs text-neutral-600"
                    >
                        <span
                            class="inline-flex items-center gap-1 font-mono font-semibold text-neutral-800 bg-neutral-100 px-1.5 py-0.5 rounded"
                        >
                            <span class="text-neutral-400 font-sans font-normal">SKU</span>
                            {{ headerData.sku || '-' }}
                        </span>
                        <span
                            v-if="headerData.barcode"
                            class="inline-flex items-center gap-1 font-mono text-neutral-700 bg-neutral-50 border border-neutral-200/80 px-1.5 py-0.5 rounded"
                        >
                            <span class="text-neutral-400 font-sans">Barcode</span>
                            {{ headerData.barcode }}
                        </span>
                        <span class="text-neutral-300 hidden sm:inline">•</span>
                        <span>
                            <span class="text-neutral-400">Kategori:</span>
                            <span class="font-medium text-neutral-800 ml-0.5">
                                {{ categoryLabel }}
                            </span>
                        </span>
                        <span class="text-neutral-300">•</span>
                        <span class="font-medium text-neutral-700">
                            {{
                                headerData.item_type === 'raw_material' ? 'Bahan Baku' : 'Produk'
                            }}
                        </span>
                    </div>

                    <div class="flex items-center gap-1.5">
                        <span
                            v-if="outletsData.length > 1"
                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-semibold bg-slate-100 text-slate-700 border border-slate-200/80 whitespace-nowrap"
                        >
                            Total {{ outletsData.length }} Cabang:
                            <span class="text-neutral-900">{{ totalStockFormatted }} {{ uomLabel }}</span>
                        </span>
                        <button
                            v-if="isTrackingInactive"
                            type="button"
                            class="btn btn-xs btn-outline-primary whitespace-nowrap cursor-pointer"
                            @click="reactivateTracking"
                        >
                            <FontAwesomeIcon :icon="faCheck" class="mr-1 text-[10px]" />
                            Aktifkan Lacak Stok
                        </button>
                    </div>
                </div>

                <!-- Per-Outlet Tabs (when user has access to > 1 outlet) -->
                <div
                    v-if="outletsData.length > 1"
                    class="flex items-center gap-1.5 overflow-x-auto no-scrollbar pt-2 border-t border-neutral-100"
                    role="tablist"
                    aria-label="Cabang Outlet"
                >
                    <button
                        v-for="outletBalance in outletsData"
                        :key="outletBalance.outlet_id"
                        type="button"
                        role="tab"
                        :aria-selected="outletBalance.outlet_id === activeOutletId"
                        class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-medium border transition-colors cursor-pointer whitespace-nowrap"
                        :class="
                            outletBalance.outlet_id === activeOutletId
                                ? 'bg-main text-white border-main'
                                : 'bg-neutral-50/80 text-neutral-700 border-neutral-200/80 hover:bg-neutral-100'
                        "
                        @click="selectOutletTab(outletBalance.outlet_id)"
                    >
                        <FontAwesomeIcon
                            :icon="faStore"
                            class="text-[10px]"
                            :class="
                                outletBalance.outlet_id === activeOutletId
                                    ? 'text-white/80'
                                    : 'text-neutral-400'
                            "
                        />
                        <span>{{ outletBalance.outlet_name }}</span>
                        <span
                            class="px-1.5 py-px rounded text-[11px] font-semibold"
                            :class="getTabStockBadgeClass(outletBalance)"
                        >
                            {{ outletBalance.current_stock_formatted }}
                        </span>
                    </button>
                </div>

                <!-- Active Outlet Balance & Actions (Mobile-Compact) -->
                <div
                    v-if="activeBalance"
                    class="pt-2 border-t border-neutral-100 space-y-2"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 text-[11px] text-neutral-500">
                                <span class="font-medium text-neutral-700 truncate">
                                    {{ activeBalance.outlet_name }}
                                </span>
                                <span class="badge text-[10px] py-0 px-1.5" :class="statusBadge.class">
                                    {{ statusBadge.label }}
                                </span>
                            </div>
                            <div class="flex items-baseline gap-1 mt-0.5">
                                <span
                                    class="text-xl sm:text-2xl font-bold leading-none tracking-tight"
                                    :class="
                                        activeBalance.is_out_of_stock
                                            ? 'text-danger'
                                            : activeBalance.is_low_stock
                                              ? 'text-amber-600'
                                              : 'text-neutral-900'
                                    "
                                >
                                    {{ activeBalance.current_stock_formatted }}
                                </span>
                                <span class="text-xs font-medium text-neutral-500">
                                    {{ headerData.uom?.name || headerData.uom?.code || uomLabel }}
                                </span>
                            </div>
                        </div>

                        <!-- Compact Action Controls -->
                        <div class="flex items-center gap-1.5 shrink-0">
                            <button
                                type="button"
                                class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-neutral-200 bg-neutral-50 hover:bg-neutral-100 active:scale-[0.99] transition text-xs cursor-pointer min-h-[34px]"
                                title="Tekan untuk ubah batas minimum stok"
                                @click="openMinimumStockModal"
                            >
                                <span class="text-neutral-500">Min:</span>
                                <span class="font-bold text-neutral-900">
                                    {{ activeBalance.minimum_stock_formatted }}
                                </span>
                                <span
                                    class="inline-flex items-center gap-1 text-[11px] font-medium text-main bg-main/10 px-1.5 py-0.5 rounded"
                                >
                                    <FontAwesomeIcon :icon="faPencil" class="text-[9px]" />
                                    <span>Ubah</span>
                                </span>
                            </button>

                            <button
                                v-if="hasAnyMovements"
                                type="button"
                                class="btn btn-sm btn-outline-secondary text-xs min-h-[34px] px-2.5 cursor-pointer"
                                title="Ekspor PDF Riwayat Cabang Ini"
                                @click="exportPdf"
                            >
                                <FontAwesomeIcon
                                    :icon="faFilePdf"
                                    class="text-danger text-xs sm:mr-1"
                                />
                                <span class="hidden sm:inline">PDF</span>
                            </button>
                        </div>
                    </div>

                    <!-- Strip Informasi Valuasi & Biaya (Khusus Izin inventory.view_cost) -->
                    <div
                        v-if="effectiveCanViewCost"
                        class="grid grid-cols-3 gap-1.5 sm:gap-2 pt-2 border-t border-neutral-100"
                    >
                        <div
                            class="p-1.5 sm:p-2 rounded-lg border border-neutral-200/80 bg-neutral-50/70 min-w-0"
                        >
                            <div class="text-[10px] font-medium text-neutral-400 truncate">
                                Beli Terakhir
                            </div>
                            <div class="font-bold text-[11px] sm:text-xs text-neutral-900 mt-0.5 truncate">
                                <template
                                    v-if="
                                        activeBalance.last_purchase_cost !== null &&
                                        activeBalance.last_purchase_cost !== undefined
                                    "
                                >
                                    {{ formatCurrency(activeBalance.last_purchase_cost) }}
                                    <span class="hidden sm:inline font-normal text-neutral-500">
                                        /{{ uomLabel }}
                                    </span>
                                </template>
                                <span v-else class="font-normal text-neutral-400">-</span>
                            </div>
                            <div
                                v-if="activeBalance.last_purchased_at"
                                class="hidden sm:block text-[10px] text-neutral-400 mt-0.5 truncate"
                            >
                                {{ formatDateID(activeBalance.last_purchased_at) }}
                            </div>
                        </div>

                        <div
                            class="p-1.5 sm:p-2 rounded-lg border border-neutral-200/80 bg-neutral-50/70 min-w-0"
                        >
                            <div class="text-[10px] font-medium text-neutral-400 truncate">
                                HPP Rata-rata
                            </div>
                            <div class="font-bold text-[11px] sm:text-xs text-neutral-900 mt-0.5 truncate">
                                <template v-if="Number(activeBalance.average_cost || 0) > 0">
                                    {{ formatCurrency(activeBalance.average_cost) }}
                                    <span class="hidden sm:inline font-normal text-neutral-500">
                                        /{{ uomLabel }}
                                    </span>
                                </template>
                                <span v-else class="font-normal text-neutral-400">-</span>
                            </div>
                        </div>

                        <div
                            class="p-1.5 sm:p-2 rounded-lg border border-neutral-200/80 bg-neutral-50/70 min-w-0"
                        >
                            <div class="text-[10px] font-medium text-neutral-400 truncate">
                                Nilai Stok
                            </div>
                            <div class="font-bold text-[11px] sm:text-xs text-emerald-700 mt-0.5 truncate">
                                {{ formatCurrency(activeBalance.total_value || 0) }}
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-else
                    class="pt-2 border-t border-neutral-100 text-xs text-neutral-500"
                >
                    Belum ada saldo stok aktif pada outlet yang dapat diakses.
                </div>
            </div>

            <!-- Riwayat Mutasi Stok Cabang Aktif -->
            <div class="space-y-2">
                <div class="flex items-center justify-between px-0.5">
                    <div class="flex items-center gap-1.5 text-xs font-semibold text-neutral-700">
                        <FontAwesomeIcon :icon="faHistory" class="text-neutral-400" />
                        <span>Riwayat Mutasi</span>
                        <span v-if="activeBalance" class="text-neutral-400 font-normal">
                            • {{ activeBalance.outlet_name }}
                        </span>
                    </div>
                    <span
                        v-if="movementsData?.total > 0"
                        class="text-[11px] font-medium text-neutral-500"
                    >
                        {{ movementsData.total }} catatan
                    </span>
                </div>

                <MovementTab
                    :movements="movementsData"
                    :loading="movementsLoading"
                    :can-view-cost="effectiveCanViewCost"
                    :uom="uomLabel"
                    @page-change="handlePageChange"
                />
            </div>
        </template>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, markRaw } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faHistory,
    faPencil,
    faFilePdf,
    faCheck,
    faStore,
} from '@fortawesome/free-solid-svg-icons'
import { formatDateID } from '@/Composable/date'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useModalStore } from '@/store/notification'
import MinimumStockFormModal from './Modals/MinimumStockFormModal.vue'
import MovementTab from '../Tabs/MovementTab.vue'

const { can } = useAuth()
const { enums } = useEnum()
const modalStore = useModalStore()

const props = defineProps({
    item: {
        type: Object,
        default: () => ({}),
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
    initialPayload: {
        type: Object,
        default: null,
    },
})

const loading = ref(false)
const movementsLoading = ref(false)
const headerData = ref(props.initialPayload?.item || null)
const outletsData = ref(props.initialPayload?.outlets || [])
const activeOutletId = ref(props.initialPayload?.active_outlet_id || null)
const totalStockFormatted = ref(props.initialPayload?.total_stock_formatted || '0')
const movementsData = ref(
    props.initialPayload?.movements || {
        data: [],
        current_page: 1,
        last_page: 1,
        per_page: 15,
        total: 0,
        from: null,
        to: null,
    }
)
const serverCanViewCost = ref(
    typeof props.initialPayload?.can_view_cost === 'boolean'
        ? props.initialPayload.can_view_cost
        : null
)

const itemId = computed(() => props.item?.inventory_item_id || props.item?.id)

const effectiveCanViewCost = computed(() =>
    serverCanViewCost.value !== null
        ? serverCanViewCost.value
        : props.canViewCost && can(enums.value.PermissionEnum?.INVENTORY_VIEW_COST)
)

const uomLabel = computed(
    () =>
        headerData.value?.uom?.code ||
        headerData.value?.uom?.name ||
        props.item?.uom ||
        'unit'
)

const categoryLabel = computed(
    () =>
        headerData.value?.category_name ||
        headerData.value?.product?.category?.name ||
        props.item?.category_name ||
        '-'
)

const isTrackingInactive = computed(
    () =>
        headerData.value?.is_active === false ||
        headerData.value?.track_inventory === false ||
        props.item?.is_active === false ||
        props.item?.track_inventory === false
)

const activeBalance = computed(() => {
    if (!outletsData.value.length) return null
    return (
        outletsData.value.find(o => o.outlet_id === activeOutletId.value) ||
        outletsData.value[0]
    )
})

const hasAnyMovements = computed(() => (movementsData.value?.total ?? 0) > 0)

const statusBadge = computed(() => {
    if (!activeBalance.value) return { label: '-', class: 'badge-gray' }
    if (activeBalance.value.is_out_of_stock) {
        return { label: 'Habis', class: 'badge-danger' }
    }
    if (activeBalance.value.is_low_stock) {
        return { label: 'Menipis', class: 'badge-warning' }
    }
    return { label: 'Aman', class: 'badge-success' }
})

const getTabStockBadgeClass = outletBalance => {
    const isActive = outletBalance.outlet_id === activeOutletId.value
    if (isActive) {
        return 'bg-white/20 text-white'
    }
    if (outletBalance.is_out_of_stock) {
        return 'bg-rose-100 text-rose-700'
    }
    if (outletBalance.is_low_stock) {
        return 'bg-amber-100 text-amber-700'
    }
    return 'bg-emerald-100 text-emerald-700'
}

const formatCurrency = value => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(value || 0)
}

onMounted(() => {
    if (itemId.value && !props.initialPayload) {
        fetchHeaderData(props.item?.outlet_id || null)
    }
})

const fetchHeaderData = async (preferredOutletId = null) => {
    loading.value = true
    try {
        const params = {}
        if (preferredOutletId) {
            params.outlet_id = preferredOutletId
        }
        const response = await axios.get(route('inventories.items.show', itemId.value), {
            params,
        })
        headerData.value = response.data.item
        outletsData.value = response.data.outlets || []
        activeOutletId.value = response.data.active_outlet_id
        totalStockFormatted.value = response.data.total_stock_formatted || '0'
        movementsData.value = response.data.movements || {
            data: [],
            current_page: 1,
            last_page: 1,
            per_page: 15,
            total: 0,
            from: null,
            to: null,
        }
        if (typeof response.data?.can_view_cost === 'boolean') {
            serverCanViewCost.value = response.data.can_view_cost
        }
    } catch (error) {
        console.error('Failed to load header data', error)
    } finally {
        loading.value = false
    }
}

const fetchMovements = async (outletId, page = 1) => {
    if (!itemId.value || !outletId) return
    movementsLoading.value = true
    try {
        const response = await axios.get(route('inventories.items.movements', itemId.value), {
            params: {
                outlet_id: outletId,
                page,
                per_page: 15,
            },
        })
        movementsData.value = response.data
    } catch (error) {
        console.error('Failed to load movements', error)
    } finally {
        movementsLoading.value = false
    }
}

const selectOutletTab = outletId => {
    if (outletId === activeOutletId.value) return
    activeOutletId.value = outletId
    fetchMovements(outletId, 1)
}

const handlePageChange = page => {
    if (!activeOutletId.value) return
    fetchMovements(activeOutletId.value, page)
}

const openMinimumStockModal = () => {
    if (!activeBalance.value) return
    const targetOutletId = activeBalance.value.outlet_id

    modalStore.open({
        title: `Minimum Stok • ${activeBalance.value.outlet_name}`,
        component: markRaw(MinimumStockFormModal),
        props: {
            stockId: activeBalance.value.balance_id,
            initialMinimumStock: activeBalance.value.minimum_stock ?? 0,
            uom: headerData.value?.uom?.name || headerData.value?.uom?.code || uomLabel.value,
        },
        showFooter: false,
        onConfirm: () => {
            fetchHeaderData(targetOutletId)
            router.reload({
                only: ['stocks', 'summary'],
                preserveScroll: true,
                preserveState: true,
            })
        },
    })
}

const exportPdf = () => {
    if (!activeBalance.value) return
    window.open(route('inventories.items.export.pdf', activeBalance.value.balance_id), '_blank')
}

const reactivateTracking = () => {
    modalStore.open({
        type: 'confirm',
        title: 'Aktifkan Pelacakan Stok?',
        message:
            'Apakah kamu yakin ingin mengaktifkan kembali pelacakan stok untuk barang ini? Stok item ini akan dipantau secara otomatis di kasir dan inventaris.',
        confirmText: 'Aktifkan',
        cancelText: 'Batal',
        onConfirm: async () => {
            try {
                await axios.patch(route('inventories.items.toggle-tracking', itemId.value), {
                    is_active: true,
                })
                await fetchHeaderData(activeOutletId.value)
                router.reload({
                    only: ['stocks', 'summary'],
                    preserveScroll: true,
                    preserveState: true,
                })
            } catch (err) {
                console.error(err)
            }
        },
    })
}
</script>
