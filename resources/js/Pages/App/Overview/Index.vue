<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Dashboard"
                description="Pusat kendali omset, flash report, arus kas, piutang, operasional shift, & inventaris"
            >
                <div
                    class="flex items-center gap-1.5 sm:gap-2 flex-wrap sm:flex-nowrap justify-start sm:justify-end w-full sm:w-auto"
                >
                    <FilterDropdown
                        v-if="outletOptions.length > 1 && !selectedOutlet"
                        v-model="formFilters.outlet"
                        label="Outlet"
                        :options="outletOptions"
                        :icon="faStore"
                        all-option-label="Semua Outlet"
                        :searchable="true"
                        @change="applyFilters"
                    />

                    <FilterPresetDate
                        v-model="formFilters.period"
                        v-model:start-date="formFilters.start_date"
                        v-model:end-date="formFilters.end_date"
                        @change="applyFilters"
                    />
                </div>
            </MainPageHeader>
        </template>

        <!-- Scrollable Executive & Operational Dashboard Body -->
        <div class="flex flex-col gap-2 pb-4">
            <!-- Restricted Empty State (when role has zero allowed widgets) -->
            <div
                v-if="!hasAnyDashboardSection"
                class="bg-white rounded-lg border border-slate-200 p-6 text-center flex flex-col items-center gap-2"
            >
                <div
                    class="w-10 h-10 rounded-full bg-slate-100 text-slate-500 flex items-center justify-center"
                >
                    <FontAwesomeIcon :icon="faLock" class="text-sm" />
                </div>
                <h3 class="text-sm font-bold text-neutral-800">
                    Ringkasan Analitik Tidak Tersedia untuk Role Ini
                </h3>
                <p class="text-xs text-neutral-500 max-w-md">
                    Akses metrik penjualan, inventaris, dan keuangan pada halaman Ringkasan dibatasi sesuai hak akses Anda. Silakan gunakan menu yang tersedia pada bilah navigasi.
                </p>
            </div>

            <!-- 1. Primary KPI Row -->
            <AppDashboardKpiWidgets
                v-if="showKpiRow"
                :total-sales="totalSales"
                :total-transactions="totalTransactions"
                :average-sales="averageSales"
                :low-stock-count="lowStockCount"
                :inventory-health="inventoryHealth"
                :period-label="filters?.period_label || 'periode lalu'"
                :sales-link="links.salesReport"
                :trx-link="links.directSales"
                :stock-link="links.lowStock"
                :show-sales-kpis="showSalesAnalytics"
                :show-stock-kpi="showInventoryCard"
            />

            <!-- 2. Flash Report & Multi-Channel Mix -->
            <AppDashboardFlashSummary
                v-if="showSalesAnalytics"
                :summary="flashSummary"
                :channel-breakdown="channelBreakdown"
                :period-label="filters?.period_label || 'Hari Ini'"
                :sales-report-link="links.salesReport"
                :pos-link="links.directSales"
                :invoice-link="links.invoices"
            />

            <!-- 3. Finance Pulse (Cash Flow + AR) & Action Center + Active Shifts -->
            <div
                v-if="showFinancePulse || showActionCenter"
                class="grid grid-cols-1 lg:grid-cols-12 gap-2"
            >
                <div
                    v-if="showFinancePulse"
                    :class="showActionCenter ? 'lg:col-span-6' : 'lg:col-span-12'"
                >
                    <FinancePulseCard
                        :finance-pulse="financePulse"
                        :period-label="filters?.period_label || 'Hari Ini'"
                        :cash-flow-link="links.cashFlows"
                        :invoice-link="links.invoices"
                        :overdue-invoice-link="links.overdueInvoices"
                    />
                </div>
                <div
                    v-if="showActionCenter"
                    :class="showFinancePulse ? 'lg:col-span-6' : 'lg:col-span-12'"
                >
                    <ActionCenterCard
                        :action-center="actionCenter"
                        :active-shifts="activeShifts"
                        :links="links"
                        :has-action-modules="hasActionModules"
                    />
                </div>
            </div>

            <!-- 4. Core Analytics Row 1: Sales Trend & Peak Hours -->
            <div v-if="showSalesAnalytics" class="grid grid-cols-1 lg:grid-cols-12 gap-2">
                <div class="lg:col-span-8">
                    <SalesTrendChart
                        :trend="salesTrend"
                        :period-label="filters?.period_label"
                        :source-link="links.salesReport"
                    />
                </div>
                <div class="lg:col-span-4">
                    <PeakHoursChart :peak-hours="peakHours" :source-link="links.salesReport" />
                </div>
            </div>

            <!-- 5. Breakdown Row 2: Categories, Payment Methods & Outlet Leaderboard -->
            <div v-if="showBreakdownRow" class="grid grid-cols-1 lg:grid-cols-12 gap-2">
                <div v-if="showProductAnalytics" :class="categoryColClass">
                    <CategorySalesChart
                        :category-sales="categorySalesTrend"
                        :source-link="links.productReport"
                    />
                </div>
                <div v-if="showSalesAnalytics" :class="paymentColClass">
                    <PaymentMethodChart
                        :payment-methods="paymentMethodSummary"
                        :source-link="links.salesReport"
                    />
                </div>
                <div
                    v-if="showSalesAnalytics && outletPerformance.length > 0"
                    :class="showProductAnalytics ? 'lg:col-span-4' : 'lg:col-span-6'"
                >
                    <OutletPerformanceCard
                        :outlets="outletPerformance"
                        :source-link="links.salesReport"
                        @select-outlet="selectOutletFromCard"
                    />
                </div>
            </div>

            <!-- 6. Merchandising & Inventory Action Tables -->
            <div v-if="showMerchandisingRow" class="grid grid-cols-1 lg:grid-cols-12 gap-2">
                <div
                    v-if="showProductAnalytics"
                    :class="showInventoryCard ? 'lg:col-span-4' : 'lg:col-span-6'"
                >
                    <TableMostSoldProduct
                        :data="mostSoldProducts"
                        :source-link="links.productReport"
                    />
                </div>
                <div
                    v-if="showInventoryCard"
                    :class="showProductAnalytics ? 'lg:col-span-4' : 'lg:col-span-12'"
                >
                    <TableProductLowStock
                        :data="lowStockProduct"
                        :source-link="links.lowStock"
                    />
                </div>
                <div
                    v-if="showProductAnalytics"
                    :class="showInventoryCard ? 'lg:col-span-4' : 'lg:col-span-6'"
                >
                    <TableProductNotSold
                        :data="productNotSold"
                        :source-link="links.productReport"
                    />
                </div>
            </div>

            <!-- 7. Recent Transactions Feed -->
            <TableRecentTransactions
                v-if="showRecentTransactions"
                :data="recentTransactions"
                :pos-link="links.directSales"
                :invoice-link="links.invoices"
            />
        </div>
    </MainPage>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { faLock, faStore } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import { useAuth } from '@/Composable/useAuth'
