<template>
    <ReportWidgetsLayout
        :cards="kpiCards"
        :desktop-grid-class="showCostWidget ? 'sm:grid-cols-2 lg:grid-cols-4' : 'sm:grid-cols-3'"
    />
</template>

<script setup>
import { computed } from 'vue'
import {
    faArrowDown,
    faArrowUp,
    faBoxesStacked,
    faMoneyBillWave,
} from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import ReportWidgetsLayout from '../../Components/ReportWidgetsLayout.vue'

const { can } = useAuth()
const { enums } = useEnum()

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({}),
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
})

const showCostWidget = computed(
    () => props.canViewCost && can(enums.PermissionEnum?.INVENTORY_VIEW_COST)
)

const kpiCards = computed(() => {
    const cards = [
        {
            key: 'total_items',
            icon: faBoxesStacked,
            title: 'Total Item Terpantau',
            variant: 'main',
            iconBgClass: 'bg-main/10 text-main',
            value: formatNumberID(props.summary?.total_items || 0),
            unit: 'Item',
        },
        {
            key: 'period_qty_in',
            icon: faArrowDown,
            title: 'Total Stok Masuk',
            variant: 'success',
            iconBgClass: 'bg-success/10 text-success',
            value: formatNumberID(props.summary?.period_qty_in || 0),
            valueClass: 'text-emerald-700',
        },
        {
            key: 'period_qty_out',
            icon: faArrowUp,
            title: 'Total Stok Keluar',
            variant: 'danger',
            iconBgClass: 'bg-danger/10 text-danger',
            value: formatNumberID(props.summary?.period_qty_out || 0),
            valueClass: 'text-danger',
        },
    ]

    if (showCostWidget.value) {
        cards.push({
            key: 'total_asset_value',
            icon: faMoneyBillWave,
            title: 'Total Nilai Aset',
            variant: 'amber',
            iconBgClass: 'bg-amber-50 text-amber-600',
            value: formatIDR(props.summary?.total_asset_value || 0),
        })
    }

    return cards
})
</script>
