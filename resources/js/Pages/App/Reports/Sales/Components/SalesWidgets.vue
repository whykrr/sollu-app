<template>
    <ReportWidgetsLayout :cards="kpiCards" desktop-grid-class="sm:grid-cols-2 lg:grid-cols-4" />
</template>

<script setup>
import { computed } from 'vue'
import { faMoneyBillWave, faPercent, faReceipt, faTag } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import ReportWidgetsLayout from '../../Components/ReportWidgetsLayout.vue'

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({}),
    },
})

const kpiCards = computed(() => [
    {
        key: 'gross_sales',
        icon: faReceipt,
        title: 'Gross Omset',
        variant: 'main',
        iconBgClass: 'bg-main/10 text-main',
        value: formatIDR(props.summary?.gross_sales || 0),
    },
    {
        key: 'total_discount',
        icon: faTag,
        title: 'Total Diskon',
        variant: 'danger',
        iconBgClass: 'bg-danger/10 text-danger',
        value: formatIDR(props.summary?.total_discount || 0),
        valueClass: 'text-danger',
    },
    {
        key: 'total_tax',
        icon: faPercent,
        title: 'Total Pajak',
        variant: 'amber',
        iconBgClass: 'bg-amber-50 text-amber-600',
        value: formatIDR(props.summary?.total_tax || 0),
    },
    {
        key: 'net_sales',
        icon: faMoneyBillWave,
        title: 'Net Omset',
        variant: 'success',
        iconBgClass: 'bg-success/10 text-success',
        value: formatIDR(props.summary?.net_sales || 0),
        valueClass: 'text-emerald-700',
    },
])
</script>
