<template>
    <div class="space-y-3">
        <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />
        <!-- Tipe Transaksi Kas -->
            <div class="grid grid-cols-2 gap-2">
                <button
                    type="button"
                    class="p-2.5 rounded-xl border text-xs font-semibold transition-colors cursor-pointer"
                    :class="
                        selectedType === 'cash_out'
                            ? 'border-rose-500 bg-rose-50 text-rose-700'
                            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                    "
                    @click="switchType('cash_out')"
                >
                    Kas Keluar (Pengeluaran)
                </button>
                <button
                    type="button"
                    class="p-2.5 rounded-xl border text-xs font-semibold transition-colors cursor-pointer"
                    :class="
                        selectedType === 'cash_in'
                            ? 'border-emerald-500 bg-emerald-50 text-emerald-700'
                            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                    "
                    @click="switchType('cash_in')"
                >
                    Kas Masuk (Pemasukan)
                </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <AsyncOutletDropdown
                    v-model="form.outlet_id"
                    label="Outlet"
                    :disabled="isEdit"
                    :error="form.errors.outlet_id"
                    size="sm"
                />

                <TextField
                    id="cf_date"
                    v-model="form.transaction_date"
                    type="date"
                    label="Tanggal Transaksi"
                    :error="form.errors.transaction_date"
                    size="sm"
                />

                <DropdownField
                    id="cf_category"
                    v-model="form.cash_category_id"
                    label="Kategori Kas"
                    placeholder="Pilih kategori..."
                    :options="filteredCategoryOptions"
                    :error="form.errors.cash_category_id"
                    size="sm"
                />

                <DropdownField
                    id="cf_payment_method"
                    v-model="form.payment_method_id"
                    label="Sumber Dana / Metode"
                    placeholder="Pilih sumber dana..."
                    :options="paymentMethodOptions"
                    :error="form.errors.payment_method_id"
                    size="sm"
                />

                <NumberField
                    id="cf_amount"
                    v-model="form.amount"
                    label="Nominal (Rp)"
                    :error="form.errors.amount"
                    size="sm"
                />

                <TextField
                    id="cf_counterparty"
                    v-model="form.counterparty_name"
                    :label="selectedType === 'cash_in' ? 'Penyetor / Pihak Terkait' : 'Penerima / Vendor'"
                    placeholder="Misal: PLN / Karyawan / Pemilik"
                    :error="form.errors.counterparty_name"
                    size="sm"
                />
            </div>

            <!-- Opsi Hybrid Link ke Shift Kasir Aktif -->
            <div
                v-if="canShowShiftLinker"
                class="p-3 rounded-xl border border-sky-200 bg-sky-50/70 space-y-2"
            >
                <label class="flex items-center justify-between cursor-pointer select-none">
                    <div class="pr-3">
                        <div class="text-xs font-semibold text-sky-900">
                            Tautkan ke Laci Shift Kasir Aktif
                        </div>
                        <div class="text-[11px] text-sky-700">
                            Otomatis mencatat mutasi pada <code>shift_cash_logs</code> agar
                            hitungan kas laci tetap klop saat kasir tutup shift.
                        </div>
                    </div>
                    <Switch v-model="form.link_to_active_shift" size="sm" />
                </label>

                <DropdownField
                    v-if="form.link_to_active_shift"
                    id="cf_shift_id"
                    v-model="form.shift_id"
                    label="Pilih Shift Terbuka"
                    :options="openShiftOptions"
                    :error="form.errors.shift_id"
                    size="sm"
                />
            </div>

            <TextareaField
                id="cf_description"
                v-model="form.description"
                label="Keterangan / Uraian Transaksi"
                placeholder="Jelaskan keperluan kas masuk atau pengeluaran..."
                rows="2"
                :error="form.errors.description"
                size="sm"
            />

            <!-- Lampiran Bukti -->
            <div class="space-y-1">
                <label class="label !text-xs">
                    Lampiran Bukti / Kuitansi (JPG, PNG, WEBP, PDF maks 5MB)
                    <span v-if="isAttachmentRequired" class="text-danger">* Wajib</span>
                </label>
                <input
                    type="file"
                    accept=".jpg,.jpeg,.png,.webp,.pdf"
                    class="form sm"
                    @change="onFileChange"
                />
                <span v-if="form.errors.attachment" class="form-feedback text-danger">
                    {{ form.errors.attachment }}
                </span>
            </div>

        <DraftFormFooter
            :processing="form.processing"
            :saving-draft="savingDraft"
            :show-draft-button="canUseDraft"
            @cancel="handleCancel()"
            @save-draft="saveDraft()"
        >
            <template #primary>
                <button
                    v-if="willRequireApproval"
                    type="button"
                    class="btn btn-main cursor-pointer"
                    :disabled="form.processing || !form.cash_category_id || Number(form.amount) <= 0"
                    @click="submit('submit_approval')"
                >
                    Ajukan Persetujuan
                </button>
                <button
                    v-else
                    type="button"
                    class="btn btn-main cursor-pointer"
                    :disabled="form.processing || !form.cash_category_id || Number(form.amount) <= 0"
                    @click="submit('post')"
                >
                    Catat Kas
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import AsyncOutletDropdown from '@/Components/Form/AsyncOutletDropdown.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import Switch from '@/Components/Form/Switch.vue'
import TextField from '@/Components/Form/TextField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard.js'
import { useDocumentDraft } from '@/Composable/useDocumentDraft.js'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'

