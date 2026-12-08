<template>
    <div class="grid grid-cols-2 gap-2" :class="showCostWidget ? 'lg:grid-cols-4' : 'lg:grid-cols-3'">
        <WidgetMini :icon="faBox" title="Total Produk" variant="main">
            {{ summary.total_item || 0 }}
            <span class="text-xs font-normal text-neutral-500 ml-1">Barang</span>
        </WidgetMini>

        <WidgetMini
            v-if="showCostWidget"
            :icon="faMoneyBillWave"
            title="Total Nilai Stok"
            variant="success"
        >
            Rp {{ (summary.total_nilai_stok || 0).toLocaleString('id-ID') }}
        </WidgetMini>

        <WidgetMini
            :icon="faExclamationTriangle"
            title="Stok Menipis"
            variant="amber"
            value-class="text-amber-600"
        >
            {{ summary.stok_menipis || 0 }}
            <span class="text-xs font-normal text-neutral-500 ml-1">Item</span>
        </WidgetMini>

        <WidgetMini
            :icon="faTimesCircle"
            title="Stok Habis"
            variant="danger"
            value-class="text-danger"
        >
            {{ summary.stok_habis || 0 }}
            <span class="text-xs font-normal text-neutral-500 ml-1">Item</span>
        </WidgetMini>
    </div>
</template>

<script setup>
import { computed } from 'vue'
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
    () => props.canViewCost && can(enums.PermissionEnum?.INVENTORY_VIEW_COST)
)
</script>
