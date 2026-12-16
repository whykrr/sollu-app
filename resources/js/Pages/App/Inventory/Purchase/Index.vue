<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Pembelian"
                description="Kelola pesanan pembelian barang ke pemasok dan pantau status penerimaan stok tokomu"
            />
        </template>

        <template #filter>
            <PurchaseFilter
                :params="params || filters"
                :suppliers="suppliers"
                :outlets="outlets"
                @create="openForm('po')"
                @create-direct="openForm('direct')"
                @export-csv="handleExportCsv"
                @resume-draft="openDraftForm"
            />
        </template>

        <Table
            :headers="headers"
            :data="purchases.data"
            :action="true"
            :sort="params?.sort ?? 'created_at'"
            :sort-direction="params?.direction ?? 'desc'"
            @row-click="openDetail"
        >
            <template #po_number="{ row }">
                <div class="font-bold text-xs text-slate-800">{{ row.po_number }}</div>
                <div v-if="row.reference_number" class="text-[11px] text-slate-400">
                    Ref: {{ row.reference_number }}
                </div>
            </template>
            <template #order_date="{ row }">
                {{ formatDateID(row.order_date || row.created_at) }}
            </template>
            <template #supplier="{ row }">
                <span class="font-medium text-slate-800">{{ row.supplier?.name || '-' }}</span>
            </template>
            <template #outlet="{ row }">
                <span class="text-slate-600">{{ row.outlet?.name || '-' }}</span>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="$enums.PurchaseOrderStatus._meta[row.status]?.color || 'badge-gray'"
                >
                    {{ $enums.PurchaseOrderStatus._meta[row.status]?.label || row.status }}
                </span>
            </template>
            <template #total_amount="{ row }">
                <span class="font-semibold text-slate-800">
                    {{ formatCurrency(row.total_amount) }}
                </span>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <!-- Ajukan / Pesan PO (Draft -> PendingApproval / Ordered) -->
                    <button
                        v-if="row.status === $enums.PurchaseOrderStatus.Draft"
                        v-can="$enums.PermissionEnum.PURCHASE_UPDATE"
                        type="button"
                        class="btn btn-highlight-success btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        :title="
                            supervisionEnabled
                                ? 'Ajukan PO untuk persetujuan supervisor'
                                : 'Tandai sebagai Dipesan'
                        "
                        @click="confirmSubmit(row)"
                    >
                        <FontAwesomeIcon :icon="faCheck" />
                        <span>{{ supervisionEnabled ? 'Ajukan' : 'Pesan' }}</span>
                    </button>

                    <!-- Tinjau Pengajuan PO (PendingApproval -> Approve / Reject di Detail) -->
                    <button
                        v-if="row.status === $enums.PurchaseOrderStatus.PendingApproval"
                        v-can="$enums.PermissionEnum.PURCHASE_VALIDATE"
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Tinjau & validasi pengajuan PO"
                        @click="openDetail(row)"
                    >
                        <FontAwesomeIcon :icon="faClipboardCheck" />
                        <span>Tinjau</span>
                    </button>

                    <!-- Revisi PO Ditolak -->
                    <button
                        v-if="row.status === $enums.PurchaseOrderStatus.Rejected"
                        v-can="$enums.PermissionEnum.PURCHASE_UPDATE"
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Revisi PO yang ditolak"
                        @click="openForm('po', row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Revisi</span>
                    </button>

                    <!-- Terima Barang (Ordered / PartialReceived) -->
                    <button
                        v-if="
                            row.status === $enums.PurchaseOrderStatus.Ordered ||
                            row.status === $enums.PurchaseOrderStatus.PartialReceived
                        "
                        v-can="$enums.PermissionEnum.PURCHASE_UPDATE"
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Terima Barang Masuk"
                        @click="openReceive(row)"
                    >
                        <FontAwesomeIcon :icon="faBoxOpen" />
                        <span>Terima</span>
                    </button>

                    <!-- Edit Draf PO -->
                    <button
                        v-if="row.status === $enums.PurchaseOrderStatus.Draft"
                        v-can="$enums.PermissionEnum.PURCHASE_UPDATE"
                        type="button"
                        class="btn btn-flat btn-sm text-slate-600 hover:text-slate-800 h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Edit Draf"
                        @click="openForm('po', row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Edit</span>
                    </button>

                    <!-- Hapus Draf / Ditolak PO -->
                    <button
                        v-if="
                            row.status === $enums.PurchaseOrderStatus.Draft ||
                            row.status === $enums.PurchaseOrderStatus.Rejected
                        "
                        v-can="$enums.PermissionEnum.PURCHASE_DELETE"
                        type="button"
                        class="btn btn-flat btn-sm text-danger h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Hapus Dokumen"
                        @click="confirmDelete(row)"
                    >
                        <FontAwesomeIcon :icon="faTrash" />
                        <span>Hapus</span>
                    </button>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination :meta="purchases.meta || purchases" />
        </template>
    </MainPage>
