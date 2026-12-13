<template>
    <ReportWidgetsLayout :cards="kpiCards" desktop-grid-class="sm:grid-cols-2 lg:grid-cols-4" />
</template>

<script setup>
import { computed } from 'vue'
import {
    faMoneyBillWave,
    faReceipt,
    faScaleBalanced,
    faUserClock,
} from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'
import ReportWidgetsLayout from '../../Components/ReportWidgetsLayout.vue'

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({}),
    },
})

const kpiCards = computed(() => {
    const difference = Number(props.summary?.total_difference || 0)

    return [
        {
            key: 'total_shifts',
            icon: faUserClock,
            title: 'Total Shift Selesai',
            variant: 'main',
            iconBgClass: 'bg-main/10 text-main',
            value: formatNumberID(props.summary?.total_shifts || 0),
            unit: 'Shift',
        },
        {
            key: 'total_expected_cash',
            icon: faReceipt,
            title: 'Kas Sistem (Expected)',
            variant: 'amber',
            iconBgClass: 'bg-amber-50 text-amber-600',
            value: formatIDR(props.summary?.total_expected_cash || 0),
        },
        {
            key: 'total_closing_cash',
            icon: faMoneyBillWave,
            title: 'Kas Aktual (Fisik)',
            variant: 'success',
            iconBgClass: 'bg-success/10 text-success',
            value: formatIDR(props.summary?.total_closing_cash || 0),
            valueClass: 'text-emerald-700',
        },
        {
            key: 'total_difference',
            icon: faScaleBalanced,
            title: 'Total Selisih Kas',
            variant: difference < 0 ? 'danger' : 'main',
            iconBgClass: difference < 0 ? 'bg-danger/10 text-danger' : 'bg-main/10 text-main',
            value: formatIDR(difference),
            valueClass: difference < 0 ? 'text-danger' : '',
        },
    ]
})
</script>
