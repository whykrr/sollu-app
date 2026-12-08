<template>
    <div class="flex flex-col gap-2 p-2.5 sm:p-3 bg-white rounded-lg border border-slate-200 h-full">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3
                    class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate"
                >
                    <FontAwesomeIcon :icon="faBoxOpen" class="text-neutral-500 text-xs shrink-0" />
                    <span class="truncate">Produk Belum Terjual</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    Produk aktif tanpa penjualan pada periode terpilih
                </p>
            </div>
            <CardSourceLink :href="sourceLink" label="Laporan Produk" />
        </div>

        <Table :headers="headers" :data="data" :action="false" @row-click="handleRowClick">
            <template #status>
                <span
                    class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-neutral-100 text-neutral-600"
                >
                    0 Penjualan
                </span>
            </template>
        </Table>
    </div>
</template>

<script setup>
import { router } from '@inertiajs/vue3'
import Table from '@/Components/Tables/Table.vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faBoxOpen } from '@fortawesome/free-solid-svg-icons'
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
    { label: 'Nama Produk', field: 'name' },
    { label: 'Status', field: 'status', slot: 'status' },
]

const handleRowClick = () => {
    if (props.sourceLink) {
        router.visit(props.sourceLink)
    }
}
</script>
