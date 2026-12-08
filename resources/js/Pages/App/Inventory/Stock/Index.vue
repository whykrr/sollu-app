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
            <template #category_name="{ item }">
                {{ item.category_name || '-' }}
            </template>
            <template #minimum_stock="{ item }">
                {{ item.minimum_stock_formatted }}
                <span class="text-xs text-gray-500">{{ item.uom }}</span>
            </template>
            <template #current_stock="{ item }">
                <span
                    class="font-semibold"
                    :class="
                        item.current_stock <= 0
                            ? 'text-danger'
                            : item.is_low_stock
                              ? 'text-warning'
                              : ''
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
                    <template v-else>
                        <span v-if="item.current_stock <= 0" class="badge badge-danger">Habis</span>
                        <span v-else-if="item.is_low_stock" class="badge badge-warning"
                            >Menipis</span
                        >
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
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const showCostColumns = computed(
    () => props.canViewCost && can(enums.PermissionEnum?.INVENTORY_VIEW_COST)
)

const headers = computed(() => {
    const base = [
        { label: 'Item', field: 'item_name', sortable: true, nowrap: true },
        { label: 'Outlet', field: 'outlet_name', sortable: false, nowrap: true },
        {
            label: 'Kategori',
            field: 'category_name',
            slot: 'category_name',
            sortable: false,
        },
        {
            label: 'Min. Stok',
            field: 'minimum_stock',
            slot: 'minimum_stock',
            sortable: false,
        },
        {
            label: 'Stok',
            field: 'current_stock',
            slot: 'current_stock',
            sortable: true,
        },
    ]

    if (showCostColumns.value) {
        base.push(
            {
                label: 'Harga Beli Terakhir',
                field: 'last_purchase_cost',
                slot: 'last_purchase_cost',
                sortable: true,
                show: 'md',
            },
            {
                label: 'HPP',
                field: 'average_cost',
                slot: 'average_cost',
                sortable: true,
                show: 'lg',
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
    popUpStore.open({
        title: item.item_name,
        subTitle: item.category_name || item.outlet_name || '',
        size: 'xl',
        component: Detail,
        props: {
            item,
            canViewCost: showCostColumns.value,
        },
    })
}

const reactivateTracking = item => {
    modalStore.open({
        type: 'confirm',
        title: 'Aktifkan Pelacakan Stok?',
        message: `Apakah kamu yakin ingin mengaktifkan kembali pelacakan stok untuk "${item.item_name}"? Stok item ini akan dipantau secara otomatis di kasir dan inventaris.`,
        confirmText: 'Aktifkan',
        cancelText: 'Batal',
        onConfirm: () => {
            router.patch(
                route('inventories.items.toggle-tracking', item.id),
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
