<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Laporan Stok & Aset"
                description="Pergerakan mutasi stok barang persediaan, penyesuaian opname, dan valuasi aset"
            />
            <ReportHiddenBanner v-if="isHiddenFromMenu" />
        </template>

        <template v-if="showSummary" #widgets>
            <StockWidgets :summary="summary" :can-view-cost="showCostColumns" />
        </template>

        <template #filter>
            <StockFilter :filters="filters" />
        </template>

        <Table
            :headers="headers"
            :data="stocks.data"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
        >
            <template #item_name="{ row }">
                <div class="flex flex-col whitespace-nowrap">
                    <span class="font-medium text-xs text-neutral-900">{{ row.item_name }}</span>
                    <span v-if="row.sku" class="text-[11px] text-neutral-500 font-mono">{{
                        row.sku
                    }}</span>
                </div>
            </template>
            <template #item_type="{ row }">
                <span class="text-xs text-neutral-600 capitalize whitespace-nowrap">{{
                    row.item_type === 'raw_material'
                        ? 'Bahan Baku'
                        : row.item_type === 'variant_sku'
                          ? 'Produk'
                          : row.item_type || '-'
                }}</span>
            </template>
            <template #starting_stock="{ row }">
                <span class="text-xs text-neutral-600 whitespace-nowrap">{{
                    formatNumberID(row.starting_stock)
                }}</span>
            </template>
            <template #stock_in="{ row }">
                <span class="text-xs text-emerald-600 font-medium whitespace-nowrap"
                    >+{{ formatNumberID(row.stock_in) }}</span
                >
            </template>
            <template #stock_out="{ row }">
                <span class="text-xs text-rose-600 font-medium whitespace-nowrap"
                    >-{{ formatNumberID(row.stock_out) }}</span
                >
            </template>
            <template #closing_stock="{ row }">
                <span class="text-xs font-bold text-neutral-900 whitespace-nowrap">{{
                    formatNumberID(row.closing_stock)
                }}</span>
            </template>
            <template #closing_asset_value="{ row }">
                <span class="text-xs font-bold text-neutral-900 whitespace-nowrap">{{
                    formatIDR(row.closing_asset_value || 0)
                }}</span>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="stocks.links"
                :from="stocks.from"
                :to="stocks.to"
                :total="stocks.total"
                :per-page="stocks.per_page"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed } from 'vue'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import StockWidgets from './Components/StockWidgets.vue'
import StockFilter from './Components/StockFilter.vue'
import ReportHiddenBanner from '../Components/ReportHiddenBanner.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'

const { can } = useAuth()
const { enums } = useEnum()

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
    summary: {
        type: Object,
        default: () => ({}),
    },
    showSummary: {
        type: Boolean,
        default: true,
    },
    isHiddenFromMenu: {
        type: Boolean,
        default: false,
    },
    stocks: {
        type: Object,
        default: () => ({ data: [] }),
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
})

const showCostColumns = computed(
    () => props.canViewCost && can(enums.PermissionEnum?.INVENTORY_VIEW_COST)
)

const headers = computed(() => {
    const cols = [
        { label: 'Item / SKU', field: 'item_name', slot: 'item_name', sortable: true, nowrap: true },
        { label: 'Tipe', field: 'item_type', slot: 'item_type', sortable: true, nowrap: true },
        {
            label: 'Stok Awal',
            field: 'starting_stock',
            slot: 'starting_stock',
            sortable: true,
            nowrap: true,
        },
        { label: 'Masuk', field: 'stock_in', slot: 'stock_in', sortable: true, nowrap: true },
        { label: 'Keluar', field: 'stock_out', slot: 'stock_out', sortable: true, nowrap: true },
        {
            label: 'Stok Akhir',
            field: 'closing_stock',
            slot: 'closing_stock',
            sortable: true,
            nowrap: true,
        },
    ]

    if (showCostColumns.value) {
        cols.push({
            label: 'Nilai Aset',
            field: 'closing_asset_value',
            slot: 'closing_asset_value',
            sortable: true,
            nowrap: true,
        })
    }

    return cols
})
</script>
