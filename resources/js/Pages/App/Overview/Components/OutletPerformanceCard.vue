<template>
    <div
        v-if="outlets.length > 0"
        class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col gap-2 h-full"
    >
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3
                    class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate"
                >
                    <FontAwesomeIcon :icon="faStore" class="text-main text-xs shrink-0" />
                    <span class="truncate">Performa Cabang</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    Kontribusi net omset & transaksi antar outlet (klik untuk filter cabang)
                </p>
            </div>
            <CardSourceLink :href="sourceLink" label="Laporan" />
        </div>

        <div class="flex flex-col gap-1.5 flex-1">
            <button
                v-for="(row, index) in outlets"
                :key="row.outlet_id"
                type="button"
                class="w-full text-left p-2 rounded-md border border-slate-200/80 bg-slate-50/70 hover:bg-main/5 hover:border-main/30 transition-colors cursor-pointer"
                @click="$emit('select-outlet', row.outlet_id)"
            >
                <div class="flex items-center justify-between gap-2 text-xs">
                    <div class="flex items-center gap-1.5 min-w-0">
                        <span
                            class="inline-flex items-center justify-center w-4 h-4 rounded-full text-[10px] font-bold shrink-0"
                            :class="
                                index === 0
                                    ? 'bg-amber-100 text-amber-700'
                                    : index === 1
                                      ? 'bg-slate-200 text-slate-700'
                                      : 'bg-slate-100 text-neutral-500'
                            "
                        >
                            {{ index + 1 }}
                        </span>
                        <span class="font-semibold text-neutral-800 truncate">
                            {{ row.outlet_name }}
                        </span>
                    </div>
                    <div class="text-right shrink-0">
                        <span class="font-bold text-neutral-900">
                            {{ formatIDR(row.net_sales || 0) }}
                        </span>
                        <span class="text-[10px] text-neutral-500 ml-1">
                            ({{ row.contribution_pct || 0 }}%)
                        </span>
                    </div>
                </div>
                <div class="mt-1.5 flex items-center gap-2">
                    <div class="flex-1 h-1.5 rounded-full bg-slate-200 overflow-hidden">
                        <div
                            class="h-full bg-main rounded-full transition-all duration-300"
                            :style="{ width: `${Math.min(100, row.contribution_pct || 0)}%` }"
                        />
                    </div>
                    <span class="text-[10px] text-neutral-500 shrink-0">
                        {{ row.total_transactions || 0 }} trx · AOV {{ formatIDR(row.aov || 0) }}
                    </span>
                </div>
            </button>
        </div>
    </div>
</template>

<script setup>
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faStore } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import CardSourceLink from './CardSourceLink.vue'

defineProps({
    outlets: {
        type: Array,
        default: () => [],
    },
    sourceLink: {
        type: String,
        default: null,
    },
})

defineEmits(['select-outlet'])
</script>
