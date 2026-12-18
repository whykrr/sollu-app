<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Barang Inventori"
                description="Pantau daftar barang, posisi stok, dan batas minimum stok per outlet"
            />
        </template>

        <template #widgets>
            <StockWidgets :summary="summary" :can-view-cost="showCostColumns" />
        </template>

        <template #filter>
            <StockFilter :filters="filters" :categories="categories" />
        </template>

        <Table
            :headers="headers"
            :data="stocks.data"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="openDetail"
        >
            <template #sku="{ item }">
                <span
                    v-if="item.sku"
                    class="font-mono text-xs text-neutral-700 bg-neutral-100 px-1.5 py-0.5 rounded whitespace-nowrap"
                >
                    {{ item.sku }}
                </span>
                <span v-else class="text-xs text-neutral-400">-</span>
            </template>

            <template #item_name="{ item }">
                <div class="min-w-0 py-0.5 flex flex-wrap items-center gap-1.5">
                    <span
                        class="font-semibold text-neutral-900 leading-snug truncate max-w-[260px]"
                    >
                        {{ item.item_name }}
                    </span>
                    <span
                        v-if="item.item_type === 'raw_material'"
                        class="text-[10px] font-medium text-amber-700 bg-amber-50 border border-amber-200/70 px-1.5 py-px rounded whitespace-nowrap"
                    >
                        Bahan Baku
                    </span>
                </div>
            </template>

            <template #category_name="{ item }">
                <span class="text-neutral-700">{{ item.category_name || '-' }}</span>
            </template>

            <template #outlet_distribution="{ item }">
                <div class="flex flex-row items-center gap-1">
                    <span
                        class="inline-flex items-center px-2 py-0.5 rounded-md text-xs font-medium bg-neutral-100 text-neutral-700 border border-neutral-200/70 whitespace-nowrap"
                    >
                        {{ item.outlet_count || 0 }} Cabang
                    </span>
                    <span
                        v-if="item.out_of_stock_outlets_count > 0"
                        class="inline-flex items-center px-1.5 py-0.5 rounded-md text-[11px] font-semibold bg-rose-50 text-rose-700 border border-rose-200/70 whitespace-nowrap"
                    >
                        {{ item.out_of_stock_outlets_count }} Habis
                    </span>
                    <span
                        v-if="item.low_stock_outlets_count > 0"
                        class="inline-flex items-center px-1.5 py-0.5 rounded-md text-[11px] font-semibold bg-amber-50 text-amber-700 border border-amber-200/70 whitespace-nowrap"
                    >
                        {{ item.low_stock_outlets_count }} Menipis
                    </span>
                </div>
            </template>

            <template #minimum_stock="{ item }">
                <span class="text-neutral-700 whitespace-nowrap">
                    {{ item.minimum_stock_formatted }}
                    <span class="text-xs text-gray-500">{{ item.uom }}</span>
                </span>
            </template>

            <template #current_stock="{ item }">
                <span
                    class="font-semibold whitespace-nowrap"
                    :class="
                        item.current_stock <= 0 || item.out_of_stock_outlets_count > 0
                            ? 'text-danger'
                            : item.is_low_stock || item.low_stock_outlets_count > 0
                              ? 'text-warning'
                              : 'text-neutral-900'
                    "
                >
                    {{ item.current_stock_formatted }}
                    <span class="text-xs text-gray-500 font-normal">{{ item.uom }}</span>
                </span>
            </template>

            <template #last_purchase_cost="{ item }">
                <span
                    v-if="item.last_purchase_cost !== null && item.last_purchase_cost !== undefined"
                    class="font-medium text-slate-800 whitespace-nowrap"
                >
                    {{ formatCurrency(item.last_purchase_cost) }}
                    <span class="text-[11px] text-slate-400 font-normal">/{{ item.uom }}</span>
                </span>
                <span v-else class="text-slate-400">-</span>
            </template>

            <template #average_cost="{ item }">
                <span
                    v-if="Number(item.average_cost || 0) > 0"
                    class="font-medium text-slate-800 whitespace-nowrap"
                >
                    {{ formatCurrency(item.average_cost) }}
                    <span class="text-[11px] text-slate-400 font-normal">/{{ item.uom }}</span>
                </span>
                <span v-else class="text-slate-400">-</span>
            </template>

            <template #status="{ item }">
                <div class="flex items-center gap-1.5">
                    <button
                        v-if="item.is_active === false || item.track_inventory === false"
                        type="button"
                        class="btn btn-xs btn-outline-primary whitespace-nowrap cursor-pointer"
                        title="Klik untuk mengaktifkan kembali pelacakan stok barang ini"
                        @click.stop="reactivateTracking(item)"
                    >
                        Aktifkan Lacak Stok
                    </button>
                    <template v-else-if="isMultiOutletMode">
                        <span v-if="item.current_stock <= 0" class="badge badge-danger">Habis</span>
                        <span
                            v-else-if="item.out_of_stock_outlets_count > 0"
                            class="badge badge-danger"
                        >
                            Ada Habis
                        </span>
                        <span
                            v-else-if="item.low_stock_outlets_count > 0"
                            class="badge badge-warning"
                        >
                            Ada Menipis
                        </span>
                        <span v-else class="badge badge-success">Aman</span>
                    </template>
                    <template v-else>
                        <span v-if="item.current_stock <= 0" class="badge badge-danger">Habis</span>
                        <span v-else-if="item.is_low_stock" class="badge badge-warning">
                            Menipis
                        </span>
                        <span v-else class="badge badge-success">Aman</span>
                    </template>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="stocks.links"
                :from="stocks.from"
                :to="stocks.to"
                :total="stocks.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed } from 'vue'
