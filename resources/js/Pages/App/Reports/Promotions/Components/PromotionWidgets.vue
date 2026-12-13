<template>
    <ReportWidgetsLayout :cards="kpiCards" desktop-grid-class="sm:grid-cols-3" />
</template>

<script setup>
import { computed } from 'vue'
import { faBullhorn, faPercent, faTags } from '@fortawesome/free-solid-svg-icons'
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
        key: 'total_usage',
        icon: faTags,
        title: 'Total Pemakaian Promo',
        variant: 'main',
        iconBgClass: 'bg-main/10 text-main',
        value: formatNumberID(props.summary?.total_usage || 0),
        unit: 'Kali',
    },
    {
        key: 'total_discount_given',
        icon: faPercent,
        title: 'Total Diskon Diberikan',
        variant: 'danger',
        iconBgClass: 'bg-danger/10 text-danger',
        value: formatIDR(props.summary?.total_discount_given || 0),
        valueClass: 'text-danger',
    },
    {
        key: 'total_active_promos',
        icon: faBullhorn,
        title: 'Promo Aktif Dipakai',
        variant: 'success',
        iconBgClass: 'bg-success/10 text-success',
        value: formatNumberID(props.summary?.total_active_promos || 0),
        unit: 'Promo',
    },
])
</script>
