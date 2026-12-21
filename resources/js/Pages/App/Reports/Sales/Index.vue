<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Laporan Penjualan"
                description="Ringkasan transaksi penjualan harian, diskon, pajak, dan rincian metode pembayaran"
            />
            <ReportHiddenBanner v-if="isHiddenFromMenu" />
        </template>

        <template v-if="showSummary" #widgets>
            <SalesWidgets :summary="summary" />
        </template>

        <template #filter>
            <SalesFilter v-model:tab="activeTab" :filters="filters" />
        </template>

        <!-- Daily Sales Table -->
        <Table
            v-if="activeTab === 'daily'"
            :headers="headers"
            :data="dailySales.data || []"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
        >
            <template #gross_sales="{ row }">
                <span class="text-xs text-neutral-700 whitespace-nowrap">{{
                    formatIDR(row.gross_sales)
                }}</span>
            </template>
            <template #total_discount="{ row }">
                <span class="text-xs text-danger font-medium whitespace-nowrap">{{
                    formatIDR(row.total_discount)
                }}</span>
            </template>
            <template #total_tax="{ row }">
                <span class="text-xs text-neutral-600 whitespace-nowrap">{{
                    formatIDR(row.total_tax)
                }}</span>
            </template>
            <template #net_sales="{ row }">
                <span class="text-xs font-bold text-neutral-900 whitespace-nowrap">{{
                    formatIDR(row.net_sales)
                }}</span>
            </template>
            <template #transaction_count="{ row }">
                <span class="text-xs text-neutral-600 whitespace-nowrap"
                    >{{ formatNumberID(row.transaction_count) }} Trx</span
                >
            </template>
        </Table>

        <!-- Payment Methods Table -->
        <Table
            v-else
            :headers="paymentHeaders"
            :data="paymentMethods.data || []"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
        >
            <template #total_transactions="{ row }">
                <span class="text-xs text-neutral-600 whitespace-nowrap"
                    >{{ formatNumberID(row.total_transactions) }} Trx</span
                >
            </template>
            <template #total_revenue="{ row }">
                <span class="text-xs font-bold text-neutral-900 whitespace-nowrap">{{
                    formatIDR(row.total_revenue)
                }}</span>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="activePagination.links"
                :from="activePagination.from"
                :to="activePagination.to"
                :total="activePagination.total"
                :per-page="activePagination.per_page"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import SalesWidgets from './Components/SalesWidgets.vue'
import SalesFilter from './Components/SalesFilter.vue'
import ReportHiddenBanner from '../Components/ReportHiddenBanner.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'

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
    dailySales: {
        type: Object,
        default: () => ({ data: [] }),
    },
    paymentMethods: {
        type: Object,
        default: () => ({ data: [] }),
    },
})

const activeTab = ref(props.filters?.tab || 'daily')

watch(
    () => props.filters?.tab,
    newTab => {
        activeTab.value = newTab || 'daily'
    }
)

const activePagination = computed(() =>
    activeTab.value === 'payment' ? props.paymentMethods : props.dailySales
)

const headers = [
    { label: 'Tanggal', field: 'date', sortable: true, nowrap: true },
    {
        label: 'Gross Omset',
        field: 'gross_sales',
        slot: 'gross_sales',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Diskon',
        field: 'total_discount',
        slot: 'total_discount',
        sortable: true,
        nowrap: true,
    },
    { label: 'Pajak', field: 'total_tax', slot: 'total_tax', sortable: true, nowrap: true },
    { label: 'Net Omset', field: 'net_sales', slot: 'net_sales', sortable: true, nowrap: true },
    {
        label: 'Transaksi',
        field: 'transaction_count',
        slot: 'transaction_count',
        sortable: true,
        nowrap: true,
    },
]

const paymentHeaders = [
    { label: 'Metode', field: 'payment_name', sortable: true, nowrap: true },
    {
        label: 'Transaksi',
        field: 'total_transactions',
        slot: 'total_transactions',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Total',
        field: 'total_revenue',
        slot: 'total_revenue',
        sortable: true,
        nowrap: true,
    },
]
</script>