import { router } from '@inertiajs/vue3'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import axios from 'axios'
import { useModalStore } from '@/store/notification'
import StockWidgets from './Components/StockWidgets.vue'
import StockFilter from './Components/StockFilter.vue'
import Detail from './Components/Detail.vue'

const { can } = useAuth()
const { enums } = useEnum()
const popUpStore = usePopUpStore()
const modalStore = useModalStore()

const props = defineProps({
    stocks: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    categories: {
        type: Array,
        default: () => [],
    },
    summary: {
        type: Object,
        default: () => ({}),
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
    isMultiOutletMode: {
        type: Boolean,
        default: false,
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const showCostColumns = computed(
    () => props.canViewCost && can(enums.value.PermissionEnum?.INVENTORY_VIEW_COST)
)

const headers = computed(() => {
    const base = [
        { label: 'SKU', field: 'sku', slot: 'sku', sortable: true, nowrap: true },
        { label: 'Nama Barang', field: 'item_name', slot: 'item_name', sortable: true },
        {
            label: 'Kategori',
            field: 'category_name',
            slot: 'category_name',
            sortable: false,
            nowrap: true,
            show: 'md',
        },
    ]

    if (props.isMultiOutletMode) {
        base.push(
            {
                label: 'Sebaran Lokasi',
                field: 'outlet_count',
                slot: 'outlet_distribution',
                sortable: false,
            },
            {
                label: 'Total Stok',
                field: 'current_stock',
                slot: 'current_stock',
                sortable: true,
                nowrap: true,
            }
        )
    } else {
        base.push(
            {
                label: 'Min. Stok',
                field: 'minimum_stock',
                slot: 'minimum_stock',
                sortable: false,
                show: 'sm',
            },
            {
                label: 'Stok',
                field: 'current_stock',
                slot: 'current_stock',
                sortable: true,
                nowrap: true,
            }
        )
    }

    if (showCostColumns.value) {
        base.push(
            {
                label: 'Harga Beli Terakhir',
                field: 'last_purchase_cost',
                slot: 'last_purchase_cost',
                sortable: true,
            },
            {
                label: 'HPP',
                field: 'average_cost',
                slot: 'average_cost',
                sortable: true,
            }
        )
    }

    base.push({ label: 'Status', field: 'status', slot: 'status', sortable: false })

    return base
})

const formatCurrency = value => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(value || 0)
}

const openDetail = item => {
    const itemId = item.inventory_item_id || item.id
    if (!itemId) return
    const subParts = []
    if (item.sku) subParts.push(`SKU: ${item.sku}`)
    if (item.category_name) subParts.push(item.category_name)
    if (item.outlet_name) subParts.push(item.outlet_name)

    popUpStore.open({
        title: item.item_name,
        subTitle: subParts.join(' • '),
        size: 'xl',
        component: Detail,
        requestKey: `stock:detail:${itemId}:${item.outlet_id || 'all'}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Stok',
        props: {
            item,
            canViewCost: showCostColumns.value,
        },
        loader: async ({ signal }) => {
            const params = {}
            if (item.outlet_id) {
                params.outlet_id = item.outlet_id
            }
            const response = await axios.get(route('inventories.items.show', itemId), {
                params,
                signal,
            })
            return {
                props: { initialPayload: response.data },
            }
        },
    })
}

const reactivateTracking = item => {
    const targetId = item.inventory_item_id || item.id

    modalStore.open({
        type: 'confirm',
        title: 'Aktifkan Pelacakan Stok?',
        message: `Apakah kamu yakin ingin mengaktifkan kembali pelacakan stok untuk "${item.item_name}"? Stok item ini akan dipantau secara otomatis di kasir dan inventaris.`,
        confirmText: 'Aktifkan',
        cancelText: 'Batal',
        onConfirm: () => {
            router.patch(
                route('inventories.items.toggle-tracking', targetId),
                { is_active: true },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        router.reload({ only: ['stocks', 'summary'] })
                    },
                }
            )
        },
    })
}
</script>
