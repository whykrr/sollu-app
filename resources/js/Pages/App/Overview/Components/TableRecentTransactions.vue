<template>
    <div class="flex flex-col gap-2 p-2.5 sm:p-3 bg-white rounded-lg border border-slate-200 h-full">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3
                    class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate"
                >
                    <FontAwesomeIcon :icon="faReceipt" class="text-main text-xs shrink-0" />
                    <span class="truncate">Transaksi Terbaru</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    5 aktivitas transaksi terakhir pada periode & outlet terpilih
                </p>
            </div>
            <CardSourceLink :href="primaryLink" label="Semua Transaksi" />
        </div>

        <Table :headers="headers" :data="data" :action="false" @row-click="handleRowClick">
            <template #transaction_number="{ row }">
                <div class="min-w-0">
                    <span class="text-xs font-semibold text-neutral-800 block truncate">
                        {{ row.transaction_number }}
                    </span>
                    <span class="text-[10px] text-neutral-400 block truncate">
                        {{ row.outlet_name }} · {{ row.time_label }}
                    </span>
                </div>
            </template>

            <template #channel="{ row }">
                <span
                    class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold border whitespace-nowrap"
                    :class="
                        row.channel === 'wholesale'
                            ? 'bg-violet-50 text-violet-700 border-violet-200'
                            : 'bg-sky-50 text-sky-700 border-sky-200'
                    "
                >
                    {{ row.channel_label }}
                </span>
            </template>

            <template #customer="{ row }">
                <span class="text-xs text-neutral-600 truncate block max-w-[140px]">
                    {{ row.customer_name || row.cashier_name || 'Umum' }}
                </span>
            </template>

            <template #total="{ row }">
                <div class="text-right">
                    <span class="text-xs font-bold text-neutral-800 block whitespace-nowrap">
                        {{ formatIDR(row.total || 0) }}
                    </span>
                    <span
                        v-if="row.status === 'pending_approval'"
                        class="text-[10px] font-semibold text-amber-600 block"
                    >
                        Menunggu Approval
                    </span>
                </div>
            </template>
        </Table>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { router } from '@inertiajs/vue3'
import Table from '@/Components/Tables/Table.vue'
import { formatIDR } from '@/Composable/currency-format'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faReceipt } from '@fortawesome/free-solid-svg-icons'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    data: {
        type: Array,
        default: () => [],
    },
    posLink: {
        type: String,
        default: null,
    },
    invoiceLink: {
        type: String,
        default: null,
    },
})

const primaryLink = computed(() => props.posLink || props.invoiceLink || null)

const headers = [
    { label: 'No. Transaksi', field: 'transaction_number', slot: 'transaction_number' },
    { label: 'Channel', field: 'channel', slot: 'channel' },
    { label: 'Pelanggan / Kasir', field: 'customer', slot: 'customer', show: 'md' },
    { label: 'Total', field: 'total', slot: 'total' },
]

const handleRowClick = row => {
    const targetHref = row?.channel === 'wholesale' ? props.invoiceLink : props.posLink
    if (targetHref) {
        router.visit(targetHref)
    }
}
</script>
