<template>
    <div class="flex flex-col gap-2 p-2.5 sm:p-3 bg-white rounded-lg border border-slate-200 h-full">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3
                    class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate"
                >
                    <FontAwesomeIcon :icon="faFire" class="text-amber-500 text-xs shrink-0" />
                    <span class="truncate">Produk Terlaris</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    Top 5 produk dengan penjualan terbanyak
                </p>
            </div>
            <CardSourceLink :href="sourceLink" label="Laporan Produk" />
        </div>

        <Table :headers="headers" :data="data" :action="false" @row-click="handleRowClick">
            <template #rank="{ index }">
                <span
                    class="inline-flex items-center justify-center w-5 h-5 rounded-full text-[10px] font-bold"
                    :class="
                        index === 0
                            ? 'bg-amber-100 text-amber-700 font-extrabold'
                            : index === 1
                              ? 'bg-slate-100 text-slate-700'
                              : index === 2
                                ? 'bg-orange-100 text-orange-700'
                                : 'text-neutral-500'
                    "
                >
                    #{{ index + 1 }}
                </span>
            </template>
            <template #total="{ row }">
                <span class="text-xs font-semibold text-neutral-800">{{ row.total }} Terjual</span>
            </template>
            <template #revenue="{ row }">
                <span class="text-xs font-medium text-emerald-700">
                    {{ formatIDR(row.revenue) }}
                </span>
            </template>
        </Table>
    </div>
</template>

<script setup>
import { router } from '@inertiajs/vue3'
import Table from '@/Components/Tables/Table.vue'
import { formatIDR } from '@/Composable/currency-format'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFire } from '@fortawesome/free-solid-svg-icons'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    data: {
        type: Array,
        default: () => [],
    },
    sourceLink: {
        type: String,
        default: null,
    },
})

const headers = [
    { label: '#', field: 'rank', slot: 'rank', width: '36px' },
    { label: 'Nama Produk', field: 'name' },
    { label: 'Terjual', field: 'total', slot: 'total' },
    { label: 'Omset', field: 'revenue', slot: 'revenue' },
]

const handleRowClick = () => {
    if (props.sourceLink) {
        router.visit(props.sourceLink)
    }
}
</script>
