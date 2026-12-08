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
        </WidgetMini>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faCheckCircle,
    faClock,
    faExclamationTriangle,
    faFileInvoiceDollar,
} from '@fortawesome/free-solid-svg-icons'
import WidgetMini from '@/Components/Widgets/WidgetMini.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({
            total_billed: 0,
            total_paid: 0,
            total_unpaid: 0,
            total_overdue: 0,
        }),
    },
})

const kpiCards = computed(() => [
    {
        key: 'total_billed',
        icon: faFileInvoiceDollar,
        title: 'Total Ditagihkan',
        variant: 'main',
        iconBgClass: 'bg-main/10 text-main',
        value: formatCurrency(props.summary?.total_billed || 0),
        valueClass: '',
    },
    {
        key: 'total_paid',
        icon: faCheckCircle,
        title: 'Total Terbayar',
        variant: 'success',
        iconBgClass: 'bg-success/10 text-success',
        value: formatCurrency(props.summary?.total_paid || 0),
        valueClass: 'text-emerald-700',
    },
    {
        key: 'total_unpaid',
        icon: faClock,
        title: 'Piutang Berjalan',
        variant: 'amber',
        iconBgClass: 'bg-amber-50 text-amber-600',
        value: formatCurrency(props.summary?.total_unpaid || 0),
        valueClass: 'text-amber-600',
    },
    {
        key: 'total_overdue',
        icon: faExclamationTriangle,
        title: 'Lewat Jatuh Tempo',
        variant: 'danger',
        iconBgClass: 'bg-danger/10 text-danger',
        value: formatCurrency(props.summary?.total_overdue || 0),
        valueClass: 'text-rose-600',
    },
])
</script>
