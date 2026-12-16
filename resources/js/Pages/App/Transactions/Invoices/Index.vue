<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Faktur Penjualan"
                description="Kelola faktur bertermin, pelacakan piutang jatuh tempo, cicilan, surat jalan, dan persetujuan supervisi."
            />
        </template>

        <template #widgets>
            <InvoiceWidgets :summary="summary" />
        </template>

        <template #filter>
            <Filter :filters="filters" @create="openForm()" @resume-draft="openDraftForm" />
        </template>

        <Table
            :headers="headers"
            :data="transactions.data"
            :action="true"
            :sort="filters.sort || 'created_at'"
            :sort-direction="filters.direction || 'desc'"
            @row-click="openDetail"
        >
            <template #invoice_number="{ row }">
                <div class="flex flex-col">
                    <span class="font-bold text-slate-900 text-xs font-mono">
                        {{ row.invoice?.invoice_number || row.transaction_number }}
                    </span>
                    <span v-if="row.invoice?.customer_po_number" class="text-[10px] text-slate-400">
                        PO: {{ row.invoice.customer_po_number }}
                    </span>
                </div>
            </template>

            <template #invoice_date="{ row }">
                <span class="text-xs text-slate-700">
                    {{ formatDateID(row.invoice?.invoice_date || row.transaction_date) }}
                </span>
            </template>

            <template #due_date="{ row }">
                <div class="flex items-center gap-1.5">
                    <span
                        class="text-xs"
                        :class="isOverdueRow(row) ? 'text-rose-600 font-semibold' : 'text-slate-700'"
                    >
                        {{ formatDateID(row.invoice?.due_date) }}
                    </span>
                    <span v-if="isOverdueRow(row)" class="badge badge-danger text-[10px]">
                        Jatuh Tempo
                    </span>
                </div>
            </template>

            <template #customer="{ row }">
                <div class="flex flex-col">
                    <span class="font-semibold text-slate-800 text-xs">
                        {{ row.customer?.name || 'Pelanggan Umum' }}
                    </span>
                    <span v-if="row.customer?.phone" class="text-[10px] text-slate-400">
                        {{ row.customer.phone }}
                    </span>
                </div>
            </template>

            <template #outlet="{ row }">
                <span class="text-xs text-slate-700">{{ row.outlet?.name || '-' }}</span>
            </template>

            <template #total="{ row }">
                <span class="font-bold text-slate-900 font-mono text-xs">
                    {{ formatCurrency(row.total) }}
                </span>
            </template>

            <template #balance_due="{ row }">
                <span
                    class="font-semibold font-mono text-xs"
                    :class="Number(row.balance_due) > 0 ? 'text-rose-600' : 'text-emerald-700'"
                >
                    {{ formatCurrency(row.balance_due) }}
                </span>
            </template>

            <template #status="{ row }">
                <div class="flex items-center gap-1">
                    <span class="badge" :class="badgeClass('TransactionStatus', row.status)">
                        {{ getLabel('TransactionStatus', row.status) }}
                    </span>
                    <span
                        v-if="row.status === 'completed'"
                        class="badge"
                        :class="badgeClass('TransactionPaymentStatus', row.payment_status)"
                    >
                        {{ getLabel('TransactionPaymentStatus', row.payment_status) }}
                    </span>
                </div>
            </template>

            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            row.status === 'draft' &&
                            can($enums.PermissionEnum?.SALES_INVOICE_UPDATE)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1 cursor-pointer"
                        title="Edit Draf Faktur"
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Edit</span>
                    </button>

                    <button
                        v-if="
                            row.status === 'pending_approval' &&
                            can($enums.PermissionEnum?.SALES_INVOICE_APPROVE)
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1 cursor-pointer"
                        title="Review &amp; Setujui Faktur"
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
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faCheck,
    faPencil,
} from '@fortawesome/free-solid-svg-icons'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import InvoiceWidgets from './Components/InvoiceWidgets.vue'
import InvoiceDetailPopUp from './Components/InvoiceDetailPopUp.vue'
import InvoiceFormPopUp from './Components/InvoiceFormPopUp.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { formatDateID } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { usePopUpStore } from '@/store/popup.js'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'
import axios from 'axios'

const { can, outlets: userOutlets, selectedOutlet } = useAuth()
const { getLabel, getColor } = useEnum()
const popUpStore = usePopUpStore()

