<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Kas &amp; Arus Kas"
                description="Catat pemasukan dan pengeluaran operasional di luar penjualan serta pantau mutasi kas dari shift kasir."
            />
        </template>

        <template #widgets>
            <CashFlowWidgets :summary="summary" />
        </template>

        <template #filter>
            <Filter
                :filters="filters"
                :categories="categories"
                @create="openForm()"
                @manage-categories="openCategoryManager()"
                @resume-draft="openDraftForm"
            />
        </template>

        <Table
            :headers="headers"
            :data="entries.data"
            :action="true"
            :sort="filters.sort || 'transaction_date'"
            :sort-direction="filters.direction || 'desc'"
            @row-click="openDetail"
        >
            <template #transaction_date="{ row }">
                <span class="text-xs text-slate-700">
                    {{ formatDateTimeSimple(row.transaction_date) }}
                </span>
            </template>

            <template #reference_number="{ row }">
                <div class="flex flex-col">
                    <span class="font-mono font-bold text-slate-900 text-xs">
                        {{ row.reference_number }}
                    </span>
                    <span class="text-[10px] text-slate-400">
                        {{ getLabel('CashFlowSourceEnum', row.source) }}
                    </span>
                </div>
            </template>

            <template #category="{ row }">
                <div class="flex flex-col">
                    <span class="font-medium text-slate-800 text-xs">{{ row.category_name }}</span>
                    <span v-if="row.description" class="text-[10px] text-slate-400 max-w-[220px] truncate">
                        {{ row.description }}
                    </span>
                </div>
            </template>

            <template #outlet="{ row }">
                <span class="text-xs text-slate-700">{{ row.outlet_name || '-' }}</span>
            </template>

            <template #payment_method="{ row }">
                <span class="text-xs text-slate-700">{{ row.payment_method_name || 'Tunai' }}</span>
            </template>

            <template #amount="{ row }">
                <span
                    class="font-bold font-mono text-xs"
                    :class="row.type === 'cash_in' ? 'text-emerald-700' : 'text-rose-600'"
                >
                    {{ row.type === 'cash_in' ? '+' : '-' }}
                    {{ formatCurrency(row.amount) }}
                </span>
            </template>

            <template #status="{ row }">
                <span class="badge" :class="badgeClass('CashFlowStatusEnum', row.status)">
                    {{ getLabel('CashFlowStatusEnum', row.status) }}
                </span>
            </template>

            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            row.source === 'manual' &&
                            row.status === 'draft' &&
                            can($enums.PermissionEnum?.CASH_FLOW_UPDATE)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1 cursor-pointer"
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Edit</span>
                    </button>

                    <button
                        v-if="
                            row.source === 'manual' &&
                            row.status === 'pending_approval' &&
                            can($enums.PermissionEnum?.CASH_FLOW_APPROVE)
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1 cursor-pointer"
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
                :links="entries.links"
                :from="entries.from"
                :to="entries.to"
                :total="entries.total"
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
import ShiftDetailPopUp from '../Shifts/Components/ShiftDetailPopUp.vue'
import CashCategoryManagerPopUp from './Components/CashCategoryManagerPopUp.vue'
import CashFlowWidgets from './Components/CashFlowWidgets.vue'
import CashTransactionDetailPopUp from './Components/CashTransactionDetailPopUp.vue'
import CashTransactionFormPopUp from './Components/CashTransactionFormPopUp.vue'
import Filter from './Components/Filter.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { usePopUpStore } from '@/store/popup.js'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'
import axios from 'axios'

const { can, outlets: userOutlets, selectedOutlet } = useAuth()
const { getLabel, getColor } = useEnum()
const popUpStore = usePopUpStore()

defineProps({
    entries: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    summary: {
        type: Object,
        default: () => ({
            total_cash_in: 0,
            total_cash_out: 0,
            net_cash_flow: 0,
            pending_count: 0,
        }),
    },
    categories: {
        type: Array,
        default: () => [],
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
        { label: 'Tanggal', field: 'transaction_date', slot: 'transaction_date', sortable: true },
        { label: 'No. Referensi', field: 'reference_number', slot: 'reference_number', sortable: true },
        { label: 'Kategori & Keterangan', field: 'category_name', slot: 'category', sortable: false },
    ]
    if (hasMultipleOutlets.value) {
        cols.push({ label: 'Outlet', field: 'outlet_id', slot: 'outlet', sortable: false, show: 'md' })
    }
    cols.push(
        { label: 'Sumber Dana', field: 'payment_method_name', slot: 'payment_method', sortable: false, show: 'md' },
        { label: 'Nominal', field: 'amount', slot: 'amount', sortable: true },
        { label: 'Status', field: 'status', slot: 'status', sortable: true }
    )
    return cols
})

