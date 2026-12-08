<template>
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
        <div class="lg:col-span-7 flex flex-col gap-4">
            <!-- Card 1: Penomoran Dokumen Kas -->
            <div class="bg-white rounded-xl border border-slate-200 p-5">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-4 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faWallet" class="text-main" />
                    <span>Penomoran Bukti Kas (Voucher)</span>
                </h3>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <TextField
                        id="cf_prefix"
                        v-model="form.cash_flow.cash_flow_prefix"
                        label="Awalan Nomor Bukti Kas"
                        placeholder="KAS"
                        maxlength="10"
                        :error="form.errors['cash_flow.cash_flow_prefix']"
                    />

                    <TextField
                        id="cf_format"
                        v-model="form.cash_flow.cash_flow_number_format"
                        label="Template Format Nomor"
                        placeholder="{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}"
                        :error="form.errors['cash_flow.cash_flow_number_format']"
                    />
                </div>
                <p class="text-[11px] text-slate-400 mt-1.5">
                    Pratinjau nomor:
                    <span class="font-mono font-semibold text-slate-700">{{
                        previewCashNumber
                    }}</span>
                </p>
            </div>

            <!-- Card 2: Integrasi Hybrid dengan Shift Kasir -->
            <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-2 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faCashRegister" class="text-main" />
                    <span>Integrasi dengan Shift Kasir (Hybrid)</span>
                </h3>

                <label
                    for="cf_sync_logs"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors duration-200 ease-in-out"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Tampilkan Mutasi Kas Laci Shift POS di Arus Kas
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Kas masuk/keluar yang dicatat kasir pada aplikasi POS tampil otomatis
                            sebagai catatan <em>read-only</em> di menu Kas &amp; Arus Kas.
                        </div>
                    </div>
                    <Switch
                        id="cf_sync_logs"
                        v-model="form.cash_flow.sync_shift_cash_logs"
                        size="md"
                    />
                </label>

                <label
                    for="cf_sync_deposits"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors duration-200 ease-in-out"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Tampilkan Setoran Tunai Tutup Shift di Arus Kas
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Nominal kas disetor saat tutup shift POS otomatis masuk ke ringkasan
                            Kas Masuk outlet.
                        </div>
                    </div>
                    <Switch
                        id="cf_sync_deposits"
                        v-model="form.cash_flow.sync_shift_deposits"
                        size="md"
                    />
                </label>

                <label
                    for="cf_link_active"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors duration-200 ease-in-out"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Izinkan Tautan Kas Tunai Backoffice ke Shift Kasir Aktif
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Jika admin mencatat kas Tunai dari backoffice menggunakan uang laci
                            kasir yang sedang buka, sistem otomatis memperbarui
                            <code>expected_cash</code> shift terkait.
                        </div>
                    </div>
                    <Switch
                        id="cf_link_active"
                        v-model="form.cash_flow.allow_link_to_active_shift"
                        size="md"
                    />
                </label>
            </div>

            <!-- Card 3: Kontrol & Persetujuan SoD -->
            <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-2 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faShieldAlt" class="text-main" />
                    <span>Kontrol Bukti &amp; Persetujuan Kas</span>
                </h3>

                <label
                    for="cf_require_attachment"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Wajib Lampirkan Bukti / Struk Transaksi
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Mewajibkan unggah foto/PDF kuitansi saat mencatat kas masuk atau
                            pengeluaran.
                        </div>
                    </div>
                    <Switch
                        id="cf_require_attachment"
                        v-model="form.cash_flow.require_attachment"
                        size="md"
                    />
                </label>

                <div v-if="form.cash_flow.require_attachment">
                    <NumberField
                        id="cf_attachment_threshold"
                        v-model="form.cash_flow.attachment_threshold_amount"
                        label="Batas Nominal Wajib Lampiran (Rp, 0 = Semua Wajib)"
                        :min="0"
                        :error="form.errors['cash_flow.attachment_threshold_amount']"
                    />
                </div>

                <label
                    for="cf_require_approval"
                    class="flex items-center justify-between p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50/80 transition-colors"
                >
                    <div class="pr-4">
                        <div class="font-medium text-sm text-slate-700">
                            Wajib Persetujuan Supervisor untuk Kas Keluar (SoD)
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Pengeluaran oleh staf tanpa hak approval masuk status Menunggu
                            Persetujuan sebelum diposting.
                        </div>
                    </div>
                    <Switch
                        id="cf_require_approval"
                        v-model="form.cash_flow.require_approval"
                        size="md"
                    />
                </label>

                <div v-if="form.cash_flow.require_approval">
                    <NumberField
                        id="cf_approval_threshold"
                        v-model="form.cash_flow.approval_threshold_amount"
                        label="Batas Nominal Kas Keluar Wajib Persetujuan (Rp, 0 = Semua Wajib)"
                        :min="0"
                        :error="form.errors['cash_flow.approval_threshold_amount']"
                    />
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
                    <span>Simpan Pengaturan Kas</span>
                </button>
            </div>
        </div>

        <!-- Right Column: Operational Info -->
        <div class="lg:col-span-5">
            <div class="bg-white rounded-xl border border-slate-200 p-5 sticky top-0 space-y-3">
                <h3
                    class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 flex items-center gap-2"
                >
                    <FontAwesomeIcon :icon="faInfoCircle" class="text-main" />
                    <span>Panduan Integrasi Hybrid Kas &amp; Shift</span>
                </h3>
                <div class="text-xs text-slate-600 space-y-2.5 leading-relaxed">
                    <p>
                        <strong>1. Laci Kasir POS vs Kas Operasional:</strong> Mutasi kas dari
                        aplikasi kasir POS (mis. beli plastik/kembalian) tetap aman terisolasi di
                        <code>shift_cash_logs</code> agar rekonsiliasi offline tidak terganggu.
                    </p>
                    <p>
                        <strong>2. Sinkronisasi Read-Only ke Arus Kas:</strong> Saat diaktifkan,
                        mutasi POS tampil di buku <em>Kas &amp; Arus Kas</em> tanpa perlu input
                        ulang dan tanpa menggandakan data.
                    </p>
                    <p>
                        <strong>3. Tautkan Kas Tunai ke Shift Aktif:</strong> Berguna saat admin
                        mencatat pengeluaran tunai di backoffice yang uangnya diambil langsung dari
                        laci kasir aktif agar kasir tidak mengalami selisih saat tutup shift.
                    </p>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faCashRegister,
    faInfoCircle,
    faSave,
    faShieldAlt,
    faUndo,
    faWallet,
} from '@fortawesome/free-solid-svg-icons'
import NumberField from '@/Components/Form/NumberField.vue'
import Switch from '@/Components/Form/Switch.vue'
import TextField from '@/Components/Form/TextField.vue'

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