defineProps({
    transactions: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    summary: {
        type: Object,
        default: () => ({
            total_billed: 0,
            total_paid: 0,
            total_unpaid: 0,
            total_overdue: 0,
        }),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const hasMultipleOutlets = computed(
    () => Array.isArray(userOutlets?.value) && userOutlets.value.length > 1
)

const headers = computed(() => {
    const cols = [
        { label: 'No. Faktur', field: 'transaction_number', slot: 'invoice_number', sortable: true },
        { label: 'Tgl Faktur', field: 'transaction_date', slot: 'invoice_date', sortable: true },
        { label: 'Jatuh Tempo', field: 'due_date', slot: 'due_date', sortable: false },
        { label: 'Pelanggan', field: 'customer_id', slot: 'customer', sortable: false },
    ]
    if (hasMultipleOutlets.value) {
        cols.push({ label: 'Outlet', field: 'outlet_id', slot: 'outlet', sortable: false, show: 'md' })
    }
    cols.push(
        { label: 'Total', field: 'total', slot: 'total', sortable: true },
        { label: 'Sisa Tagihan', field: 'balance_due', slot: 'balance_due', sortable: true, show: 'md' },
        { label: 'Status', field: 'status', slot: 'status', sortable: true }
    )
    return cols
})

const isOverdueRow = row => {
    if (row.status !== 'completed' || row.payment_status === 'paid' || !row.invoice?.due_date) {
        return false
    }
    return new Date(row.invoice.due_date) < new Date(new Date().toDateString())
}

const badgeClass = (enumName, val) => {
    const color = getColor(enumName, val)
    if (!color) return 'badge-neutral'
    return color.startsWith('badge-') ? color : `badge-${color}`
}

const openForm = (row = null) => {
    if (row?.id) {
        popUpStore.open({
            title: 'Edit Draf Faktur Penjualan',
            component: InvoiceFormPopUp,
            requestKey: `invoice:edit:${row.id}`,
            skeleton: 'form',
            errorTitle: 'Gagal Memuat Draf Faktur',
            props: { transactionId: row.id },
            size: '2xl',
            loader: async ({ signal }) => {
                const res = await axios.get(route('transactions.invoices.show', row.id), { signal })
                const tx = res.data?.data ?? null
                let optionsData = null
                if (tx?.outlet_id) {
                    const optRes = await axios.get(route('transactions.invoices.form-options'), {
                        params: { outlet_id: tx.outlet_id },
                        signal,
                    })
                    optionsData = optRes.data?.data || {}
                }
                return {
                    props: {
                        initialData: tx,
                        initialOptions: optionsData,
                    },
                }
            },
        })
        return
    }

    const defaultOutletId = selectedOutlet.value?.id || ''
    popUpStore.open({
        title: 'Faktur Penjualan Baru',
        component: InvoiceFormPopUp,
        requestKey: 'invoice:create',
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Formulir Faktur',
        props: { transactionId: null },
        size: '2xl',
        loader: defaultOutletId
            ? async ({ signal }) => {
                  const optRes = await axios.get(route('transactions.invoices.form-options'), {
                      params: { outlet_id: defaultOutletId },
                      signal,
                  })
                  return {
                      props: {
                          initialOptions: optRes.data?.data || {},
                      },
                  }
              }
            : undefined,
    })
}

const openDraftForm = draft => {
    const outletId = draft?.payload?.outlet_id || draft?.outlet_id || selectedOutlet.value?.id || ''
    popUpStore.open({
        title: 'Lanjutkan Draf Faktur Penjualan',
        subTitle: draft?.title || undefined,
        component: InvoiceFormPopUp,
        requestKey: `invoice:draft:${draft?.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Draf Faktur',
        props: { transactionId: null, initialDraft: draft },
        size: '2xl',
        loader: outletId
            ? async ({ signal }) => {
                  const optRes = await axios.get(route('transactions.invoices.form-options'), {
                      params: { outlet_id: outletId },
                      signal,
                  })
                  return {
                      props: {
                          initialOptions: optRes.data?.data || {},
                      },
                  }
              }
            : undefined,
    })
}

useModuleDraftResume({
    documentType: 'sales_invoice',
    onOpenDraft: openDraftForm,
})

const openDetail = row => {
    if (!row?.id) return
    popUpStore.open({
        title: 'Detail Faktur Penjualan',
        component: InvoiceDetailPopUp,
        requestKey: `invoice:detail:${row.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Rincian Faktur',
        props: { transactionId: row.id },
        size: 'xl',
        loader: async ({ signal }) => {
            const res = await axios.get(route('transactions.invoices.show', row.id), { signal })
            return {
                props: { initialData: res.data?.data || null },
            }
        },
    })
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
