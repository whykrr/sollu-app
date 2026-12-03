<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Faktur Penjualan"
                description="Kelola draf pesanan, persetujuan, penerbitan faktur komersial, dan piutang pelanggan."
            />
        </template>

        <template #filter>
            <Filter
                :filters="filters"
                :can-create="can('transaction.create')"
                @create="openCreate"
            />
        </template>

        <Table
            :headers="headers"
            :data="transactions.data"
            :action="true"
            :sort="filters.sort || params?.sort"
            :sort-direction="filters.direction || params?.direction"
            @row-click="handleRowClick"
        >
            <template #transaction_date="{ item }">
                <span class="text-xs text-slate-700 font-medium">
                    {{ formatDateTimeSimple(item.transaction_date || item.created_at) }}
                </span>
            </template>

            <template #numbers="{ item }">
                <div class="flex flex-col">
                    <span class="font-bold text-slate-900 text-xs font-mono">
                        {{ item.invoice?.invoice_number || item.transaction_number }}
                    </span>
                    <span
                        v-if="item.invoice?.invoice_number"
                        class="text-[10px] text-slate-500 font-mono"
                    >
                        {{ item.transaction_number }}
                    </span>
                </div>
            </template>

            <template #outlet="{ item }">
                <span class="text-xs text-slate-800 font-medium">
                    {{ item.outlet?.name || '-' }}
                </span>
            </template>

            <template #customer="{ item }">
                <div class="flex flex-col">
                    <span class="font-semibold text-slate-800 text-xs">
                        {{ item.customer?.name || 'Pelanggan Umum' }}
                    </span>
                    <span v-if="item.customer?.phone" class="text-[10px] text-slate-500">
                        {{ item.customer.phone }}
                    </span>
                </div>
            </template>

            <template #due_date="{ item }">
                <div class="flex flex-col text-xs">
                    <span
                        v-if="item.invoice?.payment_term === 'credit' && item.invoice?.due_date"
                        class="font-medium"
                        :class="isOverdue(item) ? 'text-danger font-semibold' : 'text-slate-700'"
                    >
                        {{ formatDateID(item.invoice.due_date) }}
                    </span>
                    <span
                        v-else-if="item.invoice?.payment_term === 'cash'"
                        class="text-slate-500"
                    >
                        Tunai
                    </span>
                    <span v-else class="text-slate-400">-</span>
                </div>
            </template>

            <template #total="{ item }">
                <div class="flex flex-col">
                    <span class="font-bold text-slate-900 font-mono text-xs">
                        {{ formatCurrency(item.total) }}
                    </span>
                    <span
                        v-if="
                            Number(item.balance_due) > 0 &&
                            item.status !== 'draft' &&
                            item.status !== 'cancelled'
                        "
                        class="text-[10px] text-amber-700 font-mono"
                    >
                        Sisa: {{ formatCurrency(item.balance_due) }}
                    </span>
                </div>
            </template>

            <template #status="{ item }">
                <span class="badge" :class="getStatusBadgeClass(item.status)">
                    {{ getLabel('TransactionStatus', item.status) }}
                </span>
            </template>

            <template #actions="{ item }">
                <div class="flex items-center gap-1.5" @click.stop>
                    <template
                        v-if="
                            item.status === 'pending_approval' &&
                            can('transaction.validation_supervision')
                        "
                    >
                        <button
                            type="button"
                            class="btn btn-outline-success btn-sm !h-[26px] !px-2 text-[11px] inline-flex items-center gap-1 cursor-pointer"
                            title="Setujui Faktur"
                            @click="handleApprove(item)"
                        >
                            <FontAwesomeIcon :icon="faCheck" />
                            <span>Setujui</span>
                        </button>
                        <button
                            type="button"
                            class="btn btn-outline-danger btn-sm !h-[26px] !px-2 text-[11px] inline-flex items-center gap-1 cursor-pointer"
                            title="Tolak Faktur"
                            @click="handleReject(item)"
                        >
                            <FontAwesomeIcon :icon="faXmark" />
                            <span>Tolak</span>
                        </button>
                    </template>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="transactions.links"
                :from="transactions.from"
                :to="transactions.to"
                :total="transactions.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed } from 'vue'