import { useOverviewLinks } from './Composables/useOverviewLinks'
import AppDashboardKpiWidgets from './Components/AppDashboardKpiWidgets.vue'
import AppDashboardFlashSummary from './Components/AppDashboardFlashSummary.vue'
import FinancePulseCard from './Components/FinancePulseCard.vue'
import ActionCenterCard from './Components/ActionCenterCard.vue'
import SalesTrendChart from './Components/SalesTrendChart.vue'
import PeakHoursChart from './Components/PeakHoursChart.vue'
import CategorySalesChart from './Components/CategorySalesChart.vue'
import PaymentMethodChart from './Components/PaymentMethodChart.vue'
import OutletPerformanceCard from './Components/OutletPerformanceCard.vue'
import TableMostSoldProduct from './Components/TableMostSoldProduct.vue'
import TableProductNotSold from './Components/TableProductNotSold.vue'
import TableProductLowStock from './Components/TableProductLowStock.vue'
import TableRecentTransactions from './Components/TableRecentTransactions.vue'

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({ period: 'today', outlet: '', period_label: 'Hari Ini' }),
    },
    capabilities: {
        type: Object,
        default: () => ({}),
    },
    totalSales: {
        type: Object,
        default: () => ({ now: 0, previous: 0, growth: 0 }),
    },
    totalTransactions: {
        type: Object,
        default: () => ({ now: 0, previous: 0, growth: 0 }),
    },
    averageSales: {
        type: Object,
        default: () => ({ now: 0, previous: 0, growth: 0 }),
    },
    flashSummary: {
        type: Object,
        default: () => ({
            gross_sales: 0,
            total_discount: 0,
            total_tax: 0,
            total_service_charge: 0,
            net_sales: 0,
            can_view_cost: false,
            total_cogs: null,
            gross_profit: null,
            gross_profit_margin: null,
        }),
    },
    channelBreakdown: {
        type: Object,
        default: () => ({
            pos: { net_sales: 0, count: 0, share_pct: 0 },
            wholesale: { net_sales: 0, count: 0, share_pct: 0 },
            other: { net_sales: 0, count: 0, share_pct: 0 },
        }),
    },
    lowStockCount: {
        type: Number,
        default: 0,
    },
    inventoryHealth: {
        type: Object,
        default: () => ({
            enabled: false,
            total_tracked_skus: 0,
            low_stock_count: 0,
            out_of_stock_count: 0,
            total_stock_value: null,
        }),
    },
    financePulse: {
        type: Object,
        default: () => ({
            cash_flow: { enabled: false },
            receivables: { enabled: false },
        }),
    },
    activeShifts: {
        type: Object,
        default: () => ({ enabled: false, open_count: 0, items: [] }),
    },
    actionCenter: {
        type: Object,
        default: () => ({ counts: {}, total_pending: 0 }),
    },
    salesTrend: {
        type: Object,
        default: () => ({ label: [], value: [] }),
    },
    peakHours: {
        type: Object,
        default: () => ({ label: [], sales: [], counts: [], peak_hour: null }),
    },
    categorySalesTrend: {
        type: Object,
        default: () => ({ label: [], value: [] }),
    },
    paymentMethodSummary: {
        type: Object,
        default: () => ({ label: [], value: [], revenue: [] }),
    },
    outletPerformance: {
        type: Array,
        default: () => [],
    },
    mostSoldProducts: {
        type: Array,
        default: () => [],
    },
    lowStockProduct: {
        type: Array,
        default: () => [],
    },
    productNotSold: {
        type: Array,
        default: () => [],
    },
    recentTransactions: {
        type: Array,
        default: () => [],
    },
})

