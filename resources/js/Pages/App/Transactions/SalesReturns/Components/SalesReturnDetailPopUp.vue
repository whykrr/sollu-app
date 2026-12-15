<template>
    <div class="space-y-3">
        <DocumentProgressStepper
            v-if="showStepper"
            :steps="[
                { key: $enums.SalesReturnStatus.Draft, label: 'Draf' },
                { key: $enums.SalesReturnStatus.PendingApproval, label: 'Pengajuan' },
                { key: $enums.SalesReturnStatus.Approved, label: 'Selesai' },
            ]"
            :current-step="currentStep"
            :is-voided="document.status === $enums.SalesReturnStatus.Voided"
            :void-info="{
                voided_at: document.voided_at,
                voided_by: document.voider?.name || document.voided_by,
                void_reason: document.void_reason,
            }"
            :is-rejected="document.status === $enums.SalesReturnStatus.Rejected"
            :reject-info="{
                rejected_at: document.rejected_at,
                rejected_by: document.rejector?.name || document.rejected_by,
                notes: document.rejection_reason,
            }"
        />

        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-xs bg-slate-50/60 p-3 rounded-lg border border-slate-200">
            <div>
                <p class="text-slate-500">Nomor Retur</p>
                <p class="font-bold text-slate-800">{{ document.return_number }}</p>
            </div>
            <div>
                <p class="text-slate-500">Transaksi Asal</p>
                <p class="font-medium text-slate-800">
                    {{ document.transaction?.invoice?.invoice_number || document.transaction?.transaction_number || '-' }}
                </p>
            </div>
            <div>
                <p class="text-slate-500">Status</p>
                <span
                    class="badge"
                    :class="getColor('SalesReturnStatus', document.status) || 'badge-gray'"
                >
                    {{ getLabel('SalesReturnStatus', document.status) }}
                </span>
            </div>
            <div>
                <p class="text-slate-500">Outlet</p>
                <p class="text-slate-700 font-medium">{{ document.outlet?.name || '-' }}</p>
            </div>
            <div>
                <p class="text-slate-500">Tanggal Retur</p>
                <p class="text-slate-700">{{ formatDateID(document.return_date) }}</p>
            </div>
            <div>
                <p class="text-slate-500">Pelanggan</p>
                <p class="text-slate-700">{{ document.customer?.name || 'Pelanggan Umum' }}</p>
            </div>
            <div class="col-span-2 sm:col-span-3 border-t border-slate-200 pt-2 space-y-1">
                <div>
                    <span class="text-slate-500">Alasan Retur:</span>
                    <span class="text-slate-800 font-medium ml-1">{{ document.reason }}</span>
                </div>
                <div v-if="document.notes">
                    <span class="text-slate-500">Catatan:</span>
                    <span class="text-slate-700 ml-1 whitespace-pre-line">{{ document.notes }}</span>
                </div>
                <div v-if="document.cash_transaction" class="flex flex-wrap items-center gap-1.5">
                    <span class="text-slate-500">Kas Keluar Tertaut:</span>
                    <span class="font-medium text-slate-800">
                        {{ document.cash_transaction.reference_number }}
                    </span>
                    <span
                        class="badge"
                        :class="
                            getColor('CashFlowStatusEnum', document.cash_transaction.status) ||
                            'badge-gray'
                        "
                    >
                        {{ getLabel('CashFlowStatusEnum', document.cash_transaction.status) }}
                    </span>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-2 md:grid-cols-4 gap-2 text-xs">
            <div class="rounded-lg border border-slate-200 bg-white p-2.5">
                <div class="text-slate-500">Total Refund</div>
                <div class="font-bold text-slate-800 tabular-nums">
                    {{ formatIDR(document.total_refund_amount) }}
                </div>
            </div>
            <div class="rounded-lg border border-slate-200 bg-white p-2.5">
                <div class="text-slate-500">Potong Piutang AR</div>
                <div class="font-bold text-sky-700 tabular-nums">
                    {{ formatIDR(document.ar_credit_applied) }}
                </div>
            </div>
            <div class="rounded-lg border border-slate-200 bg-white p-2.5">
                <div class="text-slate-500">Refund Kas / Bank</div>
                <div class="font-bold text-amber-700 tabular-nums">
                    {{ formatIDR(document.cash_refund_amount) }}
                </div>
            </div>
            <div class="rounded-lg border border-slate-200 bg-white p-2.5">
                <div class="text-slate-500">Beban Scrap (OPEX)</div>
                <div class="font-bold text-danger tabular-nums">
                    {{ formatIDR(document.total_scrap_loss) }}
                </div>
            </div>
        </div>

        <DrawerTableContainer aria-label="Daftar item retur penjualan">
            <table class="w-full text-xs text-left min-w-[640px] border-collapse">
                <thead
                    class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                >
                    <tr>
                        <th class="px-2.5 py-2 min-w-[200px]">Produk</th>
                        <th class="px-2.5 py-2">Disposisi</th>
                        <th class="px-2.5 py-2 text-right">Qty Retur</th>
                        <th class="px-2.5 py-2 text-right">Harga</th>
                        <th class="px-2.5 py-2 text-right">Subtotal Refund</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    <tr v-for="item in document.items" :key="item.id" class="whitespace-nowrap">
                        <td class="px-2.5 py-2 font-medium text-slate-800">
                            <div class="max-w-[220px] truncate" :title="item.product_name">
                                {{ item.product_name }}
                            </div>
                        </td>
                        <td class="px-2.5 py-2">
                            <span
                                class="badge"
                                :class="
                                    getColor('SalesReturnDisposition', item.disposition) ||
                                    'badge-gray'
                                "
                            >
                                {{ getLabel('SalesReturnDisposition', item.disposition) }}
                            </span>
                        </td>
                        <td class="px-2.5 py-2 text-right tabular-nums text-slate-700">
                            {{ item.qty_returned }}
                        </td>
                        <td class="px-2.5 py-2 text-right tabular-nums text-slate-600">
                            {{ formatIDR(item.unit_price) }}
                        </td>
                        <td class="px-2.5 py-2 text-right tabular-nums font-semibold text-slate-800">
                            {{ formatIDR(item.subtotal_refund) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </DrawerTableContainer>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                v-if="document.status === $enums.SalesReturnStatus.Draft && canDelete"
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="remove"
            >
                <FontAwesomeIcon :icon="faTrash" /> Hapus Draf
            </button>
            <button
                v-else-if="document.status === $enums.SalesReturnStatus.Approved && canVoid"
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="voidDoc"
            >
                <FontAwesomeIcon :icon="faBan" /> Void Retur
            </button>

            <button
                type="button"
                class="btn btn-outline-secondary cursor-pointer inline-flex items-center gap-1.5"
                @click="exportPdf"
            >
                <FontAwesomeIcon :icon="faFilePdf" class="text-danger" />
                <span>Cetak Nota Kredit</span>
            </button>

            <button type="button" class="btn btn-flat cursor-pointer" @click="close">
                Tutup
            </button>

            <button
                v-if="document.status === $enums.SalesReturnStatus.Draft && canUpdate"
                type="button"
                class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                @click="$emit('edit', document)"
            >
                <FontAwesomeIcon :icon="faPencil" />
                <span>Edit Draf</span>
            </button>

            <button
                v-if="document.status === $enums.SalesReturnStatus.PendingApproval && canValidate"
                type="button"
                class="btn btn-danger cursor-pointer inline-flex items-center gap-1.5"
                :disabled="isProcessing"
                @click="reject"
            >
                <FontAwesomeIcon :icon="faTimes" />
                <span>Tolak</span>
            </button>

            <button
                v-if="canApproveStatus && canValidate"
                type="button"
                class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                :disabled="isProcessing"
                @click="approve"
            >
                <FontAwesomeIcon :icon="faCheck" />
                <span>Setujui</span>
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, markRaw, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBan,
    faCheck,
    faFilePdf,
    faPencil,
    faTimes,
    faTrash,
} from '@fortawesome/free-solid-svg-icons'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { formatDateID } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useModalStore } from '@/store/notification'
import { usePopUpStore } from '@/store/popup'

