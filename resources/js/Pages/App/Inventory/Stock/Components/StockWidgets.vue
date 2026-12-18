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
    <div
        class="hidden sm:grid sm:grid-cols-2 gap-2"
        :class="showCostWidget ? 'lg:grid-cols-4' : 'lg:grid-cols-3'"
    >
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
    faBox,
    faMoneyBillWave,
    faExclamationTriangle,
    faTimesCircle,
} from '@fortawesome/free-solid-svg-icons'
import WidgetMini from '@/Components/Widgets/WidgetMini.vue'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'

const { can } = useAuth()
const { enums } = useEnum()

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({
            total_item: 0,
            total_nilai_stok: null,
            stok_menipis: 0,
            stok_habis: 0,
        }),
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
})

const showCostWidget = computed(
    () => props.canViewCost && can(enums.value.PermissionEnum?.INVENTORY_VIEW_COST)
)

const kpiCards = computed(() => {
    const cards = [
        {
            key: 'total_item',
            icon: faBox,
            title: 'Total Produk',
            variant: 'main',
            iconBgClass: 'bg-main/10 text-main',
            value: props.summary.total_item || 0,
            unit: 'Barang',
            valueClass: '',
        },
    ]

    if (showCostWidget.value) {
        cards.push({
            key: 'total_nilai_stok',
            icon: faMoneyBillWave,
            title: 'Total Nilai Stok',
            variant: 'success',
            iconBgClass: 'bg-success/10 text-success',
            value: `Rp ${(props.summary.total_nilai_stok || 0).toLocaleString('id-ID')}`,
            unit: '',
            valueClass: '',
        })
    }

    cards.push(
        {
            key: 'stok_menipis',
            icon: faExclamationTriangle,
            title: 'Stok Menipis',
            variant: 'amber',
            iconBgClass: 'bg-amber-50 text-amber-600',
            value: props.summary.stok_menipis || 0,
            unit: 'Item',
            valueClass: 'text-amber-600',
        },
        {
            key: 'stok_habis',
            icon: faTimesCircle,
            title: 'Stok Habis',
            variant: 'danger',
            iconBgClass: 'bg-danger/10 text-danger',
            value: props.summary.stok_habis || 0,
            unit: 'Item',
            valueClass: 'text-danger',
        }
    )

    return cards
})
</script>