const { outlets: userOutlets, selectedOutlet } = useAuth()
const { FeatureEnum, PermissionEnum, reportHref, moduleHref } = useOverviewLinks(() => formFilters.value)

const outletOptions = computed(() => {
    if (!userOutlets.value || !Array.isArray(userOutlets.value)) return []
    return userOutlets.value.map(store => ({
        value: store.id,
        label: store.name,
    }))
})

const formFilters = ref({
    outlet: props.filters?.outlet || '',
    period: props.filters?.period || 'today',
    start_date: props.filters?.start_date || '',
    end_date: props.filters?.end_date || '',
})

watch(
    () => props.filters,
    newFilters => {
        if (newFilters) {
            formFilters.value.outlet = newFilters.outlet || ''
            formFilters.value.period = newFilters.period || 'today'
            formFilters.value.start_date = newFilters.start_date || ''
            formFilters.value.end_date = newFilters.end_date || ''
        }
    },
    { deep: true }
)

const links = computed(() => {
    const f = FeatureEnum.value
    const p = PermissionEnum.value

    return {
        salesReport: reportHref('reports.sales.index', {
            feature: f.REPORT_SALES,
            permission: p.REPORT_SALES,
        }),
        productReport: reportHref('reports.products.index', {
            feature: f.REPORT_PRODUCT,
            permission: p.REPORT_PRODUCT,
        }),
        directSales: moduleHref('transactions.direct-sales.index', {
            feature: f.POS,
            permission: p.TRANSACTION_VIEW,
        }),
        invoices: moduleHref('transactions.invoices.index', {
            feature: f.SALES_INVOICE,
            permission: p.SALES_INVOICE_VIEW,
            includePreset: false,
        }),
        overdueInvoices: moduleHref('transactions.invoices.index', {
            feature: f.SALES_INVOICE,
            permission: p.SALES_INVOICE_VIEW,
            includePreset: false,
            params: { aging: 'overdue' },
        }),
        pendingInvoices: moduleHref('transactions.invoices.index', {
            feature: f.SALES_INVOICE,
            permission: p.SALES_INVOICE_VIEW,
            includePreset: false,
            params: { status: 'pending_approval' },
        }),
        cashFlows: moduleHref('transactions.cash-flows.index', {
            feature: f.CASH_FLOW,
            permission: p.CASH_FLOW_VIEW,
        }),
        pendingCashFlows: moduleHref('transactions.cash-flows.index', {
            feature: f.CASH_FLOW,
            permission: p.CASH_FLOW_VIEW,
            includePreset: false,
            params: { status: 'pending_approval' },
        }),
        shifts: moduleHref('transactions.shifts.index', {
            feature: f.SHIFT_CASHIER,
            permission: p.TRANSACTION_VIEW,
            includePreset: false,
            params: { status: 'open' },
        }),
        lowStock: moduleHref('inventories.items.index', {
            feature: f.INVENTORY_MANAGEMENT,
            includePreset: false,
            params: { stock_status: 'menipis' },
        }),
        outOfStock: moduleHref('inventories.items.index', {
            feature: f.INVENTORY_MANAGEMENT,
            includePreset: false,
            params: { stock_status: 'habis' },
        }),
        poPending: moduleHref('inventory.purchases.index', {
            feature: f.PURCHASE_ORDER,
            permission: p.PURCHASE_VIEW,
            includePreset: false,
            params: { status: 'pending_approval' },
        }),
        poReceivable: moduleHref('inventory.purchases.index', {
            feature: f.PURCHASE_ORDER,
            permission: p.PURCHASE_VIEW,
            includePreset: false,
            params: { status: 'ordered' },
        }),
        opnamePending: moduleHref('inventory.opnames.index', {
            feature: f.STOCK_OPNAME,
            permission: p.INVENTORY_OPNAME_VIEW,
            includePreset: false,
            params: { status: 'pending_approval' },
        }),
        transferPending: moduleHref('inventory.transfers.index', {
            feature: f.STOCK_TRANSFERS,
            permission: p.INVENTORY_TRANSFER_VIEW,
            includePreset: false,
            params: { status: 'pending' },
        }),
        adjustmentPending: moduleHref('inventory.adjustments.index', {
            feature: f.STOCK_ADJUSTMENTS,
            permission: p.INVENTORY_ADJUST_VIEW,
            includePreset: false,
            params: { status: 'pending_approval' },
        }),
        conversionPending: moduleHref('inventory.conversions.index', {
            feature: f.STOCK_CONVERSIONS,
            permission: p.INVENTORY_CONVERSION_VIEW,
            includePreset: false,
            params: { status: 'pending_approval' },
        }),
    }
})

