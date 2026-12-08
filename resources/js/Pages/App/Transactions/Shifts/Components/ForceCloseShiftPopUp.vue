<template>
    <form class="space-y-4" @submit.prevent="submitForm">
        <div
            class="p-3.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-xs leading-relaxed"
        >
            <p class="font-semibold text-amber-900 mb-1">Perhatian Penutupan Paksa</p>
            <p>
                Gunakan tindakan ini hanya jika perangkat POS rusak, hilang, atau tidak dapat
                menutup shift secara normal. Nilai ekspektasi kas dihitung dari transaksi dan log
                kas yang sudah masuk ke server.
            </p>
        </div>

        <div class="rounded-lg border border-slate-200 bg-white p-4 space-y-2 text-sm">
            <div class="flex items-center justify-between text-xs text-slate-500">
                <span>Shift</span>
                <span class="font-semibold text-slate-800">#{{ shift.shift_number }}</span>
            </div>
            <div class="flex items-center justify-between text-xs text-slate-500">
                <span>Kasir</span>
                <span class="font-medium text-slate-800">{{ shift.user?.name || '-' }}</span>
            </div>
            <div class="flex items-center justify-between text-xs text-slate-500">
                <span>Perangkat POS</span>
                <span class="font-medium text-slate-800">{{
                    shift.outlet_device?.device_name || '-'
                }}</span>
            </div>

            <template v-if="resolvedSummary">
                <hr class="border-slate-100 my-2" />
                <div class="flex items-center justify-between text-xs">
                    <span class="text-slate-500">Modal Awal</span>
                    <span class="font-medium text-slate-700">{{
                        formatCurrency(resolvedSummary.opening_cash)
                    }}</span>
                </div>
                <div class="flex items-center justify-between text-xs">
                    <span class="text-slate-500"
                        >Penjualan Tunai ({{ resolvedSummary.transaction_count }} transaksi)</span
                    >
                    <span class="font-medium text-emerald-700"
                        >+{{ formatCurrency(resolvedSummary.cash_sales) }}</span
                    >
                </div>
                <div
                    v-if="Number(resolvedSummary.non_cash_sales || 0) > 0"
                    class="flex items-center justify-between text-xs"
                >
                    <span class="text-slate-500">Penjualan Non-Tunai</span>
                    <span class="font-medium text-slate-700">{{
                        formatCurrency(resolvedSummary.non_cash_sales)
                    }}</span>
                </div>
                <div
                    v-if="Number(resolvedSummary.cash_in || 0) > 0"
                    class="flex items-center justify-between text-xs"
                >
                    <span class="text-slate-500">Kas Masuk</span>
                    <span class="font-medium text-emerald-700"
                        >+{{ formatCurrency(resolvedSummary.cash_in) }}</span
                    >
                </div>
                <div
                    v-if="Number(resolvedSummary.cash_out || 0) > 0"
                    class="flex items-center justify-between text-xs"
                >
                    <span class="text-slate-500">Kas Keluar</span>
                    <span class="font-medium text-rose-700"
                        >-{{ formatCurrency(resolvedSummary.cash_out) }}</span
                    >
                </div>
                <div
                    class="flex items-center justify-between pt-2 border-t border-slate-100 text-sm font-semibold"
                >
                    <span class="text-slate-800">Ekspektasi Kas Sistem</span>
                    <span class="text-slate-900">{{
                        formatCurrency(resolvedSummary.expected_cash)
                    }}</span>
                </div>
            </template>
        </div>

        <NumberField
            id="closing_cash"
            v-model="form.closing_cash"
            label="Kas Aktual Saat Ini (Rp)"
            placeholder="Masukkan jumlah uang fisik di laci kasir"
            :error="form.errors.closing_cash"
            required
        />

        <NumberField
            id="retained_cash"
            v-model="form.retained_cash"
            label="Kas Disimpan di Laci / Retained (Rp)"
            placeholder="0"
            :error="form.errors.retained_cash"
        />

        <div
            class="grid grid-cols-2 gap-3 rounded-lg bg-slate-50 p-3 border border-slate-200 text-xs"
        >
            <div>
                <span class="text-slate-500 block mb-0.5">Kas Disetor (Otomatis)</span>
                <span class="font-semibold text-slate-900">{{
                    formatCurrency(depositedCash)
                }}</span>
            </div>
            <div>
                <span class="text-slate-500 block mb-0.5">Estimasi Selisih Kas</span>
                <span
                    class="font-semibold"
                    :class="
                        discrepancy < 0
                            ? 'text-rose-600'
                            : discrepancy > 0
                              ? 'text-amber-600'
                              : 'text-emerald-600'
                    "
                >
                    {{ discrepancy > 0 ? '+' : '' }}{{ formatCurrency(discrepancy) }}
                </span>
            </div>
        </div>

        <TextareaField
            id="closing_note"
            v-model="form.closing_note"
            label="Alasan Tutup Shift Paksa"
            placeholder="Contoh: Tablet kasir rusak total / tidak bisa menyambung kembali"
            rows="3"
            :error="form.errors.closing_note"
            required
        />

        <Teleport v-if="isMounted" to="#popUpFooter">
            <div class="flex items-center justify-end gap-2 w-full">
                <button
                    type="button"
                    class="btn btn-secondary btn-sm px-4 py-2 rounded-lg cursor-pointer"
                    :disabled="form.processing"
                    @click="handleCancel"
                >
                    Batal
                </button>
                <button
                    type="button"
                    class="btn btn-danger btn-sm px-4 py-2 rounded-lg font-medium cursor-pointer"
                    :disabled="form.processing || !canSubmit"
                    @click="submitForm"
                >
                    {{ form.processing ? 'Memproses...' : 'Tutup Shift Paksa' }}
                </button>
            </div>
        </Teleport>
    </form>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import NumberField from '@/Components/Form/NumberField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'

