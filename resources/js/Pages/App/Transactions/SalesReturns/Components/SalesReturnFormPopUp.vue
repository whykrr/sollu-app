<template>
    <div class="space-y-3">
        <div
            v-if="errorMessage"
            class="p-3 rounded-lg bg-red-50 border border-red-200 text-xs text-red-700"
        >
            {{ errorMessage }}
        </div>

        <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />

        <form class="space-y-3" @submit.prevent="submit()">
            <!-- Step 1: Pilih Transaksi Asal (AsyncSelectField single, zero nested scroll) -->
            <div v-if="!isEditMode && !selectedTx">
                <AsyncSelectField
                    id="sales_return_transaction_id"
                    v-model="form.transaction_id"
                    v-model:selected-label="selectedTxLabel"
                    label="Transaksi Asal (POS / Faktur Selesai)"
                    placeholder="Pilih atau cari nomor transaksi, faktur, atau pelanggan..."
                    search-placeholder="Ketik nomor transaksi, faktur, atau nama pelanggan..."
                    size="sm"
                    :api-url="route('transactions.sales-returns.search-transactions')"
                    search-param-name="q"
                    :limit="20"
                    option-value="id"
                    option-label="label"
                    :error="form.errors.transaction_id"
                    required
                    @select="onTransactionPicked"
                >
                    <template #option="{ item }">
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <div class="min-w-0">
                                <div class="font-semibold text-slate-800 truncate">
                                    {{ item.invoice_number || item.transaction_number }}
                                </div>
                                <div class="text-[11px] text-slate-500 truncate">
                                    {{ item.customer_name }} • {{ item.outlet_name || '-' }}
                                </div>
                            </div>
                            <div class="text-right shrink-0 tabular-nums">
                                <div class="font-medium text-slate-800">
                                    {{ formatIDR(item.total) }}
                                </div>
                                <div v-if="item.balance_due > 0" class="text-[10px] text-amber-600">
                                    Piutang: {{ formatIDR(item.balance_due) }}
                                </div>
                            </div>
                        </div>
                    </template>
                </AsyncSelectField>
            </div>

            <!-- Loading Transaksi Asal -->
            <div
                v-if="isLoadingTx"
                class="p-3 rounded-lg border border-slate-200 bg-slate-50 text-xs text-slate-500 flex items-center gap-2"
            >
                <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-main" />
                <span>Memuat rincian transaksi asal...</span>
            </div>

            <!-- Ringkasan Transaksi Terpilih -->
            <div
                v-if="selectedTx"
                class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs flex flex-wrap items-center justify-between gap-2"
            >
                <div class="min-w-0">
                    <div class="font-semibold text-slate-800 truncate">
                        {{ selectedTx.invoice_number || selectedTx.transaction_number }} —
                        {{ selectedTx.customer_name }}
                    </div>
                    <div class="text-[11px] text-slate-500">
                        {{ selectedTx.outlet_name || '-' }} • Total:
                        {{ formatIDR(selectedTx.total) }} • Sisa Piutang:
                        <strong>{{ formatIDR(selectedTx.balance_due) }}</strong>
                    </div>
                </div>
                <button
                    v-if="!isEditMode"
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="resetTransaction"
                >
                    <FontAwesomeIcon :icon="faRotateLeft" class="text-[11px]" />
                    <span>Ganti Transaksi</span>
                </button>
            </div>

            <!-- Header Input -->
            <div v-if="selectedTx" class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <DropdownField
                    id="refund_method"
                    v-model="form.refund_method"
                    label="Metode Refund"
                    size="sm"
                    placeholder="Pilih metode refund..."
                    :options="refundMethodOptions"
                    :error="form.errors.refund_method"
                    required
                />

                <TextField
                    id="return_date"
                    v-model="form.return_date"
                    type="datetime-local"
                    label="Tanggal Retur"
                    size="sm"
                    :error="form.errors.return_date"
                />

                <DropdownField
                    v-if="showPaymentMethodField"
                    id="payment_method_id"
                    v-model="form.payment_method_id"
                    label="Akun / Metode Pembayaran"
                    size="sm"
                    placeholder="Pilih metode pembayaran..."
                    :options="paymentMethodOptions"
                    :error="form.errors.payment_method_id"
                />

                <div
                    v-if="hasCashFlowFeature"
                    class="flex items-center rounded-lg border border-slate-200 bg-white px-2.5 h-[30px] mt-auto"
                >
                    <Switch
                        id="post_to_cash_flow"
                        v-model="form.post_to_cash_flow"
                        size="sm"
                        labeling="Catat ke Kas & Arus Kas (bebas double-count P&L)"
                    />
                </div>

                <div class="md:col-span-2">
                    <TextField
                        id="reason"
                        v-model="form.reason"
                        label="Alasan Retur"
                        size="sm"
                        placeholder="Contoh: Kemasan rusak, salah kirim varian, pembatalan sebagian..."
                        :error="form.errors.reason"
                        required
                    />
                </div>
            </div>

            <!-- Catatan Opsional -->
            <DisclosureSection
                v-if="selectedTx"
                title="Catatan Tambahan"
                :closed-hint="form.notes ? 'Ada catatan' : 'Opsional'"
                :default-open="Boolean(form.notes)"
                :error="form.errors.notes"
            >
                <TextareaField
                    id="notes"
                    v-model="form.notes"
                    label="Catatan Dokumen"
                    placeholder="Tambahkan catatan internal terkait retur ini..."
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <!-- Daftar Item Retur -->
            <div v-if="selectedTx" class="border-t border-slate-200 pt-3 space-y-2">
                <div>
                    <h3 class="text-sm font-bold text-slate-800">Daftar Barang Retur</h3>
                    <p class="text-xs text-slate-500">
                        Isi kuantitas retur dan tentukan disposisi stok (Restock kembali ke gudang
                        atau Scrap sebagai beban operasional).
                    </p>
                </div>

                <div v-if="form.errors.items" class="text-danger text-xs">
                    {{ form.errors.items }}
                </div>

                <DrawerTableContainer
                    aria-label="Daftar barang retur penjualan"
                    :active-row-context="activeRowContext"
                >
                    <table class="w-full text-xs text-left min-w-[780px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Produk</th>
                                <th class="px-2.5 py-2 text-right min-w-[95px]">Sisa Retur</th>
                                <th class="px-2.5 py-2 text-right min-w-[115px]">Qty Retur</th>
                                <th class="px-2.5 py-2 min-w-[170px]">Disposisi Stok</th>
                                <th class="px-2.5 py-2 text-right min-w-[110px]">Harga Satuan</th>
                                <th class="px-2.5 py-2 text-right min-w-[125px]">Est. Refund</th>
                            </tr>
                        </thead>
                        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(row, index) in form.items"
                                :key="row.transaction_item_id"
                                :data-nav-row="index"
                                class="align-top"
                                :class="rowNavClass(index)"
                            >
                                <td class="px-2.5 py-2 whitespace-nowrap table-sticky-col">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[220px] truncate"
                                        :title="row.product_name"
                                    >
                                        {{ row.product_name }}
                                    </div>
                                    <div
                                        v-if="row.is_recipe_item"
                                        class="text-[10px] text-amber-700"
                                    >
                                        Item ber-resep: disarankan Scrap
                                    </div>
                                </td>
                                <td
                                    class="px-2.5 py-2.5 text-right tabular-nums text-slate-700 whitespace-nowrap"
                                >
                                    {{ row.remaining_returnable_qty }}
                                </td>
                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'qty_returned_' + index"
                                        v-model="row.qty_returned"
                                        size="sm"
                                        :select-on-focus="true"
                                        placeholder="0"
                                        min="0"
                                        :max="row.remaining_returnable_qty"
                                        step="any"
                                        :disabled="row.remaining_returnable_qty <= 0"
                                        :error="rowQtyError(row)"
                                    />
                                </td>
                                <td class="px-2 py-2">
                                    <DropdownField
                                        :id="'disposition_' + index"
                                        v-model="row.disposition"
                                        size="sm"
                                        :options="dispositionOptionsFor(row)"
                                        :disabled="!row.is_tracked"
                                    />
                                </td>
                                <td
                                    class="px-2.5 py-2.5 text-right tabular-nums text-slate-700 whitespace-nowrap"
                                >
                                    {{ formatIDR(row.unit_price) }}
                                </td>
                                <td
                                    class="px-2.5 py-2.5 text-right tabular-nums font-semibold text-slate-800 whitespace-nowrap"
                                >
                                    {{ formatIDR(estimatedByItem[row.transaction_item_id] || 0) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <!-- Ringkasan Kalkulasi Proporsional -->
                <div
                    class="rounded-lg bg-slate-50 border border-slate-200 p-3 grid grid-cols-2 sm:grid-cols-3 gap-2 text-xs"
                >
                    <div>
                        <div class="text-slate-500">Subtotal Retur</div>
                        <div class="font-semibold text-slate-800 tabular-nums">
                            {{ formatIDR(previewTotals.subtotal) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-slate-500">Diskon Proporsional</div>
                        <div class="font-semibold text-slate-700 tabular-nums">
                            -{{ formatIDR(previewTotals.discount) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-slate-500">Pajak Proporsional</div>
                        <div class="font-semibold text-slate-700 tabular-nums">
                            +{{ formatIDR(previewTotals.tax) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-slate-500">Total Estimasi Refund</div>
                        <div class="font-bold text-slate-900 tabular-nums">
                            {{ formatIDR(previewTotals.total) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-slate-500">Potong Piutang AR</div>
                        <div class="font-bold text-sky-700 tabular-nums">
                            {{ formatIDR(previewTotals.arCredit) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-slate-500">Refund Kas / Bank</div>
                        <div class="font-bold text-amber-700 tabular-nums">
                            {{ formatIDR(previewTotals.cashRefund) }}
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <DraftFormFooter
            :processing="form.processing"
            :saving-draft="savingDraft"
            :show-draft-button="canUseDraft"
            @cancel="handleCancel"
            @save-draft="saveDraft()"
        >
            <template #primary>
                <button
                    type="button"
                    class="btn btn-main cursor-pointer"
                    :disabled="isSubmitDisabled"
                    @click="submit()"
                >
                    {{ requiresSupervision ? 'Ajukan Persetujuan' : 'Simpan & Terapkan' }}
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faRotateLeft, faSpinner } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import Switch from '@/Components/Form/Switch.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import TextField from '@/Components/Form/TextField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'

const props = defineProps({
    document: { type: Object, default: null },
    initialDraft: { type: Object, default: null },
    paymentMethods: { type: Array, default: () => [] },
    requiresSupervision: { type: Boolean, default: false },
    hasCashFlowFeature: { type: Boolean, default: false },
    initialTransactionId: { type: String, default: null },
})

const { getOptions, enums } = useEnum()

const isMounted = ref(false)
const isReady = ref(false)
const isLoadingTx = ref(false)
const errorMessage = ref('')
const selectedTx = ref(null)
const selectedTxLabel = ref('')

const isEditMode = computed(() => Boolean(props.document?.id))

const round4 = value => Math.round(Number(value || 0) * 10000) / 10000

const toDateTimeLocal = value => {
    if (!value) return ''
    const d = new Date(value)
    if (Number.isNaN(d.getTime())) {
        return String(value).slice(0, 16).replace(' ', 'T')
    }
    const pad = n => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

const refundMethodEnum = computed(() => enums.value?.SalesReturnRefundMethod || {})
const dispositionEnum = computed(() => enums.value?.SalesReturnDisposition || {})

const refundMethodOptions = computed(() => getOptions('SalesReturnRefundMethod') || [])
const dispositionOptions = computed(() => getOptions('SalesReturnDisposition') || [])
const paymentMethodOptions = computed(() =>
    (props.paymentMethods || []).map(pm => ({
        value: String(pm.id),
        label: pm.name,
    }))
)

const form = useForm({
    transaction_id: props.document?.transaction_id || props.initialTransactionId || '',
    refund_method: props.document?.refund_method || '',
    payment_method_id: props.document?.payment_method_id
        ? String(props.document.payment_method_id)
        : '',
    post_to_cash_flow: Boolean(props.document?.post_to_cash_flow),
    return_date: toDateTimeLocal(props.document?.return_date),
    reason: props.document?.reason || '',
    notes: props.document?.notes || '',
    is_draft: true,
    items: [],
})

const {
    draftMeta,
    staleWarnings,
    savingDraft,
    canUseDraft,
    saveDraft,
    draftSaverFn,
    applyDraftId,
    onPublished,
} = useDocumentDraft({
    documentType: 'sales_return',
    isEdit: isEditMode,
    initialDraft: props.initialDraft,
    getOutletId: () => selectedTx.value?.outlet_id || null,
    getPayload: () => ({
        transaction_id: form.transaction_id || null,
        transaction_code: selectedTxLabel.value || selectedTx.value?.transaction_number || null,
        refund_method: form.refund_method || '',
        payment_method_id: form.payment_method_id || null,
        post_to_cash_flow: Boolean(form.post_to_cash_flow),
        return_date: form.return_date || null,
        reason: form.reason || '',
        notes: form.notes || '',
        items: form.items.map(r => ({
            transaction_item_id: r.transaction_item_id,
            qty_returned: Number(r.qty_returned || 0),
            disposition: r.disposition,
        })),
    }),
    getSummaryMeta: () => ({
        transaction_id: form.transaction_id || null,
        transaction_code: selectedTxLabel.value || selectedTx.value?.transaction_number || null,
        item_count: form.items.filter(r => Number(r.qty_returned || 0) > 0).length,
    }),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const { tableBodyRef, activeRowContext, rowNavClass } = useTableKeyboardNav({
    getRowContext: idx => {
        const row = form.items[idx]
        if (!row) return null
        return {
            index: idx,
            title: row.product_name,
            subtitle: `Sisa retur: ${row.remaining_returnable_qty}`,
        }
    },
})

const showPaymentMethodField = computed(() => {
    const method = form.refund_method
    return method === refundMethodEnum.value.Cash || method === refundMethodEnum.value.BankTransfer
})

const dispositionOptionsFor = row => {
    if (!row.is_tracked) {
        return dispositionOptions.value.filter(opt => opt.value === dispositionEnum.value.NoStock)
    }
    return dispositionOptions.value
}

const rowQtyError = row => {
    const qty = Number(row.qty_returned || 0)
    if (qty > Number(row.remaining_returnable_qty || 0) + 0.0001) {
        return `Maks. ${row.remaining_returnable_qty}`
    }
    return ''
}

const hasReturnQty = computed(() => form.items.some(r => Number(r.qty_returned || 0) > 0))
const hasInvalidQty = computed(() => form.items.some(r => Boolean(rowQtyError(r))))

const isSubmitDisabled = computed(
    () =>
        form.processing ||
        !isReady.value ||
        !selectedTx.value ||
        !hasReturnQty.value ||
        hasInvalidQty.value ||
        !form.isDirty
)

// Kalkulasi proporsional diskon & pajak menyamai SalesReturnService::buildPreparedItems()
const previewCalculation = computed(() => {
    const byItem = {}
    if (!selectedTx.value) {
        return {
            byItem,
            totals: {
                subtotal: 0,
                discount: 0,
                tax: 0,
                total: 0,
                arCredit: 0,
                cashRefund: 0,
            },
        }
    }

    const txSubtotal = Number(selectedTx.value.subtotal || 0)
    const sumItemDiscounts = (selectedTx.value.items || []).reduce(
        (sum, item) => sum + Number(item.discount_amount || 0),
        0
    )
    const txDiscountTotal = Number(selectedTx.value.discount_amount || 0)
    const txLevelDiscount = Math.max(0, txDiscountTotal - sumItemDiscounts)
    const txTax = Number(selectedTx.value.tax_amount || 0)
    const txNetBase = Math.max(0, txSubtotal - txDiscountTotal)

    let subtotal = 0
    let discount = 0
    let tax = 0
    let total = 0

    for (const row of form.items) {
        const qtyReturned = Math.max(0, Number(row.qty_returned || 0))
        if (qtyReturned <= 0) {
            byItem[row.transaction_item_id] = 0
            continue
        }

        const qtySold = Number(row.qty_sold || 0)
        const unitPrice = Number(row.unit_price || 0)
        const ratio = qtySold > 0 ? qtyReturned / qtySold : 0
        const lineSubtotal = round4(unitPrice * qtyReturned)
        const itemDiscountShare = round4(Number(row.discount_amount || 0) * ratio)
        const txDiscountShare =
            txSubtotal > 0 && txLevelDiscount > 0
                ? round4(txLevelDiscount * (lineSubtotal / txSubtotal))
                : 0
        const discountReturned = Math.min(lineSubtotal, round4(itemDiscountShare + txDiscountShare))
        const netLine = Math.max(0, lineSubtotal - discountReturned)
        const taxReturned = txTax > 0 && txNetBase > 0 ? round4(txTax * (netLine / txNetBase)) : 0
        const subtotalRefund = round4(netLine + taxReturned)

        byItem[row.transaction_item_id] = subtotalRefund
        subtotal += lineSubtotal
        discount += discountReturned
        tax += taxReturned
        total += subtotalRefund
    }

    const maxRefundable = Math.max(
        0,
        Number(selectedTx.value.total || 0) - Number(selectedTx.value.already_refunded_total || 0)
    )
    const cappedTotal = total > maxRefundable + 0.01 ? round4(maxRefundable) : round4(total)
    const arCredit = Math.min(Number(selectedTx.value.balance_due || 0), cappedTotal)
    const cashRefund = Math.max(0, round4(cappedTotal - arCredit))

    return {
        byItem,
        totals: {
            subtotal: round4(subtotal),
            discount: round4(discount),
            tax: round4(tax),
            total: cappedTotal,
            arCredit: round4(arCredit),
            cashRefund,
        },
    }
})

const estimatedByItem = computed(() => previewCalculation.value.byItem)
const previewTotals = computed(() => previewCalculation.value.totals)

const hydrateDefaultRefundMethod = () => {
    if (!form.refund_method && refundMethodEnum.value.CreditNote) {
        form.refund_method = refundMethodEnum.value.CreditNote
    }
}

const selectTransaction = async (transactionId, hydrateAsClean = false) => {
    if (!transactionId) return
    errorMessage.value = ''
    isLoadingTx.value = true
    try {
        const res = await axios.get(
            route('transactions.sales-returns.transactions.preview', transactionId),
            { params: { exclude_return_id: props.document?.id } }
        )
        selectedTx.value = res.data?.data
        form.transaction_id = String(selectedTx.value.id)
        selectedTxLabel.value = selectedTx.value.invoice_number
            ? `${selectedTx.value.invoice_number} (${selectedTx.value.transaction_number})`
            : selectedTx.value.transaction_number

        const existingMap = new Map(
            (props.document?.items || []).map(i => [String(i.transaction_item_id), i])
        )
        form.items = (selectedTx.value?.items || []).map(item => {
            const existing = existingMap.get(String(item.transaction_item_id))
            return {
                ...item,
                qty_returned: existing ? Number(existing.qty_returned) : 0,
                disposition: existing ? existing.disposition : item.default_disposition,
            }
        })

        hydrateDefaultRefundMethod()

        if (hydrateAsClean) {
            await nextTick()
            form.defaults()
        }
        isReady.value = true
    } catch (e) {
        errorMessage.value =
            e.response?.data?.message || 'Gagal memuat rincian transaksi asal. Silakan coba lagi.'
        isReady.value = true
    } finally {
        isLoadingTx.value = false
    }
}

const onTransactionPicked = item => {
    if (item?.id) {
        selectTransaction(item.id, false)
    }
}

const resetTransaction = () => {
    selectedTx.value = null
    selectedTxLabel.value = ''
    form.transaction_id = ''
    form.items = []
    form.clearErrors()
}

const submit = () => {
    errorMessage.value = ''
    if (!hasReturnQty.value) {
        errorMessage.value = 'Isi jumlah retur minimal pada 1 barang terlebih dahulu.'
        return
    }

    form.transform(data => {
        const mapped = {
            transaction_id: data.transaction_id,
            refund_method: data.refund_method,
            payment_method_id: showPaymentMethodField.value ? data.payment_method_id || null : null,
            post_to_cash_flow: Boolean(data.post_to_cash_flow),
            return_date: data.return_date || null,
            reason: data.reason,
            notes: data.notes || null,
            is_draft: false,
            items: data.items
                .filter(r => Number(r.qty_returned || 0) > 0)
                .map(r => ({
                    transaction_item_id: r.transaction_item_id,
                    qty_returned: Number(r.qty_returned),
                    disposition: r.disposition,
                })),
        }
        return isEditMode.value ? mapped : applyDraftId(mapped)
    })

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                if (!isEditMode.value) onPublished()
                forceClose()
            }
        },
        onError: errs => {
            errorMessage.value = Object.values(errs).flat().join(' ')
        },
    }

    if (isEditMode.value) {
        form.put(route('transactions.sales-returns.update', props.document.id), options)
    } else {
        form.post(route('transactions.sales-returns.store'), options)
    }
}

onMounted(async () => {
    isMounted.value = true
    hydrateDefaultRefundMethod()

    if (props.document?.transaction_id) {
        await selectTransaction(props.document.transaction_id, true)
    } else if (props.initialDraft?.payload && !isEditMode.value) {
        const p = props.initialDraft.payload
        if (p.transaction_id) {
            await selectTransaction(p.transaction_id, false)
        }
        if (p.refund_method) form.refund_method = p.refund_method
        if (p.payment_method_id) form.payment_method_id = p.payment_method_id
        if (p.post_to_cash_flow !== undefined) form.post_to_cash_flow = Boolean(p.post_to_cash_flow)
        if (p.return_date) form.return_date = p.return_date
        if (p.reason !== undefined) form.reason = p.reason || ''
        if (p.notes !== undefined) form.notes = p.notes || ''
        if (Array.isArray(p.items) && form.items.length > 0) {
            p.items.forEach(saved => {
                const match = form.items.find(
                    r => String(r.transaction_item_id) === String(saved.transaction_item_id)
                )
                if (match) {
                    match.qty_returned = Number(saved.qty_returned ?? saved.qty ?? 0)
                    if (saved.disposition) match.disposition = saved.disposition
                }
            })
        }
        await nextTick()
        form.defaults()
        isReady.value = true
    } else if (props.initialTransactionId) {
        await selectTransaction(props.initialTransactionId, false)
    } else {
        await nextTick()
        form.defaults()
        isReady.value = true
    }
})
</script>
