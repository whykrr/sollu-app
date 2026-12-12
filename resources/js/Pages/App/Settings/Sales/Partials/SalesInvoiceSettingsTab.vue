<template>
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
        <div class="lg:col-span-7 flex flex-col gap-4">
            <!-- Card 1: Format Penomoran Faktur -->
            <div class="bg-white rounded-xl border border-slate-200 p-5">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-4 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faFileInvoiceDollar" class="text-main" />
                    <span>Penomoran Dokumen Faktur</span>
                </h3>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <TextField
                        id="si_invoice_prefix"
                        v-model="form.sales_invoice.invoice_prefix"
                        label="Awalan Nomor (Prefix)"
                        placeholder="INV"
                        maxlength="10"
                        :error="form.errors['sales_invoice.invoice_prefix']"
                    />

                    <DropdownField
                        id="si_invoice_reset_period"
                        v-model="form.sales_invoice.invoice_reset_period"
                        label="Periode Reset Urutan"
                        :options="resetPeriodOptions"
                        :error="form.errors['sales_invoice.invoice_reset_period']"
                    />

                    <div class="sm:col-span-2">
                        <TextField
                            id="si_invoice_number_format"
                            v-model="form.sales_invoice.invoice_number_format"
                            label="Template Format Nomor Faktur"
                            placeholder="{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}"
                            :error="form.errors['sales_invoice.invoice_number_format']"
                        />
                        <p class="text-[11px] text-slate-400 mt-1">
                            Token tersedia:
                            <code>{PREFIX}</code>, <code>{YYYY}</code>, <code>{YY}</code>,
                            <code>{MM}</code>, <code>{DD}</code>, <code>{OUTLET}</code>,
                            <code>{SEQ:4}</code>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Card 2: Termin, Stok & Kebijakan Harga -->
            <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-2 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faCalendarAlt" class="text-main" />
                    <span>Termin Pembayaran, Stok &amp; Harga</span>
                </h3>

                <SelectionGroupField
                    id="si_default_due_days"
                    v-model="selectedDueTerm"
                    label="Default Jatuh Tempo Pembayaran"
                    :options="dueTermOptions"
                />

                <div v-if="selectedDueTerm === 'custom'">
                    <NumberField
                        id="si_custom_due_days"
                        v-model="form.sales_invoice.default_due_days"
                        label="Durasi Jatuh Tempo Kustom (Hari)"
                        :min="0"
                        :max="365"
                        :error="form.errors['sales_invoice.default_due_days']"
                    />
                </div>

                <label
                    for="si_require_customer"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors duration-200 ease-in-out"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Wajib Pilih Pelanggan Saat Membuat Faktur
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Mencegah pembuatan faktur piutang tanpa identitas pelanggan yang jelas.
                        </div>
                    </div>
                    <Switch
                        id="si_require_customer"
                        v-model="form.sales_invoice.require_customer"
                        size="md"
                    />
                </label>

                <div
                    class="flex items-start justify-between gap-3 p-3 border border-slate-200 rounded-lg bg-slate-50/70"
                >
                    <div class="text-xs text-slate-600 leading-relaxed">
                        <span class="font-semibold text-slate-700">
                            Kebijakan Stok Negatif (Stok Minus)
                        </span>
                        diatur secara terpusat pada
                        <Link
                            :href="route('settings.inventory.index', { tab: 'stock' })"
                            class="text-main font-semibold hover:underline"
                        >
                            Pengaturan Inventori → Kebijakan Stok
                        </Link>
                        .
                    </div>
                    <span
                        class="badge shrink-0 text-[10px] px-2 py-0.5 font-semibold"
                        :class="settings?.allow_negative_stock ? 'badge-warning' : 'badge-success'"
                    >
                        {{ settings?.allow_negative_stock ? 'Diizinkan' : 'Anti-Minus' }}
                    </span>
                </div>

                <label
                    for="si_allow_custom_price"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors duration-200 ease-in-out"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Izinkan Override Harga Jual &amp; Diskon Manual
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Staf dengan izin <code>sales_invoice.override_price</code> dapat
                            menyesuaikan harga negosiasi.
                        </div>
                    </div>
                    <Switch
                        id="si_allow_custom_price"
                        v-model="form.sales_invoice.allow_custom_price"
                        size="md"
                    />
                </label>

                <label
                    for="si_allow_below_cogs"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors duration-200 ease-in-out"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Izinkan Harga di Bawah HPP dengan Persetujuan
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Jika harga jual lebih rendah dari modal (COGS), otomatis masuk antrean
                            persetujuan supervisor.
                        </div>
                    </div>
                    <Switch
                        id="si_allow_below_cogs"
                        v-model="form.sales_invoice.allow_below_cogs_with_approval"
                        size="md"
                    />
                </label>
            </div>

            <!-- Card 3: Pajak & Persetujuan SoD -->
            <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-2 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faShieldAlt" class="text-main" />
                    <span>Kebijakan Pajak &amp; Persetujuan (SoD)</span>
                </h3>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <DropdownField
                        id="si_default_tax_mode"
                        v-model="form.sales_invoice.default_tax_mode"
                        label="Mode Pajak Default (PPN)"
                        :options="taxModeOptions"
                    />

                    <div
                        class="flex items-center justify-between p-3 border border-slate-200 rounded-lg"
                    >
                        <div class="pr-3">
                            <div class="font-medium text-xs text-slate-700">
                                Terapkan Tarif Pajak Outlet Otomatis
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Pakai tarif PPN dari tab Pajak saat buat faktur baru.
                            </div>
                        </div>
                        <Switch
                            id="si_auto_apply_tax"
                            v-model="form.sales_invoice.auto_apply_outlet_tax"
                            size="sm"
                        />
                    </div>
                </div>

                <label
                    for="si_require_approval"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors duration-200 ease-in-out"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Wajib Persetujuan Supervisor Sebelum Terbit (Maker-Checker)
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Faktur baru oleh staf non-approver perlu disetujui supervisor sebelum
                            stok dipotong dan tagihan terbit.
                        </div>
                    </div>
                    <Switch
                        id="si_require_approval"
                        v-model="form.sales_invoice.require_approval"
                        size="md"
                    />
                </label>

                <div v-if="form.sales_invoice.require_approval" class="pt-1">
                    <NumberField
                        id="si_approval_threshold"
                        v-model="form.sales_invoice.approval_threshold_amount"
                        label="Batas Nominal Wajib Persetujuan (Rp, isi 0 jika semua faktur wajib disetujui)"
                        :min="0"
                        :error="form.errors['sales_invoice.approval_threshold_amount']"
                    />
                </div>
            </div>

            <!-- Card 4: Template Dokumen PDF -->
            <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-2 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faPrint" class="text-main" />
                    <span>Template Dokumen PDF (Faktur, Kwitansi &amp; Surat Jalan)</span>
                </h3>

                <TextareaField
                    id="si_bank_info"
                    v-model="form.sales_invoice.default_bank_info"
                    label="Info Rekening Pembayaran Default (Tampil di PDF Faktur)"
                    placeholder="Contoh: Bank BCA 1234567890 a.n. PT Sollu Makmur"
                    rows="3"
                />

                <TextareaField
                    id="si_tnc"
                    v-model="form.sales_invoice.default_terms_and_conditions"
                    label="Syarat &amp; Ketentuan Default"
                    rows="3"
                />

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                    <label
                        for="si_show_signature"
                        class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors"
                    >
                        <span class="text-xs font-medium text-slate-700"
                            >Tampilkan Blok Tanda Tangan</span
                        >
                        <Switch
                            id="si_show_signature"
                            v-model="form.sales_invoice.show_signature_block"
                            size="sm"
                        />
                    </label>

                    <label
                        for="si_enable_delivery_note"
                        class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors"
                    >
                        <span class="text-xs font-medium text-slate-700"
                            >Aktifkan Cetak Surat Jalan</span
                        >
                        <Switch
                            id="si_enable_delivery_note"
                            v-model="form.sales_invoice.enable_delivery_note"
                            size="sm"
                        />
                    </label>
                </div>
            </div>

            <!-- Sticky Action Bar -->
            <div
                class="flex items-center justify-between sticky bottom-4 z-10 bg-white/95 backdrop-blur-xs p-3.5 rounded-xl border border-slate-200"
            >
                <button
                    type="button"
                    class="btn btn-flat text-xs text-slate-500 hover:text-slate-700"
                    :disabled="form.processing || !form.isDirty"
                    @click="resetForm"
                >
                    <FontAwesomeIcon :icon="faUndo" class="mr-1.5" />
                    <span>Kembalikan</span>
                </button>
                <button
                    type="button"
                    class="btn btn-main flex items-center gap-2"
                    :disabled="form.processing || !form.isDirty"
                    @click="submitForm"
                >
                    <FontAwesomeIcon :icon="faSave" />
                    <span>Simpan Pengaturan Faktur</span>
                </button>
            </div>
        </div>

        <!-- Right Column: Live Preview -->
        <div class="lg:col-span-5">
            <div class="bg-white rounded-xl border border-slate-200 p-5 sticky top-0 space-y-4">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faEye" class="text-main" />
                    <span>Pratinjau Penomoran &amp; Faktur</span>
                </h3>

                <div class="bg-slate-50 border border-slate-200 rounded-lg p-4 text-xs space-y-3">
                    <div class="flex justify-between items-start border-b border-slate-200 pb-2.5">
                        <div>
                            <div class="font-bold text-sm text-slate-800">
                                {{ outlet?.name || 'Sollu Store' }}
                            </div>
                            <div class="text-slate-400 text-[11px]">Faktur Penjualan Resmi</div>
                        </div>
                        <div class="text-right">
                            <div class="font-mono font-bold text-main">
                                {{ previewInvoiceNumber }}
                            </div>
                            <div class="text-[11px] text-amber-600 font-semibold">BELUM LUNAS</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2 text-[11px] text-slate-600">
                        <div>
                            <span class="text-slate-400">Termin Default:</span><br />
                            <span class="font-medium text-slate-800">
                                {{
                                    form.sales_invoice.default_due_days === 0
                                        ? 'Tunai / COD (0 Hari)'
                                        : `Net ${form.sales_invoice.default_due_days} Hari`
                                }}
                            </span>
                        </div>
                        <div>
                            <span class="text-slate-400">Mode PPN:</span><br />
                            <span class="font-medium text-slate-800">
                                {{
                                    form.sales_invoice.default_tax_mode === 'inclusive'
                                        ? 'Inklusif (Termasuk Harga)'
                                        : 'Eksklusif (Di Luar Harga)'
                                }}
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="form.sales_invoice.default_bank_info"
                        class="pt-2 border-t border-slate-200 text-[11px] text-slate-600 whitespace-pre-line"
                    >
                        <div class="text-slate-400 mb-0.5">Info Rekening di PDF:</div>
                        {{ form.sales_invoice.default_bank_info }}
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faCalendarAlt,
    faEye,
    faFileInvoiceDollar,
    faPrint,
    faSave,
    faShieldAlt,
    faUndo,
} from '@fortawesome/free-solid-svg-icons'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import SelectionGroupField from '@/Components/Form/SelectionGroupField.vue'
import Switch from '@/Components/Form/Switch.vue'
import TextField from '@/Components/Form/TextField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'