</template>

<script setup>
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import {
    faPencil,
    faTrash,
    faBoxOpen,
    faCheck,
    faClipboardCheck,
} from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { useModalStore } from '@/store/notification'
import { useToastStore } from '@/store/toast'
import { usePopUpStore } from '@/store/popup'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'
import { formatDateID } from '@/Composable/date.js'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Form from './Components/Form.vue'
import Receive from './Components/Receive.vue'
import Detail from './Components/Detail.vue'
import ReturnFormPopUp from './Components/ReturnFormPopUp.vue'
import PurchaseFilter from './Components/PurchaseFilter.vue'

const modalStore = useModalStore()
const toastStore = useToastStore()
const popUpStore = usePopUpStore()

const props = defineProps({
    purchases: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    suppliers: {
        type: Array,
        default: () => [],
    },
    outlets: {
        type: Array,
        default: () => [],
    },
    uoms: {
        type: Array,
        default: () => [],
    },
    params: {
        type: Object,
        default: () => ({}),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
    supervisionEnabled: {
        type: Boolean,
        default: false,
    },
    receiveSodEnabled: {
        type: Boolean,
        default: false,
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
})

const headers = [
    { label: 'Nomor PO', field: 'po_number', slot: 'po_number', sortable: true },
    {
        label: 'Tanggal',
        field: 'order_date',
        slot: 'order_date',
        sortable: true,
    },
    { label: 'Supplier / Pemasok', slot: 'supplier', sortable: false },
    { label: 'Outlet Tujuan', slot: 'outlet', sortable: false },
    {
        label: 'Total Pembelian',
        field: 'total_amount',
        slot: 'total_amount',
        sortable: true,
    },
    { label: 'Status', field: 'status', slot: 'status', sortable: true },
]

const formatCurrency = value => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(value || 0)
}

const hasFullPurchaseDetail = item => Boolean(item && Array.isArray(item.items))

const loadPurchaseDetail = async (id, signal) => {
    const response = await axios.get(route('inventory.purchases.show', id), { signal })
    return response.data?.data ?? response.data
}

const openForm = (mode = 'po', item = null) => {
    if (item?.id) {
        const hasFullData = hasFullPurchaseDetail(item)
        popUpStore.open({
            title: 'Edit Pembelian',
            subTitle: item.po_number ? `#${item.po_number}` : undefined,
            size: '2xl',
            component: Form,
            requestKey: `purchase:edit:${item.id}`,
            skeleton: 'form',
            errorTitle: 'Gagal Memuat Data Pembelian',
            props: {
                purchase: hasFullData ? item : null,
                suppliers: props.suppliers,
                uoms: props.uoms,
                initialMode: mode,
                supervisionEnabled: props.supervisionEnabled,
                canViewCost: props.canViewCost,
            },
            loader: hasFullData
                ? undefined
                : async ({ signal }) => {
                      const data = await loadPurchaseDetail(item.id, signal)
                      return {
                          props: { purchase: data },
                          subTitle: data?.po_number ? `#${data.po_number}` : undefined,
                      }
                  },
        })
        return
    }

    popUpStore.open({
        title:
            mode === 'direct'
                ? 'Pembelian Langsung (Direct Purchase)'
                : 'Pesanan Pembelian Baru (PO)',
        size: '2xl',
        component: Form,
        props: {
            purchase: null,
            suppliers: props.suppliers,
            uoms: props.uoms,
            initialMode: mode,
            supervisionEnabled: props.supervisionEnabled,
            canViewCost: props.canViewCost,
        },
    })
}

const openDraftForm = draft => {
    if (draft?.document_type === 'purchase_return') {
        const poId = draft.payload?.purchase_order_id || draft.summary_meta?.purchase_order_id
        popUpStore.open({
            title: 'Lanjutkan Draf Retur Pembelian',
            subTitle: draft.title || undefined,
            size: '2xl',
            component: ReturnFormPopUp,
            requestKey: `purchase:return:draft:${draft.id}`,
            skeleton: 'form',
            errorTitle: 'Gagal Memuat Draf Retur Pembelian',
            props: {
                purchase: null,
                selectedReceipt: null,
                initialDraft: draft,
            },
            loader: poId
                ? async ({ signal }) => {
                      const poData = await loadPurchaseDetail(poId, signal)
                      const recId =
                          draft.payload?.goods_receipt_id || draft.summary_meta?.goods_receipt_id
                      const matchedReceipt = recId
                          ? (poData?.goods_receipts || []).find(r => String(r.id) === String(recId)) ||
                            null
                          : null
                      return {
                          props: { purchase: poData, selectedReceipt: matchedReceipt },
                          subTitle: poData?.po_number ? `#${poData.po_number}` : draft.title,
                      }
                  }
                : undefined,
        })
        return
    }

    popUpStore.open({
        title:
            draft?.payload?.purchase_mode === 'direct'
                ? 'Lanjutkan Draf Pembelian Langsung'
                : 'Lanjutkan Draf Purchase Order',
        subTitle: draft?.title || undefined,
        size: '2xl',
        component: Form,
        props: {
            purchase: null,
            initialDraft: draft,
            suppliers: props.suppliers,
            uoms: props.uoms,
            initialMode: draft?.payload?.purchase_mode || 'po',
            supervisionEnabled: props.supervisionEnabled,
            canViewCost: props.canViewCost,
        },
    })
}

useModuleDraftResume({
    matchTypes: ['purchase_order', 'purchase_return'],
    onOpenDraft: openDraftForm,
})

const openReceive = item => {
    if (!item?.id) return
    const hasFullData = hasFullPurchaseDetail(item)
    popUpStore.open({
        title: 'Penerimaan Barang',
        subTitle: item.po_number ? `#${item.po_number}` : undefined,
        size: '2xl',
        component: Receive,
        requestKey: `purchase:receive:${item.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Data Pembelian',
        props: {
            purchase: hasFullData ? item : null,
        },
        loader: hasFullData
            ? undefined
            : async ({ signal }) => {
                  const data = await loadPurchaseDetail(item.id, signal)
                  return {
                      props: { purchase: data },
                      subTitle: data?.po_number ? `#${data.po_number}` : undefined,
                  }
              },
    })
}

