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
                v-if="!hasAnyAllowedDashboardSection"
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

            <!-- Hidden Empty State (when all allowed widgets are hidden by preference) -->
            <div
                v-else-if="!hasAnyDashboardSection"
                class="bg-white rounded-lg border border-slate-200 p-6 text-center flex flex-col items-center gap-2.5"
            >
                <div
                    class="w-10 h-10 rounded-full bg-slate-100 text-slate-500 flex items-center justify-center"
                >
                    <FontAwesomeIcon :icon="faEyeSlash" class="text-sm" />
                </div>
                <h3 class="text-sm font-bold text-neutral-800">
                    Semua Ringkasan Sedang Disembunyikan
                </h3>
                <p class="text-xs text-neutral-500 max-w-md">
                    Seluruh kartu, grafik, dan tabel pada halaman Dashboard Ringkasan sedang
                    dinonaktifkan pada pengaturan tampilan Anda. Aktifkan kembali kapan saja untuk
                    memantau performa usaha.
                </p>
                <Link
                    :href="route('settings.report-display.index')"
                    class="btn btn-main mt-1 inline-flex items-center gap-1.5 text-xs"
                >
                    <FontAwesomeIcon :icon="faSliders" />
                    <span>Atur Tampilan Laporan</span>
                </Link>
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
                v-if="showFlashSummary"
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
            <div v-if="showCoreAnalyticsRow" class="grid grid-cols-1 lg:grid-cols-12 gap-2">
                <div v-if="showSalesTrend" :class="salesTrendColClass">
                    <SalesTrendChart
                        :trend="salesTrend"
                        :period-label="filters?.period_label"
                        :source-link="links.salesReport"
                    />
                </div>
                <div v-if="showPeakHours" :class="peakHoursColClass">
                    <PeakHoursChart :peak-hours="peakHours" :source-link="links.salesReport" />
                </div>
            </div>

            <!-- 5. Breakdown Row 2: Categories, Payment Methods & Outlet Leaderboard -->
            <div v-if="showBreakdownRow" class="grid grid-cols-1 lg:grid-cols-12 gap-2">
                <div v-if="showCategorySales" :class="categoryColClass">
                    <CategorySalesChart
                        :category-sales="categorySalesTrend"
                        :source-link="links.productReport"
                    />
                </div>
                <div v-if="showPaymentMethods" :class="paymentColClass">
                    <PaymentMethodChart
                        :payment-methods="paymentMethodSummary"
                        :source-link="links.salesReport"
                    />
                </div>
                <div v-if="showOutletPerformance" :class="outletColClass">
                    <OutletPerformanceCard
                        :outlets="outletPerformance"
                        :source-link="links.salesReport"
                        @select-outlet="selectOutletFromCard"
                    />
                </div>
            </div>

            <!-- 6. Merchandising & Inventory Action Tables -->
            <div v-if="showMerchandisingRow" class="grid grid-cols-1 lg:grid-cols-12 gap-2">
                <div v-if="showMostSoldProducts" :class="merchandisingColClass">
                    <TableMostSoldProduct
                        :data="mostSoldProducts"
                        :source-link="links.productReport"
                    />
                </div>
                <div v-if="showLowStockProducts" :class="merchandisingColClass">
                    <TableProductLowStock
                        :data="lowStockProduct"
                        :source-link="links.lowStock"
                    />
                </div>
                <div v-if="showNotSoldProducts" :class="merchandisingColClass">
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
import { Link, router } from '@inertiajs/vue3'
import { faEyeSlash, faLock, faSliders, faStore } from '@fortawesome/free-solid-svg-icons'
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
    visibility: {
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

const isSectionVisible = key => (props.visibility?.[key] ?? true) !== false

const showSalesAnalytics = computed(() => Boolean(props.capabilities?.report_sales))
const showProductAnalytics = computed(() => Boolean(props.capabilities?.report_product))
const showInventoryCard = computed(() => Boolean(props.capabilities?.inventory))

const canShowFinancePulse = computed(() => {
    return Boolean(
        props.capabilities?.cash_flow || props.capabilities?.sales_invoice
    )
})

const showFinancePulse = computed(() => {
    if (!isSectionVisible('overview.finance_pulse')) return false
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

const canShowActionCenter = computed(() => {
    return Boolean(props.capabilities?.shift || hasActionModules.value)
})

const showActionCenter = computed(() => {
    if (!isSectionVisible('overview.action_center')) return false
    return Boolean(props.activeShifts?.enabled || hasActionModules.value)
})

const showKpiRow = computed(
    () =>
        isSectionVisible('overview.kpi_summary') &&
        (showSalesAnalytics.value || showInventoryCard.value)
)
const showFlashSummary = computed(
    () => isSectionVisible('overview.flash_summary') && showSalesAnalytics.value
)

const showSalesTrend = computed(
    () => isSectionVisible('overview.sales_trend') && showSalesAnalytics.value
)
const showPeakHours = computed(
    () => isSectionVisible('overview.peak_hours') && showSalesAnalytics.value
)
const showCoreAnalyticsRow = computed(() => showSalesTrend.value || showPeakHours.value)

const salesTrendColClass = computed(() =>
    showPeakHours.value ? 'lg:col-span-8' : 'lg:col-span-12'
)
const peakHoursColClass = computed(() =>
    showSalesTrend.value ? 'lg:col-span-4' : 'lg:col-span-12'
)

const showCategorySales = computed(
    () => isSectionVisible('overview.category_sales') && showProductAnalytics.value
)
const showPaymentMethods = computed(
    () => isSectionVisible('overview.payment_methods') && showSalesAnalytics.value
)
const showOutletPerformance = computed(
    () =>
        isSectionVisible('overview.outlet_performance') &&
        showSalesAnalytics.value &&
        props.outletPerformance.length > 0
)
const breakdownVisibleCount = computed(
    () =>
        Number(showCategorySales.value) +
        Number(showPaymentMethods.value) +
        Number(showOutletPerformance.value)
)
const showBreakdownRow = computed(() => breakdownVisibleCount.value > 0)

const categoryColClass = computed(() => {
    if (breakdownVisibleCount.value === 1) return 'lg:col-span-12'
    if (breakdownVisibleCount.value === 3) return 'lg:col-span-4'
    return showPaymentMethods.value ? 'lg:col-span-5' : 'lg:col-span-6'
})

const paymentColClass = computed(() => {
    if (breakdownVisibleCount.value === 1) return 'lg:col-span-12'
    if (breakdownVisibleCount.value === 3) return 'lg:col-span-4'
    return showCategorySales.value ? 'lg:col-span-7' : 'lg:col-span-6'
})

const outletColClass = computed(() => {
    if (breakdownVisibleCount.value === 1) return 'lg:col-span-12'
    if (breakdownVisibleCount.value === 3) return 'lg:col-span-4'
    return 'lg:col-span-6'
})

const showMostSoldProducts = computed(
    () => isSectionVisible('overview.most_sold_products') && showProductAnalytics.value
)
const showLowStockProducts = computed(
    () => isSectionVisible('overview.low_stock_products') && showInventoryCard.value
)
const showNotSoldProducts = computed(
    () => isSectionVisible('overview.not_sold_products') && showProductAnalytics.value
)
const merchandisingVisibleCount = computed(
    () =>
        Number(showMostSoldProducts.value) +
        Number(showLowStockProducts.value) +
        Number(showNotSoldProducts.value)
)
const showMerchandisingRow = computed(() => merchandisingVisibleCount.value > 0)
const merchandisingColClass = computed(() => {
    if (merchandisingVisibleCount.value === 1) return 'lg:col-span-12'
    if (merchandisingVisibleCount.value === 2) return 'lg:col-span-6'
    return 'lg:col-span-4'
})

const canShowRecentTransactions = computed(() => {
    return Boolean(props.capabilities?.pos || props.capabilities?.sales_invoice)
})

const showRecentTransactions = computed(() => {
    return isSectionVisible('overview.recent_transactions') && canShowRecentTransactions.value
})

const hasAnyAllowedDashboardSection = computed(() => {
    return (
        showSalesAnalytics.value ||
        showProductAnalytics.value ||
        showInventoryCard.value ||
        canShowFinancePulse.value ||
        canShowActionCenter.value ||
        canShowRecentTransactions.value
    )
})

const hasAnyDashboardSection = computed(() => {
    return (
        showKpiRow.value ||
        showFlashSummary.value ||
        showFinancePulse.value ||
        showActionCenter.value ||
        showCoreAnalyticsRow.value ||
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