const props = defineProps({
    document: { type: Object, required: true },
})
defineEmits(['edit'])

const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()
const modalStore = useModalStore()
const popUpStore = usePopUpStore()
const isMounted = ref(false)
const isProcessing = ref(false)

const statusEnum = computed(() => enums.value?.SalesReturnStatus || {})
const permEnum = computed(() => enums.value?.PermissionEnum || {})

const canUpdate = computed(() => can(permEnum.value.SALES_RETURN_UPDATE))
const canValidate = computed(() => can(permEnum.value.SALES_RETURN_VALIDATE))
const canDelete = computed(() => can(permEnum.value.SALES_RETURN_DELETE))
const canVoid = computed(() => can(permEnum.value.SALES_RETURN_VOID))

const showStepper = computed(() => {
    const s = props.document?.status
    return (
        Boolean(props.document?.requires_approval) ||
        s === statusEnum.value.Rejected ||
        s === statusEnum.value.Voided
    )
})

const currentStep = computed(() => {
    const s = props.document?.status
    if (s === statusEnum.value.Approved) return statusEnum.value.Approved
    if (s === statusEnum.value.PendingApproval) return statusEnum.value.PendingApproval
    return statusEnum.value.Draft
})

const canApproveStatus = computed(() => {
    const s = props.document?.status
    return s === statusEnum.value.Draft || s === statusEnum.value.PendingApproval
})

