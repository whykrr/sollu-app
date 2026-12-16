<template>
    <div class="space-y-3">
        <!-- Ringkasan Tagihan -->
        <div class="p-3 bg-slate-50 border border-slate-200 rounded-xl space-y-1.5 text-xs">
            <div class="flex justify-between">
                <span class="text-slate-500">Nomor Faktur</span>
                <span class="font-mono font-bold text-slate-800">{{
                    transaction.invoice?.invoice_number || transaction.transaction_number
                }}</span>
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500">Total Tagihan</span>
                <span class="font-semibold text-slate-800">{{
                    formatCurrency(transaction.total)
                }}</span>
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500">Sudah Dibayar</span>
                <span class="font-semibold text-emerald-700">{{
                    formatCurrency(transaction.total_paid)
                }}</span>
            </div>
            <div class="flex justify-between border-t border-slate-200 pt-1.5">
                <span class="font-semibold text-slate-700">Sisa Tagihan</span>
                <span class="font-bold text-rose-600 text-sm">{{
                    formatCurrency(transaction.balance_due)
                }}</span>
            </div>
        </div>

        <DropdownField
            id="pay_method_id"
            v-model="form.payment_method_id"
            label="Metode Pembayaran"
            placeholder="Pilih metode pembayaran..."
            :options="paymentMethodOptions"
            :error="form.errors.payment_method_id"
            size="sm"
        />

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <div>
                <NumberField
                    id="pay_amount"
                    v-model="form.amount"
                    label="Nominal Pembayaran (Rp)"
                    :error="form.errors.amount"
                    size="sm"
                />
                <div class="flex items-center gap-1.5 mt-1">
                    <button
                        type="button"
                        class="btn btn-xs btn-flat border border-slate-200 text-[11px]"
                        @click="form.amount = Number(transaction.balance_due)"
                    >
                        Bayar Penuh
                    </button>
                    <button
                        type="button"
                        class="btn btn-xs btn-flat border border-slate-200 text-[11px]"
                        @click="form.amount = Math.round(Number(transaction.balance_due) / 2)"
                    >
                        50%
                    </button>
                </div>
            </div>

            <TextField
                id="pay_date"
                v-model="form.payment_date"
                type="date"
                label="Tanggal Pembayaran"
                :error="form.errors.payment_date"
                size="sm"
            />
        </div>

        <TextField
            id="pay_ref"
            v-model="form.payment_reference"
            label="No. Referensi / Bukti Transfer"
            placeholder="Misal: TRF-BCA-1029"
            :error="form.errors.payment_reference"
            size="sm"
        />

        <TextareaField
            id="pay_notes"
            v-model="form.notes"
            label="Catatan Pembayaran"
            rows="2"
            :error="form.errors.notes"
            size="sm"
        />

        <Teleport to="#popUpFooter">
            <button
                type="button"
                class="btn btn-flat btn-sm"
                :disabled="form.processing"
                @click="handleCancel()"
            >
                Batal
            </button>
            <button
                type="button"
                class="btn btn-main btn-sm"
                :disabled="form.processing || Number(form.amount) <= 0"
                @click="submit"
            >
                Simpan Pembayaran
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import TextField from '@/Components/Form/TextField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard.js'

const props = defineProps({
    transaction: {
        type: Object,
        required: true,
    },
    onSaved: {
        type: Function,
        default: null,
    },
    initialMethods: {
        type: Array,
        default: null,
    },
})

const methods = ref(props.initialMethods || [])

const form = useForm({
    payment_method_id: props.initialMethods?.[0]?.id || '',
    amount: Number(props.transaction.balance_due || 0),
    payment_date: new Date().toISOString().slice(0, 10),
    payment_reference: '',
    notes: '',
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

const paymentMethodOptions = computed(() =>
    methods.value.map(pm => ({
        value: pm.id,
        label: pm.name,
    }))
)

onMounted(async () => {
    if (props.initialMethods !== null) {
        form.defaults()
        return
    }
    try {
        const res = await axios.get(route('api.internal.payment-methods.index'), {
            params: { outlet_id: props.transaction.outlet_id },
        })
        methods.value = res.data?.data || []
        if (methods.value.length > 0 && !form.payment_method_id) {
            form.payment_method_id = methods.value[0].id
            form.defaults()
        }
    } catch (e) {
        console.error('Gagal memuat metode pembayaran:', e)
    }
})

const submit = () => {
    form.post(route('transactions.invoices.payments.store', props.transaction.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            forceClose()
            if (typeof props.onSaved === 'function') {
                props.onSaved()
            }
        },
    })
}
</script>
