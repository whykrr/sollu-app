<template>
    <div class="space-y-3">
        <template v-if="transaction">
            <div
                v-if="actionError"
                class="bg-rose-50 border border-rose-200 text-rose-700 rounded-xl px-3 py-2 text-xs"
            >
                {{ actionError }}
            </div>

            <!-- Stepper Kondisional sesuai Rule 04 -->
            <DocumentProgressStepper
                v-if="
                    transaction.invoice?.requires_approval ||
                    transaction.status === 'cancelled' ||
                    transaction.status === 'void'
                "
                :steps="stepperSteps"
                :current-step="currentStepperKey"
                :is-voided="transaction.status === 'void'"
                :is-rejected="transaction.status === 'cancelled'"
                :void-info="{
                    voided_by: transaction.invoice?.voider?.name,
                    voided_at: transaction.invoice?.voided_at || transaction.voided_at,
                    void_reason: transaction.invoice?.void_reason || transaction.void_reason,
                }"
                :reject-info="{
                    rejected_by: transaction.invoice?.rejector?.name,
                    rejected_at: transaction.invoice?.rejected_at,
                    reason: transaction.invoice?.rejection_reason,
                }"
            />

            <!-- Header Metadata -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 bg-slate-50 border border-slate-200 rounded-xl p-3 text-xs">
                <div class="space-y-1">
                    <div class="text-[11px] text-slate-400 uppercase font-semibold">Pelanggan</div>
                    <div class="font-bold text-slate-900 text-sm">
                        {{ transaction.customer?.name || 'Pelanggan Umum' }}
                    </div>
                    <div v-if="transaction.customer?.phone" class="text-slate-600">
                        {{ transaction.customer.phone }}
                    </div>
                    <div v-if="transaction.invoice?.shipping_address" class="text-slate-500">
                        Kirim: {{ transaction.invoice.shipping_address }}
                    </div>
                </div>

                <div class="space-y-1 sm:text-right">
                    <div class="font-mono font-bold text-main text-sm">
                        {{ transaction.invoice?.invoice_number || transaction.transaction_number }}
                    </div>
                    <div class="text-slate-600">
                        Tgl Faktur:
                        <strong>{{ formatDateID(transaction.invoice?.invoice_date || transaction.transaction_date) }}</strong>
                    </div>
                    <div class="text-slate-600">
                        Jatuh Tempo:
                        <strong :class="isOverdue ? 'text-rose-600' : 'text-slate-800'">
                            {{ formatDateID(transaction.invoice?.due_date) }}
                        </strong>
                    </div>
                    <div class="flex sm:justify-end gap-1.5 pt-0.5">
                        <span class="badge" :class="statusBadgeClass">
                            {{ getLabel('TransactionStatus', transaction.status) }}
                        </span>
                        <span class="badge" :class="paymentBadgeClass">
                            {{ getLabel('TransactionPaymentStatus', transaction.payment_status) }}
                        </span>
                    </div>
                </div>
            </div>

            <!-- Tabel Item Faktur -->
            <DrawerTableContainer aria-label="Rincian item faktur penjualan">
                <table class="w-full text-xs min-w-[640px]">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap">
                        <tr>
                            <th class="px-3 py-2 text-left">Produk / Layanan</th>
                            <th class="px-3 py-2 text-right">Qty</th>
                            <th class="px-3 py-2 text-right">Harga</th>
                            <th class="px-3 py-2 text-right">Diskon</th>
                            <th class="px-3 py-2 text-right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="item in transaction.items" :key="item.id" class="whitespace-nowrap">
                            <td class="px-3 py-2">
                                <div class="font-medium text-slate-800 max-w-[220px] truncate" :title="item.product_name">
                                    {{ item.product_name }}
                                </div>
                                <div v-if="item.sku" class="text-[10px] text-slate-400">
                                    SKU: {{ item.sku }}
                                </div>
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ Number(item.qty) }} {{ item.uom_name || 'Pcs' }}
                            </td>
                            <td class="px-3 py-2 text-right font-mono">
                                {{ formatCurrency(item.price) }}
                            </td>
                            <td class="px-3 py-2 text-right font-mono text-rose-600">
                                {{ Number(item.discount_amount) > 0 ? `- ${formatCurrency(item.discount_amount)}` : '-' }}
                            </td>
                            <td class="px-3 py-2 text-right font-semibold font-mono text-slate-900">
                                {{ formatCurrency(item.subtotal) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>

            <!-- Ringkasan Nominal & Riwayat Pembayaran -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                <div class="border border-slate-200 rounded-xl p-3 space-y-2">
                    <div class="font-bold text-slate-700 uppercase tracking-wider text-[11px]">
                        Riwayat Pembayaran ({{ transaction.payments?.length || 0 }})
                    </div>
                    <div v-if="!transaction.payments || transaction.payments.length === 0" class="text-slate-400 py-2">
                        Belum ada pembayaran tercatat.
                    </div>
                    <div v-else class="space-y-1.5">
                        <div
                            v-for="pay in transaction.payments"
                            :key="pay.id"
                            class="flex items-center justify-between p-2 bg-slate-50 border border-slate-200/80 rounded-lg"
                        >
                            <div>
                                <div class="font-semibold text-slate-800">
                                    {{ pay.payment_method?.name || '-' }} •
                                    <span class="text-emerald-700 font-mono">{{ formatCurrency(Number(pay.amount) - Number(pay.change_amount || 0)) }}</span>
                                </div>
                                <div class="text-[11px] text-slate-400">
                                    {{ formatDateTimeSimple(pay.payment_date) }}
                                    <span v-if="pay.payment_reference"> • Ref: {{ pay.payment_reference }}</span>
                                </div>
                            </div>
                            <button
                                type="button"
                                class="btn btn-xs btn-flat border border-slate-200 text-[11px]"
                                title="Cetak Kwitansi Pembayaran"
                                @click="openReceiptPdf(pay.id)"
                            >
                                <FontAwesomeIcon :icon="faReceipt" class="mr-1" />
                                Kwitansi
                            </button>
                        </div>
                    </div>
                </div>

                <div class="border border-slate-200 rounded-xl p-3 space-y-1.5 bg-slate-50/70">
                    <div class="flex justify-between text-slate-600">
                        <span>Subtotal</span>
                        <span class="font-mono">{{ formatCurrency(transaction.subtotal) }}</span>
                    </div>
                    <div v-if="Number(transaction.discount_amount) > 0" class="flex justify-between text-rose-600">
                        <span>Diskon Faktur</span>
                        <span class="font-mono">- {{ formatCurrency(transaction.discount_amount) }}</span>
                    </div>
                    <div v-if="Number(transaction.tax_amount) > 0" class="flex justify-between text-slate-600">
                        <span>PPN ({{ transaction.invoice?.tax_rate || 0 }}%)</span>
                        <span class="font-mono">{{ formatCurrency(transaction.tax_amount) }}</span>
                    </div>
                    <div v-if="Number(transaction.shipping_fee) > 0" class="flex justify-between text-slate-600">
                        <span>Ongkos Kirim</span>
                        <span class="font-mono">{{ formatCurrency(transaction.shipping_fee) }}</span>
                    </div>
                    <div v-if="Number(transaction.invoice?.other_fee || transaction.service_charge_amount) > 0" class="flex justify-between text-slate-600">
                        <span>Biaya Lainnya</span>
                        <span class="font-mono">{{ formatCurrency(transaction.invoice?.other_fee || transaction.service_charge_amount) }}</span>
                    </div>
                    <div class="flex justify-between font-bold text-sm text-slate-900 border-t border-slate-200 pt-1.5">
                        <span>Total Tagihan</span>
                        <span class="font-mono">{{ formatCurrency(transaction.total) }}</span>
                    </div>
                    <div class="flex justify-between text-emerald-700 font-medium">
                        <span>Sudah Dibayar</span>
                        <span class="font-mono">{{ formatCurrency(transaction.total_paid) }}</span>
                    </div>
                    <div class="flex justify-between font-bold border-t border-slate-200 pt-1" :class="Number(transaction.balance_due) > 0 ? 'text-rose-600' : 'text-emerald-700'">
                        <span>Sisa Tagihan</span>
                        <span class="font-mono">{{ formatCurrency(transaction.balance_due) }}</span>
                    </div>
                </div>
            </div>
        </template>

        <Teleport v-if="transaction" to="#popUpFooter">
            <!-- PDF Cetak -->
            <button
                type="button"
                class="btn btn-flat btn-sm border border-slate-200"
                @click="openInvoicePdf"
            >
                <FontAwesomeIcon :icon="faFilePdf" class="mr-1 text-rose-600" />
                <span>Cetak Faktur</span>
            </button>

            <button
                v-if="transaction.status === 'completed'"
                type="button"
                class="btn btn-flat btn-sm border border-slate-200"
                @click="openDeliveryNotePdf"
            >
                <FontAwesomeIcon :icon="faTruck" class="mr-1 text-slate-600" />
                <span>Surat Jalan</span>
            </button>

            <!-- Aksi Draf -->
            <button
                v-if="transaction.status === 'draft' && can($enums.PermissionEnum?.SALES_INVOICE_DELETE)"
                type="button"
                class="btn btn-danger btn-sm"
                @click="deleteDraft"
            >
                Hapus
            </button>
            <button
                v-if="transaction.status === 'draft' && can($enums.PermissionEnum?.SALES_INVOICE_UPDATE)"
                type="button"
                class="btn btn-outline-main btn-sm"
                @click="editDraft"
            >
                Edit Draf
            </button>
            <button
                v-if="transaction.status === 'draft' && can($enums.PermissionEnum?.SALES_INVOICE_ISSUE)"
                type="button"
                class="btn btn-main btn-sm"
                @click="issueDraft"
            >
                Terbitkan Faktur
            </button>

            <!-- Aksi Approval SoD -->
            <button
                v-if="transaction.status === 'pending_approval' && can($enums.PermissionEnum?.SALES_INVOICE_APPROVE)"
                type="button"
                class="btn btn-danger btn-sm"
                @click="rejectInvoice"
            >
                Tolak
            </button>
            <button
                v-if="transaction.status === 'pending_approval' && can($enums.PermissionEnum?.SALES_INVOICE_APPROVE)"
                type="button"
                class="btn btn-main btn-sm"
                @click="approveInvoice"
            >
                Setujui &amp; Terbitkan
            </button>

            <!-- Aksi Faktur Terbit -->
            <button
                v-if="
                    transaction.status === 'completed' &&
                    transaction.payment_status !== 'paid' &&
                    can($enums.PermissionEnum?.SALES_INVOICE_EDIT_DUE_DATE)
                "
                type="button"
                class="btn btn-flat btn-sm border border-slate-200"
                @click="editDueDate"
            >
                Ubah Jatuh Tempo
            </button>
            <button
                v-if="
                    transaction.status === 'completed' &&
                    transaction.payment_status !== 'paid' &&
                    can($enums.PermissionEnum?.SALES_INVOICE_RECORD_PAYMENT)
                "
                type="button"
                class="btn btn-main btn-sm"
                @click="openRecordPayment"
            >
                Catat Pembayaran
            </button>
            <button
                v-if="transaction.status === 'completed'"
                v-feature.hide="$enums.FeatureEnum.SALES_RETURN"
                v-can="$enums.PermissionEnum?.SALES_RETURN_CREATE"
                type="button"
                class="btn btn-outline-primary btn-sm inline-flex items-center gap-1.5 cursor-pointer"
                @click="openSalesReturn"
            >
                <FontAwesomeIcon :icon="faRotateLeft" class="text-[11px]" />
                <span>Buat Retur</span>
            </button>
            <button
                v-if="transaction.status === 'completed' && can($enums.PermissionEnum?.SALES_INVOICE_VOID)"
                type="button"
                class="btn btn-danger btn-sm"
                @click="voidInvoice"
            >
                Void Faktur
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFilePdf, faReceipt, faRotateLeft, faTruck } from '@fortawesome/free-solid-svg-icons'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { formatDateID, formatDateTimeSimple } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { useModalStore } from '@/store/notification.js'
import { usePopUpStore } from '@/store/popup.js'
import InvoiceFormPopUp from './InvoiceFormPopUp.vue'
import RecordPaymentPopUp from './RecordPaymentPopUp.vue'

const props = defineProps({
    transactionId: {
        type: String,
        required: true,
    },
    initialData: {
        type: Object,
        default: null,
    },
})

const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()
const modalStore = useModalStore()
const popUpStore = usePopUpStore()

const transaction = ref(props.initialData || null)
const actionError = ref('')

const extractErrorMessage = errors => {
    if (!errors || typeof errors !== 'object') {
        return 'Terjadi kesalahan validasi saat memproses faktur.'
    }
    const first = Object.values(errors).flat().find(Boolean)
    return first ? String(first) : 'Terjadi kesalahan validasi saat memproses faktur.'
}

const stepperSteps = [
    { key: 'draft', label: 'Draf' },
    { key: 'pending_approval', label: 'Persetujuan' },
    { key: 'completed', label: 'Terbit' },
]

const currentStepperKey = computed(() => {
    const s = transaction.value?.status
    if (s === 'completed') return 'completed'
    if (s === 'pending_approval') return 'pending_approval'
    return 'draft'
})

const isOverdue = computed(() => {
    const tx = transaction.value
    if (!tx || tx.status !== 'completed' || tx.payment_status === 'paid' || !tx.invoice?.due_date) {
        return false
    }
    return new Date(tx.invoice.due_date) < new Date(new Date().toDateString())
})

const statusBadgeClass = computed(() => {
    const c = getColor('TransactionStatus', transaction.value?.status)
    return c ? (c.startsWith('badge-') ? c : `badge-${c}`) : 'badge-neutral'
})

const paymentBadgeClass = computed(() => {
    const c = getColor('TransactionPaymentStatus', transaction.value?.payment_status)
    return c ? (c.startsWith('badge-') ? c : `badge-${c}`) : 'badge-neutral'
})

const loadDetail = async () => {
    const res = await axios.get(route('transactions.invoices.show', props.transactionId))
    transaction.value = res.data?.data || null
}

onMounted(() => {
    if (!transaction.value) {
        loadDetail()
    }
})

const openInvoicePdf = () => {
    window.open(route('transactions.invoices.pdf.invoice', props.transactionId), '_blank')
}

const openDeliveryNotePdf = () => {
    window.open(route('transactions.invoices.pdf.delivery-note', props.transactionId), '_blank')
}

const openReceiptPdf = paymentId => {
    window.open(
        route('transactions.invoices.pdf.receipt', {
            transaction: props.transactionId,
            payment: paymentId,
        }),
        '_blank'
    )
}

const editDraft = () => {
    const tx = transaction.value
    popUpStore.open({
        title: 'Edit Draf Faktur Penjualan',
        component: InvoiceFormPopUp,
        requestKey: `invoice:edit:${props.transactionId}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Draf Faktur',
        props: {
            transactionId: props.transactionId,
            initialData: tx,
        },
        size: '2xl',
        loader: tx?.outlet_id
            ? async ({ signal }) => {
                  const optRes = await axios.get(route('transactions.invoices.form-options'), {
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

const openSalesReturn = () => {
    const id = transaction.value?.id
    if (!id) return
    popUpStore.close()
    router.visit(route('transactions.sales-returns.index', { transaction_id: id }))
}

const openRecordPayment = () => {
    const tx = transaction.value
    popUpStore.open({
        title: 'Catat Pembayaran Faktur',
        component: RecordPaymentPopUp,
        requestKey: `invoice:payment:${tx.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Metode Pembayaran',
        props: {
            transaction: tx,
            onSaved: loadDetail,
        },
        size: 'lg',
        loader: async ({ signal }) => {
            const res = await axios.get(route('api.internal.payment-methods.index'), {
                params: { outlet_id: tx.outlet_id },
                signal,
            })
            return {
                props: { initialMethods: res.data?.data || [] },
            }
        },
    })
}

const deleteDraft = () => {
    modalStore.open({
        type: 'danger',
        title: 'Hapus Draf Faktur?',
        message: 'Draf faktur yang dihapus tidak dapat dikembalikan.',
        confirmText: 'Ya, Hapus Draf',
        cancelText: 'Batal',
        onConfirm: () => {
            router.delete(route('transactions.invoices.destroy', props.transactionId), {
                preserveScroll: true,
                onSuccess: () => popUpStore.close(),
            })
        },
    })
}

const issueDraft = () => {
    actionError.value = ''
    modalStore.open({
        type: 'confirm',
        title: 'Terbitkan Faktur Resmi?',
        message: 'Nomor faktur resmi akan dibuat dan stok inventori akan dipotong.',
        confirmText: 'Ya, Terbitkan',
        cancelText: 'Batal',
        onConfirm: () => {
            router.post(
                route('transactions.invoices.issue', props.transactionId),
                {},
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: async () => {
                        await loadDetail()
                        if (
                            transaction.value?.invoice?.payment_term === 'cash' &&
                            transaction.value?.payment_status !== 'paid' &&
                            can(enums.value?.PermissionEnum?.SALES_INVOICE_RECORD_PAYMENT)
                        ) {
                            openRecordPayment()
                        }
                    },
                    onError: errors => {
                        actionError.value = extractErrorMessage(errors)
                    },
                }
            )
        },
    })
}

const approveInvoice = () => {
    actionError.value = ''
    modalStore.open({
        type: 'confirm',
        title: 'Setujui & Terbitkan Faktur?',
        message: 'Faktur akan resmi diterbitkan dan stok inventori otomatis dipotong.',
        confirmText: 'Ya, Setujui',
        cancelText: 'Batal',
        onConfirm: () => {
            router.post(
                route('transactions.invoices.approve', props.transactionId),
                {},
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: async () => {
                        await loadDetail()
                        if (
                            transaction.value?.invoice?.payment_term === 'cash' &&
                            transaction.value?.payment_status !== 'paid' &&
                            can(enums.value?.PermissionEnum?.SALES_INVOICE_RECORD_PAYMENT)
                        ) {
                            openRecordPayment()
                        }
                    },
                    onError: errors => {
                        actionError.value = extractErrorMessage(errors)
                    },
                }
            )
        },
    })
}