const props = defineProps({
    outlet: {
        type: Object,
        default: null,
    },
    settings: {
        type: Object,
        default: () => ({}),
    },
})

const resetPeriodOptions = [
    { value: 'monthly', label: 'Reset Setiap Bulan' },
    { value: 'yearly', label: 'Reset Setiap Tahun' },
    { value: 'never', label: 'Tanpa Reset (Lanjut Terus)' },
]

const taxModeOptions = [
    { value: 'exclusive', label: 'Eksklusif (Pajak ditambahkan di luar harga)' },
    { value: 'inclusive', label: 'Inklusif (Harga sudah termasuk pajak)' },
]

const dueTermOptions = [
    { label: 'Tunai (0 Hari)', value: '0' },
    { label: '7 Hari', value: '7' },
    { label: '14 Hari', value: '14' },
    { label: '30 Hari', value: '30' },
    { label: '60 Hari', value: '60' },
    { label: 'Kustom', value: 'custom' },
]

const buildPayload = s => ({
    invoice_prefix: s?.invoice_prefix || 'INV',
    invoice_number_format: s?.invoice_number_format || '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}',
    invoice_reset_period: s?.invoice_reset_period || 'monthly',
    default_due_days: s?.default_due_days ?? 14,
    require_customer: s?.require_customer ?? true,
    allow_custom_price: s?.allow_custom_price ?? true,
    allow_below_cogs_with_approval: s?.allow_below_cogs_with_approval ?? true,
    default_tax_mode: s?.default_tax_mode || 'exclusive',
    auto_apply_outlet_tax: s?.auto_apply_outlet_tax ?? true,
    require_approval: s?.require_approval ?? false,
    approval_threshold_amount: s?.approval_threshold_amount ?? 0,
    default_terms_and_conditions: s?.default_terms_and_conditions || '',
    default_bank_info: s?.default_bank_info || '',
    show_signature_block: s?.show_signature_block ?? true,
    enable_delivery_note: s?.enable_delivery_note ?? true,
})