const openReturn = (item, selectedReceipt = null) => {
    if (!item?.id) return
    const hasFullData = hasFullPurchaseDetail(item)
    const buildSubTitle = po => {
        if (!po?.po_number) return undefined
        if (selectedReceipt) {
            return `#${po.po_number} (${selectedReceipt.delivery_order_number || selectedReceipt.receipt_number})`
        }
        return `#${po.po_number}`
    }

    popUpStore.open({
        title: 'Retur Pembelian ke Pemasok',
        subTitle: buildSubTitle(item),
        size: '2xl',
        component: ReturnFormPopUp,
        requestKey: `purchase:return:${item.id}:${selectedReceipt?.id || 'all'}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Data Pembelian',
        props: {
            purchase: hasFullData ? item : null,
            selectedReceipt,
        },
        loader: hasFullData
            ? undefined
            : async ({ signal }) => {
                  const data = await loadPurchaseDetail(item.id, signal)
                  return {
                      props: { purchase: data },
                      subTitle: buildSubTitle(data),
                  }
              },
    })
}

const openDetail = item => {
    if (!item?.id) return
    popUpStore.open({
        title: 'Detail Pembelian',
        subTitle: item.po_number ? `#${item.po_number}` : undefined,
        size: 'xl',
        component: Detail,
        requestKey: `purchase:detail:${item.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Pembelian',
        props: {
            supervisionEnabled: props.supervisionEnabled,
            receiveSodEnabled: props.receiveSodEnabled,
        },
        events: {
            'open-receive': po => openReceive(po),
            'open-return': (po, receipt) => openReturn(po, receipt),
            'edit-purchase': po => openForm('po', po),
        },
        loader: async ({ signal }) => {
            const data = await loadPurchaseDetail(item.id, signal)
            return {
                props: { purchase: data },
                subTitle: data?.po_number ? `#${data.po_number}` : undefined,
            }
        },
    })
}

const confirmSubmit = item => {
    modalStore.confirm({
        title: props.supervisionEnabled ? 'Ajukan Persetujuan PO' : 'Proses Pesanan',
        message: props.supervisionEnabled
            ? `Yakin ingin mengajukan PO ${item.po_number} untuk diperiksa dan disetujui supervisor?`
            : `Yakin ingin memproses PO ${item.po_number} menjadi pesanan aktif?`,
        type: 'info',
        confirmText: props.supervisionEnabled ? 'Ya, Ajukan' : 'Ya, Proses Pesanan',
        onConfirm: () => {
            router.post(
                route('inventory.purchases.submit', item.id),
                {},
                { preserveScroll: true, preserveState: true }
            )
        },
    })
}

const confirmDelete = item => {
    modalStore.openModalDelete(route('inventory.purchases.destroy', item.id))
}

const handleExportCsv = filterData => {
    toastStore.showToast({
        title: 'Ekspor Sedang Diproses',
        message: 'Permintaan ekspor data pembelian telah dikirim. Berkas akan segera diunduh.',
        type: 'info',
    })
    window.location.href = route('inventory.purchases.export-csv', filterData)
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