const props = defineProps({
    cashTransactionId: {
        type: String,
        default: null,
    },
    initialData: {
        type: Object,
        default: null,
    },
    initialOptions: {
        type: Object,
        default: null,
    },
    initialDraft: {
        type: Object,
        default: null,
    },
})

const { can, selectedOutlet } = useAuth()
const { enums } = useEnum()

const isEdit = computed(() => Boolean(props.cashTransactionId))
const isHydrating = ref(true)
const isReady = ref(false)
const selectedType = ref('cash_out')

const categories = ref([])
const paymentMethods = ref([])
const openShifts = ref([])
const settings = ref({
    allow_link_to_active_shift: true,
    require_attachment: false,
    attachment_threshold_amount: 0,
    require_approval: false,
    approval_threshold_amount: 0,
})

const form = useForm({
    outlet_id: selectedOutlet.value?.id || '',
    cash_category_id: '',
    payment_method_id: '',
    shift_id: '',
    link_to_active_shift: false,
    transaction_date: new Date().toISOString().slice(0, 10),
    amount: '',
    counterparty_name: '',
    description: '',
    attachment: null,
    action: 'post',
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
    documentType: 'cash_flow',
    isEdit,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id || null,
    hasBinaryFiles: () => Boolean(form.attachment),
    getPayload: () => ({
        outlet_id: form.outlet_id || null,
        type: selectedType.value,
        cash_category_id: form.cash_category_id || '',
        payment_method_id: form.payment_method_id || '',
        shift_id: form.shift_id || '',
        link_to_active_shift: Boolean(form.link_to_active_shift),
        transaction_date: form.transaction_date || '',
        amount: form.amount,
        counterparty_name: form.counterparty_name || '',
        description: form.description || '',
    }),
    getSummaryMeta: () => ({
        flow_type: selectedType.value,
        estimated_total: Number(form.amount || 0) || null,
    }),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const filteredCategoryOptions = computed(() =>
    categories.value
        .filter(c => c.type === selectedType.value)
        .map(c => ({ value: c.id, label: c.name }))
)

const paymentMethodOptions = computed(() =>
    paymentMethods.value.map(pm => ({ value: pm.id, label: pm.name }))
)

const openShiftOptions = computed(() =>
    openShifts.value.map(s => ({
        value: s.id,
        label: `${s.shift_number} (${s.cashier_name})`,
    }))
)

const selectedPaymentMethod = computed(() =>
    paymentMethods.value.find(pm => pm.id === form.payment_method_id)
)

const canShowShiftLinker = computed(() => {
    return (
        Boolean(settings.value?.allow_link_to_active_shift) &&
        openShifts.value.length > 0 &&
        String(selectedPaymentMethod.value?.type || '').toLowerCase() === 'cash'
    )
})

const isAttachmentRequired = computed(() => {
    if (!settings.value?.require_attachment) return false
    const threshold = Number(settings.value.attachment_threshold_amount || 0)
    return threshold <= 0 || Number(form.amount || 0) >= threshold
})

const willRequireApproval = computed(() => {
    if (selectedType.value !== 'cash_out' || !settings.value?.require_approval) return false
    if (can(enums.value?.PermissionEnum?.CASH_FLOW_APPROVE)) return false
    const threshold = Number(settings.value.approval_threshold_amount || 0)
    return threshold <= 0 || Number(form.amount || 0) >= threshold
})

const switchType = type => {
    selectedType.value = type
    form.cash_category_id = filteredCategoryOptions.value[0]?.value || ''
}

const onFileChange = e => {
    form.attachment = e.target.files?.[0] || null
}

const applyOptions = data => {
    categories.value = data?.categories || []
    paymentMethods.value = data?.payment_methods || []
    openShifts.value = data?.open_shifts || []
    if (data?.settings) {
        settings.value = data.settings
    }

    if (!isEdit.value) {
        if (!form.cash_category_id) {
            form.cash_category_id = filteredCategoryOptions.value[0]?.value || ''
        }
        if (!form.payment_method_id && paymentMethods.value.length > 0) {
            form.payment_method_id = paymentMethods.value[0].id
        }
    }
    if (openShifts.value.length > 0 && !form.shift_id) {
        form.shift_id = openShifts.value[0].id
    }
}

const loadOptions = async outletId => {
    if (!outletId) return
    const res = await axios.get(route('transactions.cash-flows.form-options'), {
        params: { outlet_id: outletId },
    })
    applyOptions(res.data?.data || {})
}

watch(
    () => form.outlet_id,
    async newId => {
        if (!newId || isHydrating.value) return
        await loadOptions(newId)
    }
)

watch(canShowShiftLinker, allowed => {
    if (!isReady.value) return
    if (!allowed) {
        form.link_to_active_shift = false
    }
})

onMounted(async () => {
    isHydrating.value = true
    try {
        if (isEdit.value) {
            let tx = props.initialData
            if (!tx) {
                const res = await axios.get(
                    route('transactions.cash-flows.show', props.cashTransactionId)
                )
                tx = res.data?.data
            }
            if (tx) {
                form.outlet_id = tx.outlet_id
                if (props.initialOptions) {
                    applyOptions(props.initialOptions)
                } else {
                    await loadOptions(tx.outlet_id)
                }
                selectedType.value = tx.type || 'cash_out'
                form.cash_category_id = tx.cash_category_id || ''
                form.payment_method_id = tx.payment_method_id || ''
                form.shift_id = tx.shift_id || ''
                form.link_to_active_shift = Boolean(tx.shift_id)
                form.transaction_date = tx.transaction_date?.slice(0, 10) || form.transaction_date
                form.amount = Number(tx.amount || 0)
                form.counterparty_name = tx.counterparty_name || ''
                form.description = tx.description || ''
            }
        } else if (props.initialDraft?.payload) {
            const p = props.initialDraft.payload
            if (p.outlet_id) {
                form.outlet_id = String(p.outlet_id)
                await loadOptions(form.outlet_id)
            }
            if (p.type) selectedType.value = p.type
            if (p.cash_category_id) form.cash_category_id = p.cash_category_id
            if (p.payment_method_id) form.payment_method_id = p.payment_method_id
            if (p.shift_id) form.shift_id = p.shift_id
            if (p.link_to_active_shift !== undefined) {
                form.link_to_active_shift = Boolean(p.link_to_active_shift)
            }
            if (p.transaction_date) form.transaction_date = p.transaction_date
            if (p.amount !== undefined) form.amount = p.amount
            if (p.counterparty_name !== undefined) form.counterparty_name = p.counterparty_name || ''
            if (p.description !== undefined) form.description = p.description || ''
        } else if (props.initialOptions) {
            applyOptions(props.initialOptions)
        } else if (form.outlet_id) {
            await loadOptions(form.outlet_id)
        }
    } finally {
        await nextTick()
        isHydrating.value = false
        form.defaults()
        isReady.value = true
    }
})

const submit = actionType => {
    form.action = actionType
    if (isEdit.value) {
        form.transform(data => ({ ...data, _method: 'PUT' })).post(
            route('transactions.cash-flows.update', props.cashTransactionId),
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => forceClose(),
            }
        )
    } else {
        form.transform(data => applyDraftId({ ...data })).post(
            route('transactions.cash-flows.store'),
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onSuccess: page => {
                    if (!page.props.app?.flash?.failed) {
                        onPublished()
                        forceClose()
                    }
                },
            }
        )
    }
}
</script>