const form = useForm({
    outlet_id: props.outlet?.id || '',
    sales_invoice: buildPayload(props.settings),
})

const isPresetDue = days => ['0', '7', '14', '30', '60'].includes(String(days))
const selectedDueTerm = ref(
    isPresetDue(form.sales_invoice.default_due_days)
        ? String(form.sales_invoice.default_due_days)
        : 'custom'
)

watch(selectedDueTerm, val => {
    if (val !== 'custom') {
        form.sales_invoice.default_due_days = parseInt(val, 10)
    }
})

watch(
    () => [props.outlet?.id, props.settings],
    ([newOutletId, newSettings]) => {
        form.outlet_id = newOutletId || ''
        form.sales_invoice = buildPayload(newSettings)
        selectedDueTerm.value = isPresetDue(form.sales_invoice.default_due_days)
            ? String(form.sales_invoice.default_due_days)
            : 'custom'
        form.defaults()
    },
    { deep: true }
)

const previewInvoiceNumber = computed(() => {
    const prefix = (form.sales_invoice.invoice_prefix || 'INV').trim().toUpperCase()
    const format =
        (form.sales_invoice.invoice_number_format || '').trim() ||
        '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}'
    const now = new Date()
    const words = (props.outlet?.name || 'OUTLET').trim().split(/\s+/)
    const outletInit =
        words.length >= 2
            ? words
                  .map(w => w[0])
                  .join('')
                  .toUpperCase()
                  .slice(0, 4)
            : words[0].substring(0, 3).toUpperCase()

    return format
        .replace(/\{PREFIX\}/g, prefix)
        .replace(/\{YYYY\}/g, String(now.getFullYear()))
        .replace(/\{YY\}/g, String(now.getFullYear()).slice(-2))
        .replace(/\{MM\}/g, String(now.getMonth() + 1).padStart(2, '0'))
        .replace(/\{DD\}/g, String(now.getDate()).padStart(2, '0'))
        .replace(/\{OUTLET\}/g, outletInit)
        .replace(/\{SEQ(?::(\d+))?\}/g, (_, pad) => '1'.padStart(parseInt(pad || '4', 10), '0'))
})

const resetForm = () => {
    form.reset()
    selectedDueTerm.value = isPresetDue(form.sales_invoice.default_due_days)
        ? String(form.sales_invoice.default_due_days)
        : 'custom'
}

const submitForm = () => {
    form.put(route('settings.transactions.update'), {
        preserveScroll: true,
    })
}
</script>
