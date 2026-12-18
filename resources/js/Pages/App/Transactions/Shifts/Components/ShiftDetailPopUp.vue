<template>
    <div v-if="shift" class="space-y-4 pb-20">
        <!-- Status & Header Info -->
        <div
            class="flex justify-between items-start bg-slate-50 p-4 rounded-lg border border-slate-200"
        >
            <div>
                <h2 class="font-bold text-lg text-slate-800">
                    {{ shift.shift_number || 'Shift Kasir' }}
                </h2>
                <div class="text-xs text-slate-500 mt-0.5">
                    Buka: {{ formatDateTimeSimple(shift.created_at) }}
                </div>
                <div v-if="shift.closed_at" class="text-xs text-slate-500">
                    Tutup: {{ formatDateTimeSimple(shift.closed_at) }}
                </div>
            </div>
            <div class="flex flex-col items-end gap-1">
                <span
                    class="badge"
                    :class="$enums.ShiftStatus._meta[shift.status]?.color || 'badge-gray'"
                >
                    {{ $enums.ShiftStatus._meta[shift.status]?.label || shift.status }}
                </span>
            </div>
        </div>

        <!-- Cashier & Outlet Info -->
        <div class="grid grid-cols-2 gap-4 text-sm bg-white p-4 rounded-lg border border-slate-200">
            <div>
                <span class="text-xs text-slate-500 block mb-0.5">Kasir</span>
                <span class="font-medium text-slate-800">{{ shift.user?.name || '-' }}</span>
                <span v-if="shift.user?.email" class="text-xs text-slate-500 block">
                    {{ shift.user.email }}
                </span>
            </div>
            <div>
                <span class="text-xs text-slate-500 block mb-0.5">Outlet</span>
                <span class="font-medium text-slate-800">{{ shift.outlet?.name || '-' }}</span>
            </div>
            <div>
                <span class="text-xs text-slate-500 block mb-0.5">Perangkat POS</span>
                <span class="font-medium text-slate-800">{{
                    shift.outlet_device?.device_name || '-'
                }}</span>
            </div>
            <div v-if="shift.closed_by_user?.name">
                <span class="text-xs text-slate-500 block mb-0.5">Ditutup Oleh</span>
                <span class="font-medium text-slate-800">{{ shift.closed_by_user.name }}</span>
            </div>
        </div>

        <!-- Ringkasan Kas (X/Z Report Summary) -->
        <div class="space-y-2 text-sm bg-slate-50 p-4 rounded-lg border border-slate-200">
            <h3 class="text-xs font-semibold text-slate-700 uppercase tracking-wider mb-2">
                Ringkasan Kas
            </h3>

            <div class="flex justify-between">
                <span class="text-slate-500">Saldo Awal Buka Shift</span>
                <span class="font-medium">{{ formatCurrency(shift.opening_cash) }}</span>
            </div>
            <div
                v-if="
                    shift.expected_opening_cash !== null &&
                    shift.expected_opening_cash !== undefined
                "
                class="flex justify-between text-xs pl-3"
            >
                <span class="text-slate-400">
                    Bawaan Shift Sebelumnya
                    <template v-if="shift.previous_shift?.shift_number">
                        ({{ shift.previous_shift.shift_number }})
                    </template>
                </span>
                <span class="text-slate-600">
                    {{ formatCurrency(shift.expected_opening_cash) }}
                    <span
                        v-if="Number(shift.opening_discrepancy || 0) !== 0"
                        class="font-semibold ml-1"
                        :class="
                            Number(shift.opening_discrepancy) > 0
                                ? 'text-amber-600'
                                : 'text-rose-600'
                        "
                    >
                        ({{ Number(shift.opening_discrepancy) > 0 ? '+' : ''
                        }}{{ formatCurrency(shift.opening_discrepancy) }})
                    </span>
                </span>
            </div>
            <div v-if="shift.opening_note" class="text-xs text-slate-500 pl-3 italic">
                Catatan Buka: "{{ shift.opening_note }}"
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500">Total Penjualan</span>
                <span class="font-medium">{{ formatCurrency(shift.total_sales) }}</span>
            </div>
            <div
                v-if="paymentBreakdown.length > 0"
                class="pl-3 py-1.5 border-l-2 border-slate-200 space-y-1 bg-slate-50/60 rounded-r-md pr-2"
            >
                <div class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
                    Rincian per Metode Pembayaran
                </div>
                <div
                    v-for="item in paymentBreakdown"
                    :key="item.payment_method_id || item.name"
                    class="flex justify-between items-center text-xs"
                >
                    <span class="text-slate-600">
                        {{ item.name }}
                        <span class="text-[11px] text-slate-400">({{ item.payment_count }}x)</span>
                    </span>
                    <span class="font-medium text-slate-800">{{
                        formatCurrency(item.total_amount)
                    }}</span>
                </div>
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500">Total Kas Masuk (Cash In)</span>
                <span class="font-medium text-success">+{{ formatCurrency(totalCashIn) }}</span>
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500">Total Kas Keluar (Cash Out)</span>
                <span class="font-medium text-danger">-{{ formatCurrency(totalCashOut) }}</span>
            </div>

            <div class="pt-2 mt-2 border-t border-slate-200 flex justify-between font-semibold">
                <span class="text-slate-700">Kas Harapan (Expected)</span>
                <span class="text-slate-900">{{ formatCurrency(shift.expected_cash) }}</span>
            </div>

            <template v-if="shift.status === $enums.ShiftStatus.Closed">
                <div class="flex justify-between font-semibold pt-1">
                    <span class="text-slate-700">Kas Aktual (Closing)</span>
                    <span class="text-slate-900">{{ formatCurrency(shift.closing_cash) }}</span>
                </div>

                <div class="pt-2 mt-2 border-t border-dashed border-slate-200 space-y-1.5">
                    <div class="text-[11px] font-semibold text-slate-600 uppercase tracking-wider">
                        Alokasi Kas Akhir Laci
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Kas Disetor / Diambil</span>
                        <span class="font-semibold text-emerald-700">{{
                            formatCurrency(shift.deposited_cash ?? 0)
                        }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Saldo Kas Ditahan (Modal Next)</span>
                        <span class="font-semibold text-sky-700">{{
                            formatCurrency(shift.retained_cash ?? 0)
                        }}</span>
                    </div>
                </div>

                <div v-if="shift.closing_note" class="text-xs text-slate-600 pt-1 italic">
                    Catatan Tutup: "{{ shift.closing_note }}"
                </div>

                <div class="p-3 mt-3 rounded-lg border" :class="discrepancyClass">
                    <div class="flex justify-between font-bold text-sm">
                        <span>Selisih (Discrepancy)</span>
                        <span>{{ formatCurrency(discrepancyAmount) }}</span>
                    </div>
                    <div v-if="discrepancyAmount > 0" class="text-xs mt-1">
                        Uang fisik lebih besar dari sistem (Surplus).
                    </div>
                    <div v-else-if="discrepancyAmount < 0" class="text-xs mt-1">
                        Uang fisik lebih sedikit dari sistem (Minus / Defisit).
                    </div>
                    <div v-else class="text-xs mt-1">Saldo klop / seimbang.</div>
                </div>
            </template>
            <template v-else>
                <div
                    class="p-3 mt-3 bg-blue-50 text-blue-700 rounded-lg text-center text-xs border border-blue-200"
                >
                    Shift masih aktif. Saldo aktual kas fisik belum diinput oleh kasir.
                </div>
            </template>
        </div>

        <!-- Riwayat Pergerakan Kas (Cash Logs) -->
        <div class="space-y-2">
            <h3 class="text-xs font-semibold text-slate-700 uppercase tracking-wider">
                Riwayat Pergerakan Kas (Cash In / Out)
            </h3>

            <div
                v-if="!(shift.cash_logs?.length || shift.cashLogs?.length)"
                class="text-center py-6 text-xs text-slate-400 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
            >
                Belum ada catatan pergerakan kas.
            </div>

            <DrawerTableContainer v-else aria-label="Riwayat pergerakan kas shift" class="bg-white">
                <table class="w-full text-xs text-left min-w-[640px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                    >
                        <tr>
                            <th class="px-2.5 py-2 min-w-[140px]">Waktu</th>
                            <th class="px-2.5 py-2 min-w-[110px]">Tipe</th>
                            <th class="px-2.5 py-2 min-w-[220px]">Keterangan</th>
                            <th class="px-2.5 py-2 min-w-[125px] text-right">Nominal</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr
                            v-for="log in shift.cash_logs || shift.cashLogs"
                            :key="log.id"
                            class="align-top whitespace-nowrap hover:bg-slate-50/60"
                        >
                            <td class="px-2.5 py-2 text-slate-600">
                                {{ formatDateTimeSimple(log.created_at) }}
                            </td>
                            <td class="px-2.5 py-2">
                                <span
                                    class="badge"
                                    :class="
                                        $enums.ShiftCashLogType._meta[log.type]?.color ||
                                        'badge-gray'
                                    "
                                >
                                    {{ $enums.ShiftCashLogType._meta[log.type]?.label || log.type }}
                                </span>
                            </td>
                            <td class="px-2.5 py-2 text-slate-600">
                                <div
                                    class="max-w-[220px] truncate"
                                    :title="log.description || log.note || '-'"
                                >
                                    {{ log.description || log.note || '-' }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 text-right font-medium">
                                <span
                                    v-if="log.type === $enums.ShiftCashLogType.CashOut"
                                    class="text-danger"
                                    >-</span
                                >
                                <span v-else class="text-success">+</span>
                                {{ formatCurrency(log.amount) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>
        </div>

        <!-- Teleport Actions to Drawer Footer -->
        <Teleport v-if="isMounted" to="#popUpFooter">
            <div class="flex items-center justify-between gap-2 w-full">
                <button
                    v-if="shift?.status === $enums.ShiftStatus.Open"
                    v-can="'transaction.validation_supervision'"
                    type="button"
                    class="btn btn-danger btn-sm cursor-pointer"
                    @click="openForceClose"
                >
                    Tutup Shift Paksa
                </button>
                <span v-else></span>
                <button type="button" class="btn btn-flat btn-sm" @click="popUpStore.close()">
                    Tutup
                </button>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { usePopUpStore } from '@/store/popup'
import { formatDateTimeSimple } from '@/Composable/date'
import { formatIDR as formatCurrency } from '@/Composable/currency-format'
import { useEnum } from '@/Composable/useEnum'
import ForceCloseShiftPopUp from './ForceCloseShiftPopUp.vue'

const props = defineProps({
    shiftId: {
        type: String,
        required: true,
    },
    initialData: {
        type: Object,
        default: null,
    },
})

const popUpStore = usePopUpStore()

const openForceClose = () => {
    if (!shift.value) return
    popUpStore.open({
        title: 'Tutup Shift Paksa',
        subTitle: `Shift #${shift.value.shift_number}`,
        size: 'md',
        component: ForceCloseShiftPopUp,
        props: {
            shift: shift.value,
        },
    })
}
const { enums } = useEnum()

const isMounted = ref(false)
const shift = computed(() => props.initialData)
const paymentBreakdown = computed(() => {
    const raw = shift.value?.payment_breakdown || shift.value?.live_summary?.payment_breakdown || []
    return Array.isArray(raw) ? raw : []
})

const totalCashIn = computed(() => {
    const logs = shift.value?.cash_logs || shift.value?.cashLogs || []
    return logs
        .filter(log => log.type === enums.ShiftCashLogType?.CashIn || log.type === 'cash_in')
        .reduce((sum, log) => sum + Number(log.amount || 0), 0)
})

const totalCashOut = computed(() => {
    const logs = shift.value?.cash_logs || shift.value?.cashLogs || []
    return logs
        .filter(log => log.type === enums.ShiftCashLogType?.CashOut || log.type === 'cash_out')
        .reduce((sum, log) => sum + Number(log.amount || 0), 0)
})

const discrepancyAmount = computed(() => {
    if (!shift.value) return 0
    return Number(shift.value.closing_cash || 0) - Number(shift.value.expected_cash || 0)
})

const discrepancyClass = computed(() => {
    const diff = discrepancyAmount.value
    if (diff === 0) return 'bg-emerald-50 text-emerald-800 border-emerald-200'
    if (diff > 0) return 'bg-amber-50 text-amber-800 border-amber-200'
    return 'bg-rose-50 text-rose-800 border-rose-200'
})

onMounted(() => {
    isMounted.value = true
})
</script>