const badgeClass = (enumName, val) => {
    const color = getColor(enumName, val)
    if (!color) return 'badge-neutral'
    return color.startsWith('badge-') ? color : `badge-${color}`
}

const openDraftForm = draft => {
    const outletId = draft?.payload?.outlet_id || draft?.outlet_id || selectedOutlet.value?.id || ''
    popUpStore.open({
        title: 'Lanjutkan Draf Transaksi Kas',
        subTitle: draft?.title || undefined,
        component: CashTransactionFormPopUp,
        requestKey: `cash-flow:draft:${draft?.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Draf Transaksi Kas',
        props: { cashTransactionId: null, initialDraft: draft },
        size: 'lg',
        loader: outletId
            ? async ({ signal }) => {
                  const optRes = await axios.get(route('transactions.cash-flows.form-options'), {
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
    documentType: 'cash_flow',
    onOpenDraft: openDraftForm,
})

const openForm = (row = null) => {
    if (row?.id) {
        popUpStore.open({
            title: 'Edit Transaksi Kas',
            component: CashTransactionFormPopUp,
            requestKey: `cash-flow:edit:${row.id}`,
            skeleton: 'form',
            errorTitle: 'Gagal Memuat Transaksi Kas',
            props: { cashTransactionId: row.id },
            size: 'lg',
            loader: async ({ signal }) => {
                const res = await axios.get(route('transactions.cash-flows.show', row.id), {
                    signal,
                })
                const tx = res.data?.data ?? null
                let optionsData = null
                if (tx?.outlet_id) {
                    const optRes = await axios.get(route('transactions.cash-flows.form-options'), {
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
        title: 'Catat Kas Masuk / Keluar',
        component: CashTransactionFormPopUp,
        requestKey: 'cash-flow:create',
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Formulir Kas',
        props: { cashTransactionId: null },
        size: 'lg',
        loader: defaultOutletId
            ? async ({ signal }) => {
                  const optRes = await axios.get(route('transactions.cash-flows.form-options'), {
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

const openCategoryManager = () => {
    popUpStore.open({
        title: 'Kelola Kategori Kas',
        component: CashCategoryManagerPopUp,
        requestKey: 'cash-flow:categories',
        skeleton: 'table',
        errorTitle: 'Gagal Memuat Kategori Kas',
        size: 'lg',
        loader: async ({ signal }) => {
            const res = await axios.get(route('transactions.cash-flows.categories.index'), {
                signal,
            })
            return {
                props: { initialCategories: res.data?.data || [] },
            }
        },
    })
}

const openDetail = row => {
    if (row.source !== 'manual' && row.shift_id) {
        popUpStore.open({
            title: 'Rincian Shift Kasir',
            component: ShiftDetailPopUp,
            requestKey: `shift:detail:${row.shift_id}`,
            skeleton: 'detail',
            errorTitle: 'Gagal Memuat Rincian Shift',
            props: { shiftId: row.shift_id },
            size: 'xl',
            loader: async ({ signal }) => {
                const response = await axios.get(route('transactions.shifts.show', row.shift_id), {
                    headers: { Accept: 'application/json' },
                    signal,
                })
                const data = response.data?.data || response.data?.shift || response.data
                return {
                    props: { initialData: data },
                    subTitle: data?.shift_number ? `Shift #${data.shift_number}` : undefined,
                }
            },
        })
        return
    }

    popUpStore.open({
        title: 'Detail Transaksi Kas',
        component: CashTransactionDetailPopUp,
        requestKey: `cash-flow:detail:${row.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Transaksi Kas',
        props: { cashTransactionId: row.id },
        size: 'lg',
        loader: async ({ signal }) => {
            const res = await axios.get(route('transactions.cash-flows.show', row.id), { signal })
            return {
                props: { initialData: res.data?.data || null },
            }
        },
    })
}
</script>
