<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Penjualan Langsung"
                description="Pantau riwayat transaksi penjualan langsung dari aplikasi kasir di seluruh outlet."
            />
        </template>

        <template #filter>
            <Filter :filters="filters" />
        </template>

        <Table
            :headers="headers"
            :data="transactions.data"
            :sort="filters.sort || params?.sort"
            :sort-direction="filters.direction || params?.direction"
            @row-click="openDetail"
        >
            <template #transaction_date="{ item }">
                <span class="text-xs text-slate-700 font-medium">
                    {{ formatDateTimeSimple(item.transaction_date || item.created_at) }}
                </span>
            </template>

            <template #transaction_number="{ item }">
                <span class="font-bold text-slate-900 text-xs font-mono">
                    {{ item.transaction_number }}
                </span>
            </template>

            <template #outlet="{ item }">
                <span class="text-xs text-slate-800 font-medium">
                    {{ item.outlet?.name || '-' }}
                </span>
            </template>

            <template #cashier="{ item }">
                <div class="flex flex-col">
                    <span class="font-medium text-slate-800 text-xs">
                        {{ item.shift?.user?.name || item.creator?.name || '-' }}
                    </span>
                    <span v-if="item.shift?.shift_number" class="text-[10px] text-slate-500">
                        {{ item.shift.shift_number }}
                    </span>
                </div>
            </template>

            <template #type="{ item }">
                <span class="badge text-[10px]" :class="getTypeBadgeClass(item.type)">
                    {{ getLabel('TransactionTypeEnum', item.type) }}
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

            <template #total="{ item }">
                <span class="font-bold text-slate-900 font-mono text-xs">
                    {{ formatCurrency(item.total) }}
                </span>
            </template>

            <template #status="{ item }">
                <span class="badge" :class="getStatusBadgeClass(item.status)">
                    {{ getLabel('TransactionStatus', item.status) }}
                </span>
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
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import DirectSaleDetailPopUp from './Components/DirectSaleDetailPopUp.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { usePopUpStore } from '@/store/popup'
import axios from 'axios'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'

const { outlets: userOutlets } = useAuth()
const { getLabel, getColor } = useEnum()
const popUpStore = usePopUpStore()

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

const getTypeBadgeClass = type => {
    const color = getColor('TransactionTypeEnum', type)
    if (!color) return 'badge-neutral'
    return color.startsWith('badge-') ? color : `badge-${color}`
}

const getStatusBadgeClass = status => {
    const color = getColor('TransactionStatus', status)
    if (!color) return 'badge-neutral'
    return color.startsWith('badge-') ? color : `badge-${color}`
}

const headers = computed(() => {
    const list = [
        {
            label: 'Tanggal',
            field: 'transaction_date',
            slot: 'transaction_date',
            sortable: true,
        },
        {
            label: 'No. Transaksi',
            field: 'transaction_number',
            slot: 'transaction_number',
            sortable: false,
        },
    ]

    if (hasMultipleOutlets.value) {
        list.push({ label: 'Outlet', slot: 'outlet', sortable: false })
    }

    list.push(
        { label: 'Kasir', slot: 'cashier', sortable: false },
        { label: 'Tipe', field: 'type', slot: 'type', sortable: true },
        { label: 'Pelanggan', slot: 'customer', sortable: false },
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

const openDetail = row => {
    if (!row?.id) return
    popUpStore.open({
        title: 'Detail Penjualan Langsung',
        subTitle: row.transaction_number ? `#${row.transaction_number}` : undefined,
        component: DirectSaleDetailPopUp,
        size: 'lg',
        requestKey: `direct-sale:detail:${row.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Transaksi',
        props: {
            transactionId: row.id,
        },
        loader: async ({ signal }) => {
            const response = await axios.get(route('transactions.direct-sales.show', row.id), {
                signal,
            })
            const data = response.data?.data ?? response.data
            return {
                props: { initialData: data },
                subTitle: data?.transaction_number ? `#${data.transaction_number}` : undefined,
            }
        },
    })
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
