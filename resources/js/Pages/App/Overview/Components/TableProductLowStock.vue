<template>
    <div class="flex flex-col gap-2 p-2.5 sm:p-3 bg-white rounded-lg border border-slate-200 h-full">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3
                    class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate"
                >
                    <FontAwesomeIcon
                        :icon="faTriangleExclamation"
                        class="text-amber-500 text-xs shrink-0"
                    />
                    <span class="truncate">Peringatan Stok Rendah</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    Item bahan & produk di bawah batas minimum stok
                </p>
            </div>
            <CardSourceLink :href="sourceLink" label="Kelola Stok" />
        </div>

        <Table :headers="headers" :data="data" :action="false" @row-click="handleRowClick">
            <template #name="{ row }">
                <div class="min-w-0">
                    <span class="text-xs font-medium text-neutral-800 block truncate">
                        {{ row.name }}
                    </span>
                    <span
                        v-if="row.outlet_name"
                        class="text-[10px] text-neutral-400 block truncate"
                    >
                        {{ row.outlet_name }}
                    </span>
                </div>
            </template>
            <template #stock="{ row }">
                <span
                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-rose-50 text-rose-700 border border-rose-200/60 whitespace-nowrap"
                >
                    {{ formatNumberID(row.stock) }} Sisa
                </span>
            </template>
            <template #min_stock="{ row }">
                <span class="text-xs text-neutral-500 whitespace-nowrap">
                    {{ formatNumberID(row.min_stock) }} Min
                </span>
            </template>
        </Table>
    </div>
</template>

<script setup>
import { router } from '@inertiajs/vue3'
import Table from '@/Components/Tables/Table.vue'
import { formatNumberID } from '@/Composable/useNumberFormat'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTriangleExclamation } from '@fortawesome/free-solid-svg-icons'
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
    { label: 'Nama Item', field: 'name', slot: 'name' },
    { label: 'Sisa Stok', field: 'stock', slot: 'stock' },
    { label: 'Batas Min', field: 'min_stock', slot: 'min_stock' },
]

const handleRowClick = () => {
    if (props.sourceLink) {
        router.visit(props.sourceLink)
    }
}
</script>