const close = () => popUpStore.close()

const exportPdf = () => {
    if (props.document?.id) {
        window.open(route('transactions.sales-returns.export.pdf', props.document.id), '_blank')
    }
}

const approve = () => {
    modalStore.confirm({
        title: 'Setujui Retur Penjualan',
        message: `Stok, piutang, dan arus kas (jika diaktifkan) akan diproses untuk ${props.document.return_number}. Lanjutkan?`,
        confirmText: 'Ya, Setujui',
        onConfirm: () => {
            isProcessing.value = true
            router.post(
                route('transactions.sales-returns.approve', props.document.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: p => {
                        if (!p.props.app?.flash?.failed) close()
                    },
                    onFinish: () => {
                        isProcessing.value = false
                    },
                }
            )
        },
    })
}

const reject = () => {
    modalStore.open({
        title: 'Tolak Retur Penjualan',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description: 'Dokumen retur yang ditolak tidak mengubah stok maupun saldo piutang.',
            label: 'Alasan Penolakan',
            placeholder: 'Tuliskan alasan penolakan retur...',
            confirmText: 'Tolak Retur',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('transactions.sales-returns.reject', props.document.id),
                    { reason },
                    {
                        preserveScroll: true,
                        onSuccess: p => {
                            if (!p.props.app?.flash?.failed) close()
                        },
                        onFinish: () => {
                            isProcessing.value = false
                        },
                    }
                )
            },
        },
    })
}

const voidDoc = () => {
    modalStore.open({
        title: 'Void Retur Penjualan',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description:
                'Membatalkan retur ini akan menarik kembali stok Restock, membalik beban Scrap, memulihkan piutang faktur, dan mem-Void transaksi kas keluar tertaut.',
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tuliskan alasan pembatalan retur...',
            confirmText: 'Void Retur',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('transactions.sales-returns.void', props.document.id),
                    { reason },
                    {
                        preserveScroll: true,
                        onSuccess: p => {
                            if (!p.props.app?.flash?.failed) close()
                        },
                        onFinish: () => {
                            isProcessing.value = false
                        },
                    }
                )
            },
        },
    })
}

const remove = () => {
    modalStore.confirm({
        title: 'Hapus Draf Retur',
        message: `Hapus draf retur penjualan ${props.document.return_number}?`,
        type: 'danger',
        confirmText: 'Ya, Hapus Draf',
        onConfirm: () => {
            isProcessing.value = true
            router.delete(route('transactions.sales-returns.destroy', props.document.id), {
                preserveScroll: true,
                onSuccess: p => {
                    if (!p.props.app?.flash?.failed) close()
                },
                onFinish: () => {
                    isProcessing.value = false
                },
            })
        },
    })
}

onMounted(() => {
    isMounted.value = true
})
</script>