const rejectInvoice = () => {
    actionError.value = ''
    modalStore.open({
        type: 'danger',
        title: 'Tolak Pengajuan Faktur',
        message: 'Masukkan alasan penolakan pengajuan faktur ini:',
        inputLabel: 'Alasan Penolakan',
        inputPlaceholder: 'Misal: Harga di bawah ketentuan...',
        inputRequired: true,
        confirmText: 'Tolak Faktur',
        cancelText: 'Batal',
        onConfirm: reason => {
            router.post(
                route('transactions.invoices.reject', props.transactionId),
                { reason: reason || 'Ditolak supervisor' },
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => loadDetail(),
                    onError: errors => {
                        actionError.value = extractErrorMessage(errors)
                    },
                }
            )
        },
    })
}

const editDueDate = () => {
    actionError.value = ''
    modalStore.open({
        type: 'info',
        title: 'Perbarui Jatuh Tempo',
        message: 'Masukkan tanggal jatuh tempo baru (format YYYY-MM-DD):',
        inputLabel: 'Tanggal Jatuh Tempo Baru',
        inputValue: transaction.value?.invoice?.due_date?.slice(0, 10) || '',
        inputRequired: true,
        confirmText: 'Simpan Jatuh Tempo',
        cancelText: 'Batal',
        onConfirm: dueDate => {
            router.put(
                route('transactions.invoices.due-date.update', props.transactionId),
                { due_date: dueDate },
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => loadDetail(),
                    onError: errors => {
                        actionError.value = extractErrorMessage(errors)
                    },
                }
            )
        },
    })
}

const voidInvoice = () => {
    actionError.value = ''
    modalStore.open({
        type: 'danger',
        title: 'Batalkan (Void) Faktur Penjualan?',
        message:
            'Faktur akan ditandai Void dan saldo stok inventori dari faktur ini akan dipulihkan kembali.',
        inputLabel: 'Alasan Pembatalan (Wajib)',
        inputPlaceholder: 'Misal: Pesanan dibatalkan pelanggan...',
        inputRequired: true,
        confirmText: 'Ya, Void Faktur',
        cancelText: 'Batal',
        onConfirm: reason => {
            router.post(
                route('transactions.invoices.void', props.transactionId),
                { reason: reason || 'Dibatalkan oleh admin' },
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => loadDetail(),
                    onError: errors => {
                        actionError.value = extractErrorMessage(errors)
                    },
                }
            )
        },
    })
}
</script>