import { router } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faCheck, faXmark } from '@fortawesome/free-solid-svg-icons'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import InvoiceFormPopUp from './Components/InvoiceFormPopUp.vue'
import InvoiceDetailPopUp from './Components/InvoiceDetailPopUp.vue'
import { formatDateID, formatDateTimeSimple } from '@/Composable/date.js'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { usePopUpStore } from '@/store/popup'
import { useModalStore, useToastStore } from '@/store/notification'

const { can, outlets: userOutlets } = useAuth()
const { getLabel, getColor } = useEnum()
const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const toastStore = useToastStore()

const getStatusBadgeClass = status => {
    const color = getColor('TransactionStatus', status)
    if (!color) return 'badge-neutral'
    return color.startsWith('badge-') ? color : `badge-${color}`
}

const isOverdue = item => {
    if (!item.invoice?.due_date || Number(item.balance_due) <= 0) return false
    if (item.status === 'cancelled' || item.status === 'void' || item.status === 'draft') {
        return false
    }
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    return new Date(item.invoice.due_date) < today
}

defineProps({
    transactions: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
    params: {
        type: Object,
        default: () => ({}),
    },
    outlets: {
        type: Array,
        default: () => [],
    },
})

const hasMultipleOutlets = computed(() => {
    return Array.isArray(userOutlets?.value) && userOutlets.value.length > 1
})

const headers = computed(() => {
    const list = [
        {
            label: 'Tanggal',
            field: 'transaction_date',
            slot: 'transaction_date',
            sortable: true,
        },
        { label: 'No. Faktur / Transaksi', slot: 'numbers', sortable: false },
    ]

    if (hasMultipleOutlets.value) {
        list.push({ label: 'Outlet', slot: 'outlet', sortable: false })
    }

    list.push(
        { label: 'Pelanggan', slot: 'customer', sortable: false },
        { label: 'Jatuh Tempo', slot: 'due_date', sortable: false },
        { label: 'Total', field: 'total', slot: 'total', sortable: true },
        {
            label: 'Status',
            field: 'status',
            slot: 'status',
            sortable: true,
        }
    )

    return list
})

const handleRowClick = row => {
    if (row.status === 'draft') {
        openEditDraft(row)
    } else {
        openDetail(row)
    }
}

const openEditDraft = row => {
    popUpStore.open({
        title: 'Edit Draf Faktur Penjualan',
        component: InvoiceFormPopUp,
        size: 'xl',
        props: {
            transactionId: row.id,
        },
    })
}

const openDetail = row => {
    popUpStore.open({
        title: 'Detail Faktur Penjualan',
        component: InvoiceDetailPopUp,
        size: 'lg',
        props: {
            transactionId: row.id,
        },
    })
}

const openCreate = () => {
    popUpStore.open({
        title: 'Faktur Penjualan Baru',
        component: InvoiceFormPopUp,
        size: 'xl',
        props: {},
    })
}

const handleApprove = row => {
    modalStore.confirm({
        title: 'Konfirmasi Persetujuan Faktur',
        message: `Apakah Anda yakin ingin menyetujui pesanan ${row.transaction_number}? Faktur resmi akan diterbitkan dan pesanan diselesaikan.`,
        type: 'warning',
        confirmText: 'Ya, Setujui & Terbitkan',
        cancelText: 'Batal',
        onConfirm: () => {
            router.post(
                route('sales.invoices.approve', row.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        toastStore.success('Faktur penjualan berhasil disetujui.')
                    },
                }
            )
        },
    })
}

const handleReject = row => {
    modalStore.confirm({
        title: 'Konfirmasi Tolak Faktur',
        message: `Apakah Anda yakin ingin menolak pesanan ${row.transaction_number}?`,
        type: 'danger',
        confirmText: 'Ya, Tolak',
        cancelText: 'Batal',
        onConfirm: () => {
            router.post(
                route('sales.invoices.reject', row.id),
                { reason: 'Ditolak via antrean persetujuan' },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        toastStore.success('Faktur penjualan telah ditolak.')
                    },
                }
            )
        },
    })
}
</script>
