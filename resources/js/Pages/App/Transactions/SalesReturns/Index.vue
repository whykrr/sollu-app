<template>
    <MainPage v-feature="$enums.FeatureEnum.SALES_RETURN">
        <template #header>
            <MainPageHeader
                title="Retur Penjualan & Nota Kredit"
                description="Catat retur parsial/penuh atas Penjualan Langsung & Faktur Penjualan dengan disposisi Restock atau Scrap, potong piutang otomatis, dan opsi sinkron kas keluar."
            />
        </template>

        <template #filter>
            <Filter :filters="filters" :outlets="outlets" @create="openForm()" />
        </template>

        <Table
            :headers="headers"
            :data="returns.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="openDetail"
        >
            <template #return_date="{ row }">
                <span>{{ formatDateID(row.return_date) }}</span>
            </template>
            <template #transaction="{ row }">
                <div class="text-xs">
                    <div class="font-medium text-slate-800">
                        {{ row.transaction?.transaction_number || '-' }}
                    </div>
                    <div class="text-[11px] text-slate-500">
                        {{ row.customer?.name || 'Pelanggan Umum' }}
                    </div>
                </div>
            </template>
            <template #outlet="{ row }">
                <span>{{ row.outlet?.name || '-' }}</span>
            </template>
            <template #total_refund_amount="{ row }">
                <div class="text-xs font-semibold tabular-nums text-slate-800">
                    {{ formatIDR(Number(row.total_refund_amount || 0)) }}
                </div>
                <div
                    v-if="Number(row.ar_credit_applied || 0) > 0"
                    class="text-[10px] text-sky-700"
                >
                    Potong AR: {{ formatIDR(Number(row.ar_credit_applied)) }}
                </div>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="getColor('SalesReturnStatus', row.status) || 'badge-gray'"
                >
                    {{ getLabel('SalesReturnStatus', row.status) }}
                </span>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            row.status === $enums.SalesReturnStatus.Draft &&
                            can($enums.PermissionEnum.SALES_RETURN_UPDATE)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Edit</span>
                    </button>
                    <button
                        v-if="
                            row.status === $enums.SalesReturnStatus.PendingApproval &&
                            can($enums.PermissionEnum.SALES_RETURN_VALIDATE)
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        @click="openDetail(row)"
                    >
                        <FontAwesomeIcon :icon="faCheck" />
                        <span>Review</span>
                    </button>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="returns.links"
                :from="returns.from"
                :to="returns.to"
                :total="returns.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { onMounted } from 'vue'
import axios from 'axios'
import { faCheck, faPencil } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import SalesReturnFormPopUp from './Components/SalesReturnFormPopUp.vue'
import SalesReturnDetailPopUp from './Components/SalesReturnDetailPopUp.vue'
import { formatDateID } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'

const props = defineProps({
    returns: { type: Object, default: () => ({ data: [], links: [] }) },
    outlets: { type: Array, default: () => [] },
    paymentMethods: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    requiresSupervision: { type: Boolean, default: false },
    hasCashFlowFeature: { type: Boolean, default: false },
    preselectedTransactionId: { type: String, default: null },
})

const popUpStore = usePopUpStore()
const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()

const headers = [
    { label: 'No. Retur', field: 'return_number', sortable: true },
    { label: 'Tanggal', field: 'return_date', slot: 'return_date', sortable: true, show: 'lg' },
    { label: 'Transaksi Asal', slot: 'transaction', sortable: false },
    { label: 'Outlet', slot: 'outlet', sortable: false, show: 'md' },
    { label: 'Item', field: 'items_count', sortable: false, show: 'xl', align: 'right' },
    { label: 'Total Refund / Kredit', field: 'total_refund_amount', slot: 'total_refund_amount', sortable: true },
    { label: 'Status', field: 'status', slot: 'status', sortable: true },
]

const openForm = async (item = null, initialTransactionId = null) => {
    let docData = null
    if (item?.id) {
        const res = await axios.get(route('transactions.sales-returns.show', item.id))
        docData = res.data?.data || res.data
    }

    popUpStore.open({
        title: docData ? 'Edit Draf Retur Penjualan' : 'Buat Retur Penjualan / Nota Kredit',
        size: '2xl',
        component: SalesReturnFormPopUp,
        props: {
            document: docData,
            outlets: props.outlets,
            paymentMethods: props.paymentMethods,
            requiresSupervision: props.requiresSupervision,
            hasCashFlowFeature: props.hasCashFlowFeature,
            initialTransactionId,
        },
    })
}

const openDetail = async item => {
    if (!item?.id) return
    const res = await axios.get(route('transactions.sales-returns.show', item.id))
    popUpStore.open({
        title: 'Detail Retur Penjualan / Nota Kredit',
        size: 'xl',
        component: SalesReturnDetailPopUp,
        props: {
            document: res.data?.data || res.data,
        },
        events: {
            edit: doc => openForm(doc),
        },
    })
}

onMounted(() => {
    if (
        props.preselectedTransactionId &&
        can(enums.value?.PermissionEnum?.SALES_RETURN_CREATE)
    ) {
        openForm(null, props.preselectedTransactionId)
    }
})

useAutoOpenDocument(id => openDetail({ id }))
</script>