const props = defineProps({
    shift: {
        type: Object,
        required: true,
    },
    liveSummary: {
        type: Object,
        default: null,
    },
    onSuccess: {
        type: Function,
        default: null,
    },
})

const isMounted = ref(false)

const resolvedSummary = computed(() => props.liveSummary || props.shift?.live_summary || null)

const defaultClosingCash = Number(
    resolvedSummary.value?.expected_cash ?? props.shift?.opening_cash ?? 0
)

const form = useForm({
    closing_cash: String(Math.max(0, Math.round(defaultClosingCash))),
    retained_cash: '0',
    deposited_cash: String(Math.max(0, Math.round(defaultClosingCash))),
    closing_note: '',
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

const closingCashNum = computed(() => Math.max(0, Number(form.closing_cash || 0)))
const retainedCashNum = computed(() =>
    Math.min(closingCashNum.value, Math.max(0, Number(form.retained_cash || 0)))
)
const depositedCash = computed(() => Math.max(0, closingCashNum.value - retainedCashNum.value))
const expectedCashNum = computed(() =>
    Number(resolvedSummary.value?.expected_cash ?? props.shift?.opening_cash ?? 0)
)
const discrepancy = computed(() => closingCashNum.value - expectedCashNum.value)

const canSubmit = computed(
    () => form.closing_cash !== '' && String(form.closing_note || '').trim().length >= 5
)

const submitForm = () => {
    form.transform(data => ({
        closing_cash: Math.max(0, Number(data.closing_cash || 0)),
        retained_cash: Math.min(
            Math.max(0, Number(data.closing_cash || 0)),
            Math.max(0, Number(data.retained_cash || 0))
        ),
        deposited_cash: depositedCash.value,
        closing_note: String(data.closing_note || '').trim(),
    })).post(route('transactions.shifts.force-close', props.shift.id), {
        preserveScroll: true,
        onSuccess: () => {
            forceClose()
            props.onSuccess?.()
        },
    })
}

onMounted(() => {
    isMounted.value = true
})
</script>
