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
                    Kasir: {{ transaction.shift?.user?.name || transaction.creator?.name || '-' }}
                </p>
                <p v-if="transaction.shift?.shift_number" class="text-slate-500 text-[11px]">
                    Shift: {{ transaction.shift.shift_number }}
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
            <h3 class="text-xs font-bold text-slate-700 uppercase tracking-wider">
                Metode Pembayaran
            </h3>
            <div class="space-y-2">
                <div
                    v-for="payment in transaction.payments"
                    :key="payment.id"
                    class="flex justify-between items-center text-xs bg-white p-3 rounded-xl border border-slate-200 shadow-2xs"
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
    <div v-else class="flex justify-center items-center h-64">
        <div class="animate-pulse flex flex-col items-center">
            <div class="h-8 w-8 bg-slate-200 rounded-full mb-4"></div>
            <div class="h-4 w-28 bg-slate-200 rounded"></div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faRotateLeft } from '@fortawesome/free-solid-svg-icons'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification.js'
import { useEnum } from '@/Composable/useEnum.js'
import { formatIDR as formatCurrency } from '@/Composable/currency-format'
import { formatDateTimeSimple } from '@/Composable/date'

const props = defineProps({
    transactionId: {
        type: String,
        required: true,
    },
})

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { getLabel, getColor } = useEnum()
const isMounted = ref(false)
const transaction = ref(null)

const getStatusBadgeClass = status => {
    const color = getColor('TransactionStatus', status)
    if (!color) return 'badge-neutral'
    return color.startsWith('badge-') ? color : `badge-${color}`
}

const totalChangeAmount = computed(() => {
    const payments = transaction.value?.payments || []
    return payments.reduce((sum, payment) => sum + Number(payment.change_amount || 0), 0)
})

const fetchDetail = async () => {
    try {
        const response = await axios.get(
            route('transactions.direct-sales.show', props.transactionId)
        )
        transaction.value = response.data.data
    } catch {
        modalStore.alert({
            type: 'danger',
            title: 'Gagal Memuat Transaksi',
            message: 'Terjadi kesalahan saat memuat detail penjualan langsung.',
            confirmText: 'Tutup',
        })
        popUpStore.close()
    }
}

const openSalesReturn = () => {
    const id = transaction.value?.id
    if (!id) return
    popUpStore.close()
    router.visit(route('transactions.sales-returns.index', { transaction_id: id }))
}

onMounted(() => {
    isMounted.value = true
    fetchDetail()
})
</script>
