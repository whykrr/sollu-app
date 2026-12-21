<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Laporan Produk"
                description="Analisis performa penjualan produk, kuantitas terjual, dan kontribusi pendapatan"
            />
            <ReportHiddenBanner v-if="isHiddenFromMenu" />
        </template>

        <template v-if="showSummary" #widgets>
            <ProductWidgets :summary="summary" />
        </template>

        <template #filter>
            <ProductFilter :filters="filters" />
        </template>

        <Table
            :headers="headers"
            :data="products.data"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
        >
            <template #product_name="{ row }">
                <span class="font-medium text-xs text-neutral-900 whitespace-nowrap">{{
                    row.product_name
                }}</span>
            </template>
            <template #category_name="{ row }">
                <span class="text-xs text-neutral-600 whitespace-nowrap">{{
                    row.category_name || '-'
                }}</span>
            </template>
            <template #total_qty="{ row }">
                <span class="text-xs font-semibold text-neutral-800 whitespace-nowrap">{{
                    formatNumberID(row.total_qty)
                }}</span>
            </template>
            <template #total_sales="{ row }">
                <span class="text-xs font-bold text-neutral-900 whitespace-nowrap">{{
                    formatIDR(row.total_sales)
                }}</span>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="products.links"
                :from="products.from"
                :to="products.to"
                :total="products.total"
                :per-page="products.per_page"
            />
        </template>
    </MainPage>
</template>

<script setup>
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import ProductWidgets from './Components/ProductWidgets.vue'
import ProductFilter from './Components/ProductFilter.vue'
import ReportHiddenBanner from '../Components/ReportHiddenBanner.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'

defineProps({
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
    products: {
        type: Object,
        default: () => ({ data: [] }),
    },
})

const headers = [
    {
        label: 'Nama Produk',
        field: 'product_name',
        slot: 'product_name',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Kategori',
        field: 'category_name',
        slot: 'category_name',
        sortable: true,
        nowrap: true,
    },
    { label: 'Qty Terjual', field: 'total_qty', slot: 'total_qty', sortable: true, nowrap: true },
    {
        label: 'Total Penjualan',
        field: 'total_sales',
        slot: 'total_sales',
        sortable: true,
        nowrap: true,
    },
]
</script>
