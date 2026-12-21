<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Laporan Laba Rugi"
                description="Analisis profitabilitas Multi-Step (Pendapatan, HPP, Laba Kotor, Beban Operasional, hingga Laba Bersih)"
            />
            <ReportHiddenBanner v-if="isHiddenFromMenu" />
        </template>

        <template v-if="showSummary" #widgets>
            <ProfitLossWidgets :summary="summary" />
        </template>

        <template #filter>
            <ProfitLossFilter v-model:tab="activeTab" :filters="filters" />
        </template>

        <!-- Tab 1: Multi-Step P&L Statement -->
        <ProfitLossStatement
            v-if="activeTab === 'statement'"
            :statement="statement"
            :period-info="periodInfo"
            :include-cash-flow="Boolean(filters.include_cash_flow)"
        />

        <!-- Tab 2: Daily P&L Trend -->
        <Table
            v-else-if="activeTab === 'daily'"
            :headers="dailyHeaders"
            :data="dailyBreakdown.data || []"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
        >
            <template #net_sales="{ row }">
                <span class="text-xs text-neutral-700 tabular-nums whitespace-nowrap">{{
                    formatIDR(row.net_sales)
                }}</span>
            </template>
            <template #total_operating_revenue="{ row }">
                <span class="text-xs font-medium text-neutral-900 tabular-nums whitespace-nowrap">{{
                    formatIDR(row.total_operating_revenue)
                }}</span>
            </template>
            <template #cogs_amount="{ row }">
                <span class="text-xs text-danger tabular-nums whitespace-nowrap">{{
                    formatIDR(row.cogs_amount)
                }}</span>
            </template>
            <template #gross_profit="{ row }">
                <span
                    class="text-xs font-semibold tabular-nums whitespace-nowrap"
                    :class="Number(row.gross_profit) >= 0 ? 'text-neutral-900' : 'text-danger'"
                >
                    {{ formatIDR(row.gross_profit) }}
                </span>
            </template>
            <template #operating_expenses="{ row }">
                <span class="text-xs text-danger tabular-nums whitespace-nowrap">{{
                    formatIDR(row.operating_expenses)
                }}</span>
            </template>
            <template #net_profit="{ row }">
                <span
                    class="text-xs font-bold tabular-nums whitespace-nowrap"
                    :class="Number(row.net_profit) >= 0 ? 'text-emerald-700' : 'text-danger'"
                >
                    {{ formatIDR(row.net_profit) }}
                </span>
            </template>
            <template #net_profit_margin_pct="{ row }">
                <span
                    class="badge text-[11px] tabular-nums whitespace-nowrap"
                    :class="
                        Number(row.net_profit_margin_pct) >= 0 ? 'badge-success' : 'badge-danger'
                    "
                >
                    {{ formatNumber(row.net_profit_margin_pct, { maxDecimals: 1 }) }}%
                </span>
            </template>
        </Table>

        <!-- Tab 3: Category Profitability -->
        <Table
            v-else
            :headers="categoryHeaders"
            :data="categoryBreakdown.data || []"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
        >
            <template #total_qty="{ row }">
                <span class="text-xs text-neutral-700 tabular-nums whitespace-nowrap">{{
                    formatNumberID(row.total_qty)
                }}</span>
            </template>
            <template #total_sales="{ row }">
                <span class="text-xs font-medium text-neutral-900 tabular-nums whitespace-nowrap">{{
                    formatIDR(row.total_sales)
                }}</span>
            </template>
            <template #total_cogs="{ row }">
                <span class="text-xs text-danger tabular-nums whitespace-nowrap">{{
                    formatIDR(row.total_cogs)
                }}</span>
            </template>
            <template #gross_profit="{ row }">
                <span
                    class="text-xs font-bold tabular-nums whitespace-nowrap"
                    :class="Number(row.gross_profit) >= 0 ? 'text-emerald-700' : 'text-danger'"
                >
                    {{ formatIDR(row.gross_profit) }}
                </span>
            </template>
            <template #gross_profit_margin_pct="{ row }">
                <span
                    class="badge text-[11px] tabular-nums whitespace-nowrap"
                    :class="
                        Number(row.gross_profit_margin_pct) >= 0 ? 'badge-success' : 'badge-danger'
                    "
                >
                    {{ formatNumber(row.gross_profit_margin_pct, { maxDecimals: 1 }) }}%
                </span>
            </template>
        </Table>

        <template v-if="activeTab !== 'statement'" #footer>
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
import ProfitLossWidgets from './Components/ProfitLossWidgets.vue'
import ProfitLossFilter from './Components/ProfitLossFilter.vue'
import ProfitLossStatement from './Components/ProfitLossStatement.vue'
import ReportHiddenBanner from '../Components/ReportHiddenBanner.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumber, formatNumberID } from '@/Composable/useNumberFormat'

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
    periodInfo: {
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
    statement: {
        type: Array,
        default: () => [],
    },
    dailyBreakdown: {
        type: Object,
        default: () => ({ data: [] }),
    },
    categoryBreakdown: {
        type: Object,
        default: () => ({ data: [] }),
    },
})

const activeTab = ref(props.filters?.tab || 'statement')

watch(
    () => props.filters?.tab,
    newTab => {
        activeTab.value = newTab || 'statement'
    }
)

const activePagination = computed(() =>
    activeTab.value === 'category' ? props.categoryBreakdown : props.dailyBreakdown
)

const dailyHeaders = [
    { label: 'Tanggal', field: 'date', sortable: true, nowrap: true },
    {
        label: 'Penjualan Bersih',
        field: 'net_sales',
        slot: 'net_sales',
        sortable: true,
        nowrap: true,
        show: 'md',
    },
    {
        label: 'Pendapatan Usaha',
        field: 'total_operating_revenue',
        slot: 'total_operating_revenue',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'HPP',
        field: 'cogs_amount',
        slot: 'cogs_amount',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Laba Kotor',
        field: 'gross_profit',
        slot: 'gross_profit',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Beban Ops',
        field: 'operating_expenses',
        slot: 'operating_expenses',
        sortable: true,
        nowrap: true,
        show: 'lg',
    },
    {
        label: 'Laba Bersih',
        field: 'net_profit',
        slot: 'net_profit',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Margin',
        field: 'net_profit_margin_pct',
        slot: 'net_profit_margin_pct',
        sortable: false,
        nowrap: true,
        show: 'md',
    },
]

const categoryHeaders = [
    { label: 'Kategori Produk', field: 'category_name', sortable: true, nowrap: true },
    {
        label: 'Qty Terjual',
        field: 'total_qty',
        slot: 'total_qty',
        sortable: true,
        nowrap: true,
        show: 'md',
    },
    {
        label: 'Penjualan Produk',
        field: 'total_sales',
        slot: 'total_sales',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'HPP',
        field: 'total_cogs',
        slot: 'total_cogs',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Laba Kotor',
        field: 'gross_profit',
        slot: 'gross_profit',
        sortable: true,
        nowrap: true,
    },
    {
        label: 'Margin Kotor',
        field: 'gross_profit_margin_pct',
        slot: 'gross_profit_margin_pct',
        sortable: true,
        nowrap: true,
    },
]
</script>
