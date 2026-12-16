<template>
    <div class="space-y-3">
        <template v-if="entry">
            <DocumentProgressStepper
                v-if="
                    entry.requires_approval ||
                    entry.status === 'rejected' ||
                    entry.status === 'void'
                "
                :steps="stepperSteps"
                :current-step="currentStepperKey"
                :is-voided="entry.status === 'void'"
                :is-rejected="entry.status === 'rejected'"
                :void-info="{
                    voided_by: entry.voider?.name,
                    voided_at: entry.voided_at,
                    void_reason: entry.void_reason,
                }"
                :reject-info="{
                    rejected_by: entry.rejector?.name,
                    rejected_at: entry.rejected_at,
                    reason: entry.rejection_reason,
                }"
            />

            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 space-y-2.5 text-xs">
                <div class="flex items-start justify-between border-b border-slate-200 pb-2.5">
                    <div>
                        <div class="font-mono font-bold text-slate-900 text-sm">
                            {{ entry.reference_number }}
                        </div>
                        <div class="text-slate-500 mt-0.5">
                            {{ formatDateTimeSimple(entry.transaction_date) }} • {{ entry.outlet?.name || '-' }}
                        </div>
                    </div>
                    <div class="text-right">
                        <div
                            class="text-base font-bold font-mono"
                            :class="entry.type === 'cash_in' ? 'text-emerald-700' : 'text-rose-600'"
                        >
                            {{ entry.type === 'cash_in' ? '+' : '-' }}
                            {{ formatCurrency(entry.amount) }}
                        </div>
                        <span class="badge mt-1" :class="statusBadgeClass">
                            {{ getLabel('CashFlowStatusEnum', entry.status) }}
                        </span>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-2.5">
                    <div>
                        <span class="text-slate-400">Kategori:</span><br />
                        <span class="font-semibold text-slate-800">{{ entry.category?.name || '-' }}</span>
                    </div>
                    <div>
                        <span class="text-slate-400">Sumber Dana:</span><br />
                        <span class="font-semibold text-slate-800">{{ entry.payment_method?.name || 'Tunai' }}</span>
                    </div>
                    <div>
                        <span class="text-slate-400">{{ entry.type === 'cash_in' ? 'Penyetor:' : 'Penerima:' }}</span><br />
                        <span class="font-medium text-slate-800">{{ entry.counterparty_name || '-' }}</span>
                    </div>
                    <div>
                        <span class="text-slate-400">Dicatat Oleh:</span><br />
                        <span class="font-medium text-slate-800">{{ entry.creator?.name || '-' }}</span>
                    </div>
                </div>

                <div v-if="entry.shift" class="pt-2 border-t border-slate-200">
                    <span class="text-slate-400">Tertaut Shift Kasir:</span>
                    <span class="ml-1 font-mono font-semibold text-sky-700">
                        {{ entry.shift.shift_number }} ({{ entry.shift.user?.name || 'Kasir' }})
                    </span>
                </div>

                <div class="pt-2 border-t border-slate-200">
                    <span class="text-slate-400">Keterangan:</span>
                    <p class="text-slate-700 mt-0.5">{{ entry.description || '-' }}</p>
                </div>

                <div v-if="entry.attachment_url" class="pt-2 border-t border-slate-200">
                    <a
                        :href="entry.attachment_url"
                        target="_blank"
                        class="btn btn-xs btn-flat border border-slate-200 inline-flex items-center gap-1.5"
                    >
                        <FontAwesomeIcon :icon="faPaperclip" />
                        <span>Lihat Lampiran Bukti</span>
                    </a>
                </div>
            </div>
        </template>

        <Teleport v-if="entry" to="#popUpFooter">
            <button
                type="button"
                class="btn btn-flat btn-sm border border-slate-200"
                @click="openVoucherPdf"
            >
                <FontAwesomeIcon :icon="faFilePdf" class="mr-1 text-rose-600" />
                <span>Cetak Bukti Kas</span>
            </button>

            <button
                v-if="entry.status === 'draft' && can($enums.PermissionEnum?.CASH_FLOW_DELETE)"
                type="button"
                class="btn btn-danger btn-sm"
                @click="deleteDraft"
            >
                Hapus
            </button>
            <button
                v-if="
                    (entry.status === 'draft' || entry.status === 'pending_approval') &&
                    can($enums.PermissionEnum?.CASH_FLOW_UPDATE)
                "
                type="button"
                class="btn btn-outline-main btn-sm"
                @click="editEntry"
            >
                Edit
            </button>

            <button
                v-if="entry.status === 'pending_approval' && can($enums.PermissionEnum?.CASH_FLOW_APPROVE)"
                type="button"
                class="btn btn-danger btn-sm"
                @click="rejectEntry"
            >
                Tolak
            </button>
            <button
                v-if="entry.status === 'pending_approval' && can($enums.PermissionEnum?.CASH_FLOW_APPROVE)"
                type="button"
                class="btn btn-main btn-sm"
                @click="approveEntry"
            >
                Setujui
            </button>

            <button
                v-if="entry.status === 'posted' && can($enums.PermissionEnum?.CASH_FLOW_VOID)"
                type="button"
                class="btn btn-danger btn-sm"
                @click="voidEntry"
            >
                Void
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFilePdf, faPaperclip } from '@fortawesome/free-solid-svg-icons'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { useModalStore } from '@/store/notification.js'
import { usePopUpStore } from '@/store/popup.js'
import CashTransactionFormPopUp from './CashTransactionFormPopUp.vue'