const buildPayload = s => ({
    cash_flow_prefix: s?.cash_flow_prefix || 'KAS',
    cash_flow_number_format: s?.cash_flow_number_format || '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}',
    sync_shift_cash_logs: s?.sync_shift_cash_logs ?? true,
    sync_shift_deposits: s?.sync_shift_deposits ?? false,
    allow_link_to_active_shift: s?.allow_link_to_active_shift ?? true,
    require_attachment: s?.require_attachment ?? false,
    attachment_threshold_amount: s?.attachment_threshold_amount ?? 0,
    require_approval: s?.require_approval ?? false,
    approval_threshold_amount: s?.approval_threshold_amount ?? 0,
})

const form = useForm({
    outlet_id: props.outlet?.id || '',
    cash_flow: buildPayload(props.settings),
})

watch(
    () => [props.outlet?.id, props.settings],
    ([newOutletId, newSettings]) => {
        form.outlet_id = newOutletId || ''
        form.cash_flow = buildPayload(newSettings)
        form.defaults()
    },
    { deep: true }
)

const previewCashNumber = computed(() => {
    const prefix = (form.cash_flow.cash_flow_prefix || 'KAS').trim().toUpperCase()
    const format =
        (form.cash_flow.cash_flow_number_format || '').trim() ||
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

const resetForm = () => form.reset()

const submitForm = () => {
    form.put(route('settings.transactions.update'), {
        preserveScroll: true,
    })
}
</script>
