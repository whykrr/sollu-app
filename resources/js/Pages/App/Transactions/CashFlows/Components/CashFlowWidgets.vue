<template>
    <!-- Mobile: Compact 1-Row Horizontal Scrollable Strip -->
    <div
        class="flex sm:hidden items-stretch gap-2 overflow-x-auto snap-x snap-mandatory no-scrollbar"
    >
        <div
            v-for="card in kpiCards"
            :key="card.key"
            class="shrink-0 snap-start min-w-[144px] bg-white px-2.5 py-2 rounded-xl border border-neutral-200/70 flex items-center gap-2"
        >
            <div
                class="w-7 h-7 rounded-lg flex items-center justify-center text-xs shrink-0"
                :class="card.iconBgClass"
            >
                <FontAwesomeIcon :icon="card.icon" />
            </div>
            <div class="min-w-0">
                <div class="text-[11px] text-neutral-500 font-medium leading-tight whitespace-nowrap">
                    {{ card.title }}
                </div>
                <div
                    class="text-sm font-bold leading-tight whitespace-nowrap"
                    :class="card.valueClass || 'text-neutral-800'"
                >
                    {{ card.value }}
                    <span
                        v-if="card.unit"
                        class="text-[11px] font-normal text-neutral-500 ml-0.5"
                    >
                        {{ card.unit }}
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- Tablet & Desktop: Standard KPI Grid -->
    <div class="hidden sm:grid sm:grid-cols-2 lg:grid-cols-4 gap-2">
        <WidgetMini
            v-for="card in kpiCards"
            :key="card.key"
            :icon="card.icon"
            :title="card.title"
            :variant="card.variant"
            :value-class="card.valueClass"
        >
            {{ card.value }}
            <span v-if="card.unit" class="text-xs font-normal text-neutral-500 ml-1">
                {{ card.unit }}
            </span>
        </WidgetMini>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faArrowTrendDown,
    faArrowTrendUp,
    faHourglassHalf,
    faWallet,
} from '@fortawesome/free-solid-svg-icons'
import WidgetMini from '@/Components/Widgets/WidgetMini.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({
            total_cash_in: 0,
            total_cash_out: 0,
            net_cash_flow: 0,
            pending_count: 0,
        }),
    },
})

const kpiCards = computed(() => {
    const netCashFlow = Number(props.summary?.net_cash_flow || 0)

    return [
        {
            key: 'total_cash_in',
            icon: faArrowTrendUp,
            title: 'Total Kas Masuk',
            variant: 'success',
            iconBgClass: 'bg-success/10 text-success',
            value: formatCurrency(props.summary?.total_cash_in || 0),
            unit: '',
            valueClass: 'text-emerald-700',
        },
        {
            key: 'total_cash_out',
            icon: faArrowTrendDown,
            title: 'Total Kas Keluar',
            variant: 'danger',
            iconBgClass: 'bg-danger/10 text-danger',
            value: formatCurrency(props.summary?.total_cash_out || 0),
            unit: '',
            valueClass: 'text-rose-600',
        },
        {
            key: 'net_cash_flow',
            icon: faWallet,
            title: 'Arus Kas Bersih',
            variant: netCashFlow >= 0 ? 'main' : 'danger',
            iconBgClass: netCashFlow >= 0 ? 'bg-main/10 text-main' : 'bg-danger/10 text-danger',
            value: formatCurrency(netCashFlow),
            unit: '',
            valueClass: netCashFlow >= 0 ? 'text-neutral-800' : 'text-rose-600',
        },
        {
            key: 'pending_count',
            icon: faHourglassHalf,
            title: 'Menunggu Persetujuan',
            variant: 'amber',
            iconBgClass: 'bg-amber-50 text-amber-600',
            value: props.summary?.pending_count || 0,
            unit: 'Pengajuan',
            valueClass: 'text-amber-600',
        },
    ]
})
</script>
