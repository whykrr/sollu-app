<template>
    <div v-if="showSalesKpis || showStockKpi" class="grid gap-2" :class="kpiGridClass">
        <!-- 1. Net Omset -->
        <component
            :is="salesLink ? Link : 'div'"
            v-if="showSalesKpis"
            :href="salesLink || undefined"
            class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col justify-between gap-1.5 transition-colors duration-150"
            :class="salesLink ? 'hover:border-main/40 hover:bg-slate-50/40 cursor-pointer' : ''"
        >
            <div class="flex items-center justify-between gap-1.5 min-w-0">
                <div class="flex items-center gap-2 min-w-0">
                    <div
                        class="w-7 h-7 sm:w-8 sm:h-8 rounded-lg bg-main/10 text-main flex items-center justify-center shrink-0"
                    >
                        <FontAwesomeIcon :icon="faMoneyBillWave" class="text-xs sm:text-sm" />
                    </div>
                    <h2 class="font-medium text-[11px] sm:text-xs text-neutral-600 leading-tight truncate">
                        Net Omset
                    </h2>
                </div>
                <FontAwesomeIcon
                    v-if="salesLink"
                    :icon="faArrowUpRightFromSquare"
                    class="text-[10px] text-neutral-400 shrink-0"
                />
            </div>
            <div class="min-w-0">
                <span class="font-bold text-neutral-800 text-sm sm:text-lg block truncate">
                    {{ formatIDR(totalSales?.now || 0) }}
                </span>
                <div class="flex items-center gap-1 mt-0.5 text-[10px] sm:text-xs truncate">
                    <span
                        v-if="(totalSales?.growth || 0) >= 0"
                        class="font-semibold text-emerald-600 inline-flex items-center gap-0.5 shrink-0"
                    >
                        <FontAwesomeIcon :icon="faArrowTrendUp" class="text-[9px] sm:text-[10px]" />
                        +{{ totalSales?.growth || 0 }}%
                    </span>
                    <span
                        v-else
                        class="font-semibold text-rose-600 inline-flex items-center gap-0.5 shrink-0"
                    >
                        <FontAwesomeIcon
                            :icon="faArrowTrendDown"
                            class="text-[9px] sm:text-[10px]"
                        />
                        {{ totalSales?.growth }}%
                    </span>
                    <span class="text-neutral-400 truncate">vs {{ periodLabel }}</span>
                </div>
            </div>
        </component>

        <!-- 2. Total Transaksi -->
        <component
            :is="trxLink ? Link : 'div'"
            v-if="showSalesKpis"
            :href="trxLink || undefined"
            class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col justify-between gap-1.5 transition-colors duration-150"
            :class="trxLink ? 'hover:border-sky-300 hover:bg-slate-50/40 cursor-pointer' : ''"
        >
            <div class="flex items-center justify-between gap-1.5 min-w-0">
                <div class="flex items-center gap-2 min-w-0">
                    <div
                        class="w-7 h-7 sm:w-8 sm:h-8 rounded-lg bg-sky-50 text-sky-600 flex items-center justify-center shrink-0"
                    >
                        <FontAwesomeIcon :icon="faReceipt" class="text-xs sm:text-sm" />
                    </div>
                    <h2 class="font-medium text-[11px] sm:text-xs text-neutral-600 leading-tight truncate">
                        Total Transaksi
                    </h2>
                </div>
                <FontAwesomeIcon
                    v-if="trxLink"
                    :icon="faArrowUpRightFromSquare"
                    class="text-[10px] text-neutral-400 shrink-0"
                />
            </div>
            <div class="min-w-0">
                <div class="flex items-baseline gap-1 min-w-0">
                    <span class="font-bold text-neutral-800 text-sm sm:text-lg truncate">
                        {{ formatNumberID(totalTransactions?.now || 0) }}
                    </span>
                    <span class="text-[10px] sm:text-xs text-neutral-500 shrink-0">Trx</span>
                </div>
                <div class="flex items-center gap-1 mt-0.5 text-[10px] sm:text-xs truncate">
                    <span
                        v-if="(totalTransactions?.growth || 0) >= 0"
                        class="font-semibold text-emerald-600 inline-flex items-center gap-0.5 shrink-0"
                    >
                        <FontAwesomeIcon :icon="faArrowTrendUp" class="text-[9px] sm:text-[10px]" />
                        +{{ totalTransactions?.growth || 0 }}%
                    </span>
                    <span
                        v-else
                        class="font-semibold text-rose-600 inline-flex items-center gap-0.5 shrink-0"
                    >
                        <FontAwesomeIcon
                            :icon="faArrowTrendDown"
                            class="text-[9px] sm:text-[10px]"
                        />
                        {{ totalTransactions?.growth }}%
                    </span>
                    <span class="text-neutral-400 truncate">vs {{ periodLabel }}</span>
                </div>
            </div>
        </component>

        <!-- 3. Rata-rata Nilai Transaksi (AOV) -->
        <component
            :is="salesLink ? Link : 'div'"
            v-if="showSalesKpis"
            :href="salesLink || undefined"
            class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col justify-between gap-1.5 transition-colors duration-150"
            :class="salesLink ? 'hover:border-emerald-300 hover:bg-slate-50/40 cursor-pointer' : ''"
        >
            <div class="flex items-center justify-between gap-1.5 min-w-0">
                <div class="flex items-center gap-2 min-w-0">
                    <div
                        class="w-7 h-7 sm:w-8 sm:h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0"
                    >
                        <FontAwesomeIcon :icon="faChartLine" class="text-xs sm:text-sm" />
                    </div>
                    <h2 class="font-medium text-[11px] sm:text-xs text-neutral-600 leading-tight truncate">
                        Rata-rata Order
                    </h2>
                </div>
                <FontAwesomeIcon
                    v-if="salesLink"
                    :icon="faArrowUpRightFromSquare"
                    class="text-[10px] text-neutral-400 shrink-0"
                />
            </div>
            <div class="min-w-0">
                <span class="font-bold text-neutral-800 text-sm sm:text-lg block truncate">
                    {{ formatIDR(averageSales?.now || 0) }}
                </span>
                <div class="flex items-center gap-1 mt-0.5 text-[10px] sm:text-xs truncate">
                    <span
                        v-if="(averageSales?.growth || 0) >= 0"
                        class="font-semibold text-emerald-600 inline-flex items-center gap-0.5 shrink-0"
                    >
                        <FontAwesomeIcon :icon="faArrowTrendUp" class="text-[9px] sm:text-[10px]" />
                        +{{ averageSales?.growth || 0 }}%
                    </span>
                    <span
                        v-else
                        class="font-semibold text-rose-600 inline-flex items-center gap-0.5 shrink-0"
                    >
                        <FontAwesomeIcon
                            :icon="faArrowTrendDown"
                            class="text-[9px] sm:text-[10px]"
                        />
                        {{ averageSales?.growth }}%
                    </span>
                    <span class="text-neutral-400 truncate">vs {{ periodLabel }}</span>
                </div>
            </div>
        </component>

        <!-- 4. Kesehatan Stok & Nilai Aset -->
        <component
            :is="stockLink ? Link : 'div'"
            v-if="showStockKpi"
            :href="stockLink || undefined"
            class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col justify-between gap-1.5 transition-colors duration-150"
            :class="stockLink ? 'hover:border-amber-300 hover:bg-slate-50/40 cursor-pointer' : ''"
        >
            <div class="flex items-center justify-between gap-1.5 min-w-0">
                <div class="flex items-center gap-2 min-w-0">
                    <div
                        class="w-7 h-7 sm:w-8 sm:h-8 rounded-lg flex items-center justify-center shrink-0"
                        :class="
                            (lowStockCount || 0) > 0 || (inventoryHealth?.out_of_stock_count || 0) > 0
                                ? 'bg-amber-50 text-amber-600'
                                : 'bg-emerald-50 text-emerald-600'
                        "
                    >
                        <FontAwesomeIcon :icon="faBoxesStacked" class="text-xs sm:text-sm" />
                    </div>
                    <h2 class="font-medium text-[11px] sm:text-xs text-neutral-600 leading-tight truncate">
                        Kesehatan Stok
                    </h2>
                </div>
                <FontAwesomeIcon
                    v-if="stockLink"
                    :icon="faArrowUpRightFromSquare"
                    class="text-[10px] text-neutral-400 shrink-0"
                />
            </div>
            <div class="min-w-0">
                <div class="flex items-baseline gap-1 min-w-0">
                    <span
                        class="font-bold text-sm sm:text-lg truncate"
                        :class="(lowStockCount || 0) > 0 ? 'text-amber-600' : 'text-neutral-800'"
                    >
                        {{ formatNumberID(lowStockCount || 0) }}
                    </span>
                    <span class="text-[10px] sm:text-xs text-neutral-500 shrink-0">
                        Stok Kritis
                    </span>
                    <span
                        v-if="(inventoryHealth?.out_of_stock_count || 0) > 0"
                        class="text-[10px] font-semibold text-rose-600 shrink-0"
                    >
                        ({{ formatNumberID(inventoryHealth.out_of_stock_count) }} habis)
                    </span>
                </div>
                <div class="text-[10px] sm:text-xs mt-0.5 truncate">
                    <span
                        v-if="showStockValuation"
                        class="text-neutral-600 font-medium truncate block"
                    >
                        Aset: {{ formatIDR(inventoryHealth?.total_stock_value || 0) }}
                    </span>
                    <span
                        v-else-if="(lowStockCount || 0) > 0"
                        class="text-amber-700 font-medium inline-flex items-center gap-1 truncate"
                    >
                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500 shrink-0" />
                        <span class="truncate">Perlu segera restock</span>
                    </span>
                    <span v-else class="text-emerald-600 font-medium truncate block">
                        {{ formatNumberID(inventoryHealth?.total_tracked_skus || 0) }} SKU terpantau
                    </span>
                </div>
            </div>
        </component>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faMoneyBillWave,
    faReceipt,
    faChartLine,
    faBoxesStacked,
    faArrowTrendUp,
    faArrowTrendDown,
    faArrowUpRightFromSquare,
} from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'
import { useAuth } from '@/Composable/useAuth'

const props = defineProps({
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
    periodLabel: {
        type: String,
        default: 'periode lalu',
    },
    salesLink: {
        type: String,
        default: null,
    },
    trxLink: {
        type: String,
        default: null,
    },
    stockLink: {
        type: String,
        default: null,
    },
    showSalesKpis: {
        type: Boolean,
        default: true,
    },
    showStockKpi: {
        type: Boolean,
        default: true,
    },
})

const { can } = useAuth()

const kpiGridClass = computed(() => {
    if (props.showSalesKpis && props.showStockKpi) return 'grid-cols-2 lg:grid-cols-4'
    if (props.showSalesKpis) return 'grid-cols-1 sm:grid-cols-3'
    return 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-4'
})

const showStockValuation = computed(() => {
    return (
        props.inventoryHealth?.enabled &&
        props.inventoryHealth?.total_stock_value !== null &&
        props.inventoryHealth?.total_stock_value !== undefined &&
        can('inventory.view_cost')
    )
})
</script>
