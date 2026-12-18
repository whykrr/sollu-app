<template>
    <div v-if="transaction" class="space-y-4 pb-24 text-left">
        <!-- Status & Header Info -->
        <div
            class="flex justify-between items-start bg-slate-50 p-4 rounded-xl border border-slate-200"
        >
            <div>
                <div class="flex items-center gap-2 mb-1">
                    <span
                        class="px-2 py-0.5 rounded text-[10px] font-bold tracking-wide uppercase bg-emerald-100 text-emerald-800 border border-emerald-200"
                    >
                        Penjualan Langsung
                    </span>
                    <span
                        v-if="transaction.type"
                        class="px-2 py-0.5 rounded text-[10px] font-medium bg-slate-200 text-slate-700"
                    >
                        {{ getLabel('TransactionTypeEnum', transaction.type) }}
                    </span>
                </div>
                <h2 class="font-bold text-base sm:text-lg text-slate-800 font-mono">
                    {{ transaction.transaction_number }}
                </h2>
                <div class="text-xs text-slate-500 mt-1">
                    {{
                        formatDateTimeSimple(transaction.transaction_date || transaction.created_at)
                    }}
                </div>
            </div>
            <div class="flex flex-col items-end gap-1.5">
                <span class="badge" :class="getStatusBadgeClass(transaction.status)">
                    {{ getLabel('TransactionStatus', transaction.status) }}
                </span>
            </div>
        </div>

        <!-- Void Info Alert -->
        <div
            v-if="transaction.status === 'void'"
            class="bg-rose-50 border border-rose-200 rounded-xl p-3.5 text-xs text-rose-800 space-y-1"
        >
            <div class="font-bold">Transaksi Di-Void</div>
            <div v-if="transaction.voided_by?.name">
                Oleh: {{ transaction.voided_by.name }}
                <span v-if="transaction.voided_at">
                    ({{ formatDateTimeSimple(transaction.voided_at) }})
                </span>
            </div>
            <div v-if="transaction.void_reason">Alasan: {{ transaction.void_reason }}</div>
        </div>

        <!-- Outlet, Cashier, Shift & Customer Info -->
        <div
            class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs bg-white p-3.5 rounded-xl border border-slate-200"
        >
            <div>
                <h3 class="font-bold text-slate-500 uppercase tracking-wider text-[10px] mb-1">
                    Outlet & Kasir
                </h3>
                <p class="text-slate-800 font-semibold text-sm">
                    {{ transaction.outlet?.name || '-' }}
                </p>
                <p class="text-slate-500 text-[11px] mt-0.5">
                    Kasir: {{ transaction.creator?.name || transaction.shift?.user?.name || '-' }}
                </p>
                <p
                    v-if="
                        transaction.shift?.user?.name &&
                        transaction.creator?.name &&
                        transaction.shift.user.name !== transaction.creator.name
                    "
                    class="text-slate-400 text-[10px]"
                >
                    Shift dibuka oleh: {{ transaction.shift.user.name }}
                </p>
                <p v-if="transaction.shift?.shift_number" class="text-slate-500 text-[11px]">
                    Shift: {{ transaction.shift.shift_number }}
                    <span
                        v-if="transaction.shift_status === 'closed'"
                        class="ml-1 px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 text-[10px] font-semibold"
                    >
                        Tutup
                    </span>
                </p>
            </div>
            <div>
                <h3 class="font-bold text-slate-500 uppercase tracking-wider text-[10px] mb-1">
                    Pelanggan
                </h3>
                <p class="text-slate-800 font-semibold text-sm">
                    {{ transaction.customer?.name || 'Pelanggan Umum' }}
                </p>
                <p v-if="transaction.customer?.phone" class="text-slate-500 text-[11px] mt-0.5">
                    {{ transaction.customer.phone }}
                </p>
            </div>
        </div>

        <!-- Items Table -->
        <div class="space-y-2.5">
            <h3 class="text-xs font-bold text-slate-700 uppercase tracking-wider">Rincian Item</h3>
            <DrawerTableContainer aria-label="Rincian item penjualan langsung">
                <table class="w-full text-xs text-left min-w-[640px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                    >
                        <tr>
                            <th class="px-2.5 py-2 w-10 text-center">#</th>
                            <th class="px-2.5 py-2 min-w-[220px]">Item</th>
                            <th class="px-2.5 py-2 min-w-[90px] text-center">Qty</th>
                            <th class="px-2.5 py-2 min-w-[115px] text-right">Harga</th>
                            <th class="px-2.5 py-2 min-w-[105px] text-right">Diskon</th>
                            <th class="px-2.5 py-2 min-w-[120px] text-right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr
                            v-for="(item, index) in transaction.items"
                            :key="item.id"
                            class="align-top whitespace-nowrap hover:bg-slate-50/60"
                        >
                            <td class="px-2.5 py-2 text-center text-slate-400 font-semibold">
                                {{ index + 1 }}
                            </td>
                            <td class="px-2.5 py-2">
                                <div
                                    class="font-semibold text-slate-800 max-w-[220px] truncate"
                                    :title="item.product_name"
                                >
                                    {{ item.product_name }}
                                </div>
                                <div class="text-[11px] text-slate-500 flex items-center gap-1.5">
                                    <span>SKU: {{ item.sku || '-' }}</span>
                                    <span>•</span>
                                    <span>{{ item.uom_name || 'Pcs' }}</span>
                                </div>
                                <div
                                    v-if="
                                        Array.isArray(item.modifiers) && item.modifiers.length > 0
                                    "
                                    class="text-[10px] text-slate-500 mt-0.5 max-w-[220px] truncate"
                                    :title="
                                        item.modifiers
                                            .map(
                                                m =>
                                                    m.modifier_name || m.name || m.option_name || ''
                                            )
                                            .filter(Boolean)
                                            .join(', ')
                                    "
                                >
                                    +
                                    {{
                                        item.modifiers
                                            .map(
                                                m =>
                                                    m.modifier_name || m.name || m.option_name || ''
                                            )
                                            .filter(Boolean)
                                            .join(', ')
                                    }}
                                </div>
                                <div
                                    v-if="item.notes"
                                    class="text-[10px] text-slate-400 italic max-w-[220px] truncate"
                                    :title="item.notes"
                                >
                                    Catatan: {{ item.notes }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 text-center font-medium">
                                {{ Number(item.qty) }} {{ item.uom_name || '' }}
                            </td>
                            <td class="px-2.5 py-2 text-right">{{ formatCurrency(item.price) }}</td>
                            <td class="px-2.5 py-2 text-right text-rose-600">
                                {{
                                    Number(item.discount_amount) > 0
                                        ? '-' + formatCurrency(item.discount_amount)
                                        : '-'
                                }}
                            </td>
                            <td class="px-2.5 py-2 text-right font-bold text-slate-800">
                                {{ formatCurrency(item.subtotal) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>
        </div>

        <!-- Financial Summary -->
        <div class="space-y-2 text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
            <div class="flex justify-between text-slate-600">
                <span>Subtotal Produk:</span>
                <span class="font-medium text-slate-800">{{
                    formatCurrency(transaction.subtotal)
                }}</span>
            </div>
            <div
                v-if="Number(transaction.discount_amount || transaction.discount_value) > 0"
                class="flex justify-between text-rose-600"
            >
                <span>
                    Diskon {{ transaction.promo_name ? `(${transaction.promo_name})` : 'Struk' }}:
                </span>
                <span class="font-semibold"
                    >-{{
                        formatCurrency(transaction.discount_amount || transaction.discount_value)
                    }}</span
                >
            </div>
            <div
                v-if="Number(transaction.service_charge_amount) > 0"
                class="flex justify-between text-slate-600"
            >
                <span>Biaya Layanan:</span>
                <span class="font-medium text-slate-800">{{
                    formatCurrency(transaction.service_charge_amount)
                }}</span>
            </div>
            <div
                v-if="Number(transaction.tax_amount) > 0"
                class="flex justify-between text-slate-600"
            >
                <span>Pajak (PPN):</span>
                <span class="font-medium text-slate-800">{{
                    formatCurrency(transaction.tax_amount)
                }}</span>
            </div>
            <div
                class="flex justify-between border-t border-slate-200 pt-2 mt-1 text-sm font-bold text-slate-900"
            >
                <span>Grand Total:</span>
                <span class="text-base text-main">{{ formatCurrency(transaction.total) }}</span>
            </div>

            <div
                v-if="Number(transaction.total_paid) > 0"
                class="flex justify-between text-emerald-700 font-semibold pt-1"
            >
                <span>Total Dibayar:</span>
                <span>{{ formatCurrency(transaction.total_paid) }}</span>
            </div>

            <div
                v-if="totalChangeAmount > 0"
                class="flex justify-between text-slate-600 font-medium"
            >
                <span>Kembalian:</span>
                <span>{{ formatCurrency(totalChangeAmount) }}</span>
            </div>
        </div>

        <!-- Payments History -->
        <div v-if="transaction.payments && transaction.payments.length > 0" class="space-y-2.5">
            <div class="flex items-center justify-between">
                <h3 class="text-xs font-bold text-slate-700 uppercase tracking-wider">
                    Metode Pembayaran
                </h3>
                <button
                    v-if="transaction.can_correct_payment && !isEditingPayment"
                    type="button"
                    class="btn btn-outline-primary btn-xs h-[26px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="startPaymentCorrection"
                >
                    <FontAwesomeIcon :icon="faPenToSquare" class="text-[10px]" />
                    <span>Ubah Metode Bayar</span>
                </button>
            </div>

            <div v-if="!isEditingPayment" class="space-y-2">
                <div
                    v-for="payment in transaction.payments"
                    :key="payment.id"
                    class="flex justify-between items-center text-xs bg-white p-3 rounded-xl border border-slate-200"
                >
                    <div>
                        <div class="font-bold text-slate-800">
                            {{ payment.payment_method?.name || 'Tunai' }}
                        </div>
                        <div
                            v-if="payment.payment_reference"
                            class="text-[10px] text-slate-500 font-mono"
                        >
                            Ref: {{ payment.payment_reference }}
                        </div>
                        <div class="text-[10px] text-slate-400">
                            {{ formatDateTimeSimple(payment.payment_date || payment.created_at) }}
                        </div>
                    </div>
                    <div class="text-right">
                        <div class="font-bold text-emerald-600 text-sm">
                            {{ formatCurrency(payment.amount) }}
                        </div>
                        <div
                            v-if="Number(payment.change_amount) > 0"
                            class="text-[10px] text-slate-500"
                        >
                            Kembali: {{ formatCurrency(payment.change_amount) }}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Inline Payment Method Correction Form -->
            <div
                v-else
                class="bg-amber-50/50 border border-amber-200 rounded-xl p-3.5 space-y-3 text-xs"
            >
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="font-bold text-slate-800">Koreksi Metode Pembayaran</div>
                        <div class="text-[11px] text-slate-600 mt-0.5">
                            Total pembayaran bersih wajib sama dengan
                            <strong class="font-mono">{{
                                formatCurrency(expectedNetTotal)
                            }}</strong
                            >.
                        </div>
                    </div>
                </div>

                <div
                    v-if="transaction.shift_status === 'closed'"
                    class="p-2.5 rounded-lg bg-amber-100/80 border border-amber-300 text-amber-900 text-[11px]"
                >
                    <strong>Shift sudah ditutup:</strong> Anda hanya dapat mengubah metode
                    <strong>Non-Tunai ↔ Non-Tunai</strong>. Perubahan Tunai ↔ Non-Tunai dikunci
                    demi menjaga integritas setoran kas fisik.
                </div>

                <div class="space-y-2">
                    <div
                        v-for="(row, idx) in correctionRows"
                        :key="idx"
                        class="bg-white p-2.5 rounded-lg border border-slate-200 space-y-2"
                    >
                        <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end">
                            <div class="sm:col-span-5">
                                <label class="block text-[10px] font-semibold text-slate-600 mb-1"
                                    >Metode Pembayaran</label
                                >
                                <select
                                    v-model="row.payment_method_id"
                                    class="select select-bordered select-xs w-full h-8 text-xs"
                                    @change="onMethodChange(row)"
                                >
                                    <option
                                        v-for="method in selectableMethods"
                                        :key="method.id"
                                        :value="method.id"
                                        :disabled="isMethodDisabledForClosedShift(method, row)"
                                    >
                                        {{ method.name }}
                                        {{ method.is_cash ? '(Tunai)' : '' }}
                                        {{
                                            isMethodDisabledForClosedShift(method, row)
                                                ? '— Terkunci'
                                                : ''
                                        }}
                                    </option>
                                </select>
                            </div>
                            <div class="sm:col-span-3">
                                <label class="block text-[10px] font-semibold text-slate-600 mb-1"
                                    >Nominal</label
                                >
                                <input
                                    v-model.number="row.amount"
                                    type="number"
                                    min="0"
                                    step="any"
                                    class="input input-bordered input-xs w-full h-8 text-xs font-mono"
                                />
                            </div>
                            <div class="sm:col-span-3">
                                <label class="block text-[10px] font-semibold text-slate-600 mb-1"
                                    >Kembalian</label
                                >
                                <input
                                    v-model.number="row.change_amount"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :disabled="!isCashSelected(row.payment_method_id)"
                                    class="input input-bordered input-xs w-full h-8 text-xs font-mono disabled:bg-slate-100"
                                />
                            </div>
                            <div class="sm:col-span-1 flex justify-end">
                                <button
                                    v-if="correctionRows.length > 1"
                                    type="button"
                                    class="btn btn-ghost btn-xs text-rose-600 cursor-pointer"
                                    title="Hapus baris"
                                    @click="correctionRows.splice(idx, 1)"
                                >
                                    <FontAwesomeIcon :icon="faTrash" />
                                </button>
                            </div>
                        </div>

                        <div v-if="getMethodReferencePolicy(row.payment_method_id) !== 'hidden'">
                            <label class="block text-[10px] font-semibold text-slate-600 mb-1">
                                Nomor Referensi
                                <span
                                    v-if="
                                        getMethodReferencePolicy(row.payment_method_id) ===
                                        'mandatory'
                                    "
                                    class="text-rose-600"
                                    >*</span
                                >
                            </label>
                            <input
                                v-model="row.payment_reference"
                                type="text"
                                class="input input-bordered input-xs w-full h-8 text-xs font-mono"
                                placeholder="Contoh: RRN / No. Ref QRIS / EDC"
                            />
                        </div>
                    </div>
                </div>

                <div class="flex items-center justify-between text-[11px]">
                    <button
                        type="button"
                        class="text-main font-semibold hover:underline cursor-pointer"
                        @click="addCorrectionRow"
                    >
                        + Tambah Metode (Split)
                    </button>
                    <span
                        class="font-mono font-semibold"
                        :class="isNetTotalMatched ? 'text-emerald-700' : 'text-rose-600'"
                    >
                        Total Bersih: {{ formatCurrency(correctionNetTotal) }}
                    </span>
                </div>

                <div>
                    <label class="block text-[10px] font-semibold text-slate-600 mb-1">
                        Alasan Koreksi <span class="text-rose-600">*</span>
                    </label>
                    <textarea
                        v-model="correctionReason"
                        rows="2"
                        class="textarea textarea-bordered w-full text-xs"
                        placeholder="Contoh: Kasir salah pilih Tunai padahal pelanggan bayar QRIS"
                    ></textarea>
                </div>

                <div
                    v-if="correctionError"
                    class="p-2 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-[11px]"
                >
                    {{ correctionError }}
                </div>

                <div class="flex items-center justify-end gap-2 pt-1">
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-xs h-[28px] cursor-pointer"
                        :disabled="isSubmittingCorrection"
                        @click="cancelPaymentCorrection"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        class="btn btn-main btn-xs h-[28px] cursor-pointer"
                        :disabled="isSubmittingCorrection || !isNetTotalMatched"
                        @click="submitPaymentCorrection"
                    >
                        {{ isSubmittingCorrection ? 'Menyimpan...' : 'Simpan Koreksi' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Payment Correction Audit History -->
        <div
            v-if="
                Array.isArray(transaction.payment_correction_logs) &&
                transaction.payment_correction_logs.length > 0
            "
            class="space-y-2"
        >
            <h3 class="text-xs font-bold text-slate-700 uppercase tracking-wider">
                Riwayat Koreksi Pembayaran
            </h3>
            <div class="space-y-1.5">
                <div
                    v-for="log in transaction.payment_correction_logs"
                    :key="log.id"
                    class="text-[11px] bg-slate-50 border border-slate-200 rounded-lg p-2.5 space-y-0.5"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-slate-700">{{ log.actor_name }}</span>
                        <span class="text-[10px] text-slate-400">
                            {{ formatDateTimeSimple(log.created_at) }}
                        </span>
                    </div>
                    <div class="text-slate-600">{{ log.description }}</div>
                </div>
            </div>
        </div>

        <!-- Teleport Actions to Footer -->
        <Teleport v-if="isMounted" to="#popUpFooter">
            <div class="flex items-center justify-end gap-2 w-full">
                <button
                    v-if="transaction.status === 'completed'"
                    v-feature.hide="$enums.FeatureEnum.SALES_RETURN"
                    v-can="$enums.PermissionEnum.SALES_RETURN_CREATE"
                    type="button"
                    class="btn btn-outline-primary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="openSalesReturn"
                >
                    <FontAwesomeIcon :icon="faRotateLeft" class="text-[11px]" />
                    <span>Buat Retur Penjualan</span>
                </button>
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px]"
                    @click="popUpStore.close()"
                >
                    Tutup
                </button>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPenToSquare, faRotateLeft, faTrash } from '@fortawesome/free-solid-svg-icons'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { usePopUpStore } from '@/store/popup'
import { useEnum } from '@/Composable/useEnum.js'
import { formatIDR as formatCurrency } from '@/Composable/currency-format'
import { formatDateTimeSimple } from '@/Composable/date'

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

const popUpStore = usePopUpStore()
const { getLabel, getColor } = useEnum()
const isMounted = ref(false)
const localTransaction = ref(props.initialData)
const transaction = computed(() => localTransaction.value || props.initialData)

watch(
    () => props.initialData,
    val => {
        if (val) localTransaction.value = val
    }
)

const isEditingPayment = ref(false)
const isSubmittingCorrection = ref(false)
const correctionReason = ref('')
const correctionError = ref('')
const correctionRows = ref([])

const selectableMethods = computed(() => transaction.value?.available_payment_methods || [])
const expectedNetTotal = computed(() => {
    const tx = transaction.value
    if (!tx) return 0
    return Number(tx.total_paid > 0 ? tx.total_paid : tx.total || 0)
})
const correctionNetTotal = computed(() => {
    return correctionRows.value.reduce((sum, row) => {
        const amt = Number(row.amount || 0)
        const chg = Number(row.change_amount || 0)
        return sum + Math.max(0, amt - chg)
    }, 0)
})
const isNetTotalMatched = computed(() => {
    return Math.abs(correctionNetTotal.value - expectedNetTotal.value) <= 0.01
})

const getMethodById = id => selectableMethods.value.find(m => m.id === id) || null
const isCashSelected = id => Boolean(getMethodById(id)?.is_cash)
const getMethodReferencePolicy = id => getMethodById(id)?.reference_policy || 'optional'

const isMethodDisabledForClosedShift = (method, row) => {
    if (transaction.value?.shift_status !== 'closed') return false
    const currentMethod = getMethodById(row.payment_method_id)
    if (!currentMethod) return false
    // Prevent switching between cash and non-cash on a closed shift
    return Boolean(method.is_cash) !== Boolean(currentMethod.is_cash)
}

const onMethodChange = row => {
    if (!isCashSelected(row.payment_method_id)) {
        row.change_amount = 0
    }
    if (getMethodReferencePolicy(row.payment_method_id) === 'hidden') {
        row.payment_reference = ''
    }
}

const startPaymentCorrection = () => {
    const payments = transaction.value?.payments || []
    correctionRows.value = payments.map(p => ({
        payment_method_id: p.payment_method_id,
        amount: Number(p.amount || 0),
        change_amount: Number(p.change_amount || 0),
        payment_reference: p.payment_reference || '',
    }))
    correctionReason.value = ''
    correctionError.value = ''
    isEditingPayment.value = true
}

const cancelPaymentCorrection = () => {
    isEditingPayment.value = false
    correctionError.value = ''
}

const addCorrectionRow = () => {
    const remaining = Math.max(0, expectedNetTotal.value - correctionNetTotal.value)
    const preferred =
        selectableMethods.value.find(m =>
            transaction.value?.shift_status === 'closed' ? !m.is_cash : true
        ) || selectableMethods.value[0]
    correctionRows.value.push({
        payment_method_id: preferred?.id || '',
        amount: remaining,
        change_amount: 0,
        payment_reference: '',
    })
}

const submitPaymentCorrection = async () => {
    correctionError.value = ''
    if (!correctionReason.value.trim()) {
        correctionError.value = 'Alasan koreksi wajib diisi.'
        return
    }
    isSubmittingCorrection.value = true
    try {
        await axios.put(
            route('transactions.direct-sales.payment-method.update', transaction.value.id),
            {
                reason: correctionReason.value.trim(),
                payments: correctionRows.value.map(r => ({
                    payment_method_id: r.payment_method_id,
                    amount: Number(r.amount || 0),
                    change_amount: isCashSelected(r.payment_method_id)
                        ? Number(r.change_amount || 0)
                        : 0,
                    payment_reference: r.payment_reference || null,
                })),
            }
        )
        const refreshed = await axios.get(
            route('transactions.direct-sales.show', transaction.value.id)
        )
        localTransaction.value = refreshed.data?.data ?? refreshed.data
        isEditingPayment.value = false
    } catch (error) {
        correctionError.value =
            error.response?.data?.message || 'Gagal menyimpan koreksi metode pembayaran.'
    } finally {
        isSubmittingCorrection.value = false
    }
}

const getStatusBadgeClass = status => {
    const color = getColor('TransactionStatus', status)
    if (!color) return 'badge-neutral'
    return color.startsWith('badge-') ? color : `badge-${color}`
}

const totalChangeAmount = computed(() => {
    const payments = transaction.value?.payments || []
    return payments.reduce((sum, payment) => sum + Number(payment.change_amount || 0), 0)
})

const openSalesReturn = () => {
    const id = transaction.value?.id
    if (!id) return
    popUpStore.close()
    router.visit(route('transactions.sales-returns.index', { transaction_id: id }))
}

onMounted(() => {
    isMounted.value = true
})
</script>