const showSalesAnalytics = computed(() => Boolean(props.capabilities?.report_sales))
const showProductAnalytics = computed(() => Boolean(props.capabilities?.report_product))
const showInventoryCard = computed(() => Boolean(props.capabilities?.inventory))

const showFinancePulse = computed(() => {
    return Boolean(
        props.financePulse?.cash_flow?.enabled || props.financePulse?.receivables?.enabled
    )
})

const hasActionModules = computed(() => {
    const c = props.capabilities || {}
    return Boolean(
        c.inventory ||
            c.cash_flow ||
            c.sales_invoice ||
            c.purchase_order ||
            c.stock_opname ||
            c.stock_adjustment ||
            c.stock_transfer ||
            c.stock_conversion
    )
})

const showActionCenter = computed(() => {
    return Boolean(props.activeShifts?.enabled || hasActionModules.value)
})

const showKpiRow = computed(() => showSalesAnalytics.value || showInventoryCard.value)
const showBreakdownRow = computed(
    () => showProductAnalytics.value || showSalesAnalytics.value
)
const showMerchandisingRow = computed(() => showProductAnalytics.value || showInventoryCard.value)

const categoryColClass = computed(() => {
    if (!showSalesAnalytics.value) return 'lg:col-span-12'
    return props.outletPerformance.length > 0 ? 'lg:col-span-4' : 'lg:col-span-5'
})

const paymentColClass = computed(() => {
    const hasOutlets = props.outletPerformance.length > 0
    if (!showProductAnalytics.value) {
        return hasOutlets ? 'lg:col-span-6' : 'lg:col-span-12'
    }
    return hasOutlets ? 'lg:col-span-4' : 'lg:col-span-7'
})

const showRecentTransactions = computed(() => {
    return Boolean(props.capabilities?.pos || props.capabilities?.sales_invoice)
})

const hasAnyDashboardSection = computed(() => {
    return (
        showKpiRow.value ||
        showSalesAnalytics.value ||
        showFinancePulse.value ||
        showActionCenter.value ||
        showBreakdownRow.value ||
        showMerchandisingRow.value ||
        showRecentTransactions.value
    )
})

const applyFilters = () => {
    const params = {}
    if (formFilters.value.period) {
        params.period = formFilters.value.period
    }
    if (formFilters.value.outlet) {
        params.outlet = formFilters.value.outlet
    }
    if (formFilters.value.period === 'custom') {
        if (formFilters.value.start_date) params.start_date = formFilters.value.start_date
        if (formFilters.value.end_date) params.end_date = formFilters.value.end_date
    }

    router.get(route('overview'), params, {
        preserveState: true,
        preserveScroll: true,
    })
}

const selectOutletFromCard = outletId => {
    if (!outletId || selectedOutlet.value) return
    formFilters.value.outlet = outletId
    applyFilters()
}
</script>
