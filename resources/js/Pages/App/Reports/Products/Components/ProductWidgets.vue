<template>
    <ReportWidgetsLayout :cards="kpiCards" desktop-grid-class="sm:grid-cols-3" />
</template>

<script setup>
import { computed } from 'vue'
import { faBoxesStacked, faCartShopping, faMoneyBillWave } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'
import ReportWidgetsLayout from '../../Components/ReportWidgetsLayout.vue'

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({}),
    },
})

const kpiCards = computed(() => [
    {
        key: 'total_products',
        icon: faBoxesStacked,
        title: 'Varian Produk Terjual',
        variant: 'main',
        iconBgClass: 'bg-main/10 text-main',
        value: formatNumberID(props.summary?.total_products || 0),
        unit: 'Item',
    },
    {
        key: 'total_qty',
        icon: faCartShopping,
        title: 'Total Qty Terjual',
        variant: 'amber',
        iconBgClass: 'bg-amber-50 text-amber-600',
        value: formatNumberID(props.summary?.total_qty || 0),
        unit: 'Pcs',
    },
    {
        key: 'total_sales',
        icon: faMoneyBillWave,
        title: 'Total Omset Produk',
        variant: 'success',
        iconBgClass: 'bg-success/10 text-success',
        value: formatIDR(props.summary?.total_sales || 0),
        valueClass: 'text-emerald-700',
    },
])
</script>
