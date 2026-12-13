<template>
    <ReportWidgetsLayout :cards="kpiCards" desktop-grid-class="sm:grid-cols-2 lg:grid-cols-4" />
</template>

<script setup>
import { computed } from 'vue'
import {
    faChartLine,
    faCoins,
    faFileInvoiceDollar,
    faWallet,
} from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumber } from '@/Composable/useNumberFormat'
import ReportWidgetsLayout from '../../Components/ReportWidgetsLayout.vue'

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({}),
    },
})

const opexRatioPct = computed(() => {
    const rev = Number(props.summary?.total_operating_revenue || 0)
    const opex = Number(props.summary?.total_operating_expenses || 0)
    if (rev <= 0) return '0%'
    return `${formatNumber((opex / rev) * 100, { maxDecimals: 1 })}%`
})

const isNetProfitPositive = computed(() => Number(props.summary?.net_profit || 0) >= 0)

const kpiCards = computed(() => [
    {
        key: 'total_operating_revenue',
        icon: faCoins,
        title: 'Total Pendapatan Usaha',
        variant: 'main',
        iconBgClass: 'bg-main/10 text-main',
        value: formatIDR(props.summary?.total_operating_revenue || 0),
    },
    {
        key: 'gross_profit',
        icon: faChartLine,
        title: 'Laba Kotor (Gross Profit)',
        variant: 'amber',
        iconBgClass: 'bg-amber-50 text-amber-600',
        value: formatIDR(props.summary?.gross_profit || 0),
        unit: `(${formatNumber(props.summary?.gross_profit_margin_pct || 0, { maxDecimals: 1 })}%)`,
    },
    {
        key: 'total_operating_expenses',
        icon: faFileInvoiceDollar,
        title: 'Beban Operasional (OPEX)',
        variant: 'danger',
        iconBgClass: 'bg-danger/10 text-danger',
        value: formatIDR(props.summary?.total_operating_expenses || 0),
        valueClass: 'text-danger',
        unit: `(${opexRatioPct.value})`,
    },
    {
        key: 'net_profit',
        icon: faWallet,
        title: 'Laba / (Rugi) Bersih',
        variant: isNetProfitPositive.value ? 'success' : 'danger',
        iconBgClass: isNetProfitPositive.value
            ? 'bg-success/10 text-success'
            : 'bg-danger/10 text-danger',
        value: formatIDR(props.summary?.net_profit || 0),
        valueClass: isNetProfitPositive.value ? 'text-emerald-700' : 'text-danger',
        unit: `(${formatNumber(props.summary?.net_profit_margin_pct || 0, { maxDecimals: 1 })}%)`,
    },
])
</script>