const props = defineProps({
    cashTransactionId: {
        type: String,
        required: true,
    },
    initialData: {
        type: Object,
        default: null,
    },
})

const { can } = useAuth()
const { getLabel, getColor } = useEnum()
const modalStore = useModalStore()
const popUpStore = usePopUpStore()

const entry = ref(props.initialData || null)

const stepperSteps = [
    { key: 'draft', label: 'Draf' },
    { key: 'pending_approval', label: 'Persetujuan' },
    { key: 'posted', label: 'Tercatat' },
]

const currentStepperKey = computed(() => {
    const s = entry.value?.status
    if (s === 'posted') return 'posted'
    if (s === 'pending_approval') return 'pending_approval'
    return 'draft'
})

const statusBadgeClass = computed(() => {
    const c = getColor('CashFlowStatusEnum', entry.value?.status)
    return c ? (c.startsWith('badge-') ? c : `badge-${c}`) : 'badge-neutral'
})

const loadDetail = async () => {
    const res = await axios.get(route('transactions.cash-flows.show', props.cashTransactionId))
    entry.value = res.data?.data || null
}

onMounted(() => {
    if (!entry.value) {
        loadDetail()
    }
})

const openVoucherPdf = () => {
    window.open(route('transactions.cash-flows.pdf', props.cashTransactionId), '_blank')
}

const editEntry = () => {
    const tx = entry.value
    popUpStore.open({
        title: 'Edit Transaksi Kas',
        component: CashTransactionFormPopUp,
        requestKey: `cash-flow:edit:${props.cashTransactionId}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Transaksi Kas',
        props: {
            cashTransactionId: props.cashTransactionId,
            initialData: tx,
        },
        size: 'lg',
        loader: tx?.outlet_id
            ? async ({ signal }) => {
                  const optRes = await axios.get(route('transactions.cash-flows.form-options'), {
                      params: { outlet_id: tx.outlet_id },
                      signal,
                  })
                  return {
                      props: {
                          initialData: tx,
                          initialOptions: optRes.data?.data || {},
                      },
                  }
              }
            : undefined,
    })
}

const deleteDraft = () => {
    modalStore.open({
        type: 'danger',
        title: 'Hapus Draf Transaksi Kas?',
        message: 'Draf transaksi kas akan dihapus permanen.',
        confirmText: 'Ya, Hapus',
        cancelText: 'Batal',
        onConfirm: () => {
            router.delete(route('transactions.cash-flows.destroy', props.cashTransactionId), {
                preserveScroll: true,
                onSuccess: () => popUpStore.close(),
            })
        },
    })
}

const approveEntry = () => {
    modalStore.open({
        type: 'confirm',
        title: 'Setujui Transaksi Kas?',
        message: 'Transaksi kas akan resmi dicatat dalam arus kas outlet.',
        confirmText: 'Ya, Setujui',
        cancelText: 'Batal',
        onConfirm: () => {
            router.post(
                route('transactions.cash-flows.approve', props.cashTransactionId),
                {},
                { preserveScroll: true, onSuccess: loadDetail }
            )
        },
    })
}

const rejectEntry = () => {
    modalStore.open({
        type: 'danger',
        title: 'Tolak Pengajuan Kas',
        message: 'Masukkan alasan penolakan pengajuan kas ini:',
        inputLabel: 'Alasan Penolakan',
        inputRequired: true,
        confirmText: 'Tolak',
        cancelText: 'Batal',
        onConfirm: reason => {
            router.post(
                route('transactions.cash-flows.reject', props.cashTransactionId),
                { reason: reason || 'Ditolak supervisor' },
                { preserveScroll: true, onSuccess: loadDetail }
            )
        },
    })
}

const voidEntry = () => {
    modalStore.open({
        type: 'danger',
        title: 'Batalkan (Void) Transaksi Kas?',
        message: 'Saldo arus kas akan disesuaikan setelah transaksi ini di-Void.',
        inputLabel: 'Alasan Pembatalan (Wajib)',
        inputRequired: true,
        confirmText: 'Ya, Void',
        cancelText: 'Batal',
        onConfirm: reason => {
            router.post(
                route('transactions.cash-flows.void', props.cashTransactionId),
                { reason: reason || 'Dibatalkan admin' },
                { preserveScroll: true, onSuccess: loadDetail }
            )
        },
    })
}
</script>
