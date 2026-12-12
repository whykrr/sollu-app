<template>
    <div class="space-y-6">
        <!-- Section 1: Konfigurasi POS Kasir -->
        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <h3
                class="text-base font-semibold text-slate-800 border-b border-slate-100 pb-3 mb-4 flex items-center gap-2"
            >
                <FontAwesomeIcon :icon="faCashRegister" class="text-main" />
                <span>Pengaturan Operasional Kasir POS</span>
            </h3>

            <div class="space-y-3">
                <!-- Supervisor PIN Toggle (Gated by DOUBLE_AUTHORIZATION) -->
                <div
                    v-feature.mask="$enums.FeatureEnum.DOUBLE_AUTHORIZATION"
                    class="p-3.5 border border-slate-200 rounded-lg select-none hover:bg-slate-50/80 hover:border-slate-300 transition-colors"
                >
                    <label
                        for="pos_enable_supervisor_pin"
                        class="flex items-center justify-between cursor-pointer"
                    >
                        <div class="pr-4">
                            <div class="flex items-center gap-2">
                                <span class="font-medium text-sm text-slate-700"
                                    >Wajibkan PIN Supervisor (Supervisor Guard)</span
                                >
                                <span class="badge badge-warning text-[10px] px-1.5 py-0.2"
                                    >Keamanan</span
                                >
                            </div>
                            <div class="text-xs text-slate-500 mt-0.5">
                                Kunci tindakan sensitif di kasir (Void pesanan, ubah harga satuan
                                manual, atau pemberian diskon khusus) agar wajib diotorisasi oleh
                                manajer/supervisor.
                            </div>
                        </div>
                        <Switch
                            id="pos_enable_supervisor_pin"
                            v-model="posForm.enable_supervisor_pin"
                            size="md"
                        />
                    </label>
                </div>

                <!-- Info Sentralisasi Toleransi Stok Negatif -->
                <div
                    class="flex items-start justify-between gap-3 p-3.5 border border-slate-200 rounded-lg bg-slate-50/70"
                >
                    <div class="text-xs text-slate-600 leading-relaxed">
                        <span class="font-semibold text-slate-700">
                            Kebijakan Stok Negatif (Stok Minus)
                        </span>
                        kini diatur secara terpusat pada
                        <Link
                            :href="route('settings.inventory.index', { tab: 'stock' })"
                            class="text-main font-semibold hover:underline"
                        >
                            Pengaturan Inventori → Kebijakan Stok
                        </Link>
                        agar konsisten antara Kasir POS, Faktur Penjualan, dan modul Gudang.
                    </div>
                    <span
                        class="badge shrink-0 text-[10px] px-2 py-0.5 font-semibold"
                        :class="posSettings?.allow_negative_stock ? 'badge-warning' : 'badge-success'"
                    >
                        {{ posSettings?.allow_negative_stock ? 'Diizinkan' : 'Anti-Minus' }}
                    </span>
                </div>

                <!-- Tipe Pesanan POS Aktif -->
                <div class="p-3.5 border border-slate-200 rounded-lg bg-slate-50/50 space-y-2.5">
                    <div>
                        <div class="font-medium text-sm text-slate-700">
                            Tipe Pesanan POS Aktif (Order Types)
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Pilih tipe pesanan yang tersedia di kasir outlet ini (minimal 1 aktif).
                            Jika hanya 1 aktif, kasir akan langsung menggunakan tipe tersebut saat
                            transaksi.
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 pt-1">
                        <div
                            v-for="orderType in posOrderTypeOptions"
                            :key="orderType.value"
                            class="flex items-center justify-between p-3 border rounded-lg transition-colors"
                            :class="[
                                posForm.pos_order_types.includes(orderType.value)
                                    ? 'border-main bg-main/5'
                                    : 'border-slate-200 bg-white hover:bg-slate-50/80',
                                posForm.pos_order_types.length === 1 &&
                                posForm.pos_order_types.includes(orderType.value)
                                    ? 'opacity-85 cursor-not-allowed'
                                    : 'cursor-pointer',
                            ]"
                            @click="togglePosOrderType(orderType.value)"
                        >
                            <div>
                                <div class="font-semibold text-xs text-slate-800">
                                    {{ orderType.label }}
                                </div>
                                <div class="text-[11px] text-slate-400 mt-0.5">
                                    {{ orderType.desc }}
                                </div>
                            </div>
                            <input
                                type="checkbox"
                                :checked="posForm.pos_order_types.includes(orderType.value)"
                                :disabled="
                                    posForm.pos_order_types.length === 1 &&
                                    posForm.pos_order_types.includes(orderType.value)
                                "
                                class="checkbox checkbox-sm checkbox-primary"
                                @click.stop="togglePosOrderType(orderType.value)"
                            />
                        </div>
                    </div>
                    <div v-if="posForm.errors.pos_order_types" class="text-xs text-rose-500 mt-1">
                        {{ posForm.errors.pos_order_types }}
                    </div>
                </div>

                <!-- Kebijakan Saldo Kas Ditahan & Blind Close -->
                <div class="p-3.5 border border-slate-200 rounded-lg bg-slate-50/50 space-y-3">
                    <div>
                        <div class="font-medium text-sm text-slate-700">
                            Kebijakan Saldo Kas Ditahan (Modal Shift Berikutnya)
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Tentukan nilai saran otomatis untuk saldo kas yang ditinggalkan di laci
                            saat kasir melakukan tutup shift. Kasir tetap dapat menyesuaikan nominal
                            aktual saat rekonsiliasi.
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                        <div
                            v-for="policy in retainedPolicyOptions"
                            :key="policy.value"
                            class="flex items-start justify-between gap-2 p-3 border rounded-lg cursor-pointer transition-colors"
                            :class="
                                posForm.retained_cash_policy === policy.value
                                    ? 'border-main bg-main/5'
                                    : 'border-slate-200 bg-white hover:bg-slate-50/80'
                            "
                            @click="posForm.retained_cash_policy = policy.value"
                        >
                            <div>
                                <div class="font-semibold text-xs text-slate-800">
                                    {{ policy.label }}
                                </div>
                                <div class="text-[11px] text-slate-500 mt-0.5">
                                    {{ policy.desc }}
                                </div>
                            </div>
                            <input
                                type="radio"
                                name="retained_cash_policy"
                                :value="policy.value"
                                :checked="posForm.retained_cash_policy === policy.value"
                                class="radio radio-sm radio-primary mt-0.5"
                                @click.stop="posForm.retained_cash_policy = policy.value"
                            />
                        </div>
                    </div>

                    <div v-if="posForm.retained_cash_policy === 'fixed'" class="pt-1 max-w-xs">
                        <NumberField
                            id="pos_default_retained_cash_amount"
                            v-model="posForm.default_retained_cash_amount"
                            label="Nominal Tetap Saldo Ditahan (Rp)"
                            placeholder="Contoh: 300000"
                            :min="0"
                            :error="posForm.errors.default_retained_cash_amount"
                        />
                    </div>
                </div>

                <!-- Blind Close Mode Toggle -->
                <label
                    for="pos_blind_close_shift"
                    class="flex items-center justify-between p-3.5 border border-slate-200 rounded-lg cursor-pointer select-none hover:bg-slate-50/80 hover:border-slate-300 transition-colors"
                >
                    <div class="pr-4">
                        <div class="flex items-center gap-2">
                            <span class="font-medium text-sm text-slate-700"
                                >Mode Blind Close (Tutup Shift Tanpa Ekspektasi Sistem)</span
                            >
                            <span class="badge badge-info text-[10px] px-1.5 py-0.2"
                                >Kontrol Audit</span
                            >
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Sembunyikan ekspektasi kas sistem dan selisih di layar kasir selama
                            penghitungan uang fisik agar kasir menghitung secara objektif.
                        </div>
                    </div>
                    <Switch
                        id="pos_blind_close_shift"
                        v-model="posForm.blind_close_shift"
                        size="md"
                    />
                </label>

                <!-- Tipe Diskon Manual Kasir -->
                <div class="p-3.5 border border-slate-200 rounded-lg bg-slate-50/50 space-y-3">
                    <div>
                        <div class="font-medium text-sm text-slate-700">
                            Tipe Diskon Manual Kasir (Diskon Item &amp; Nota)
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Atur jenis potongan manual yang boleh digunakan kasir di perangkat POS.
                            Promo Master yang diatur di web tetap berlaku sesuai konfigurasinya.
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                        <div
                            v-for="mode in posDiscountModeOptions"
                            :key="mode.value"
                            class="flex items-start justify-between gap-2 p-3 border rounded-lg cursor-pointer transition-colors"
                            :class="
                                posForm.pos_discount_mode === mode.value
                                    ? 'border-main bg-main/5'
                                    : 'border-slate-200 bg-white hover:bg-slate-50/80'
                            "
                            @click="posForm.pos_discount_mode = mode.value"
                        >
                            <div>
                                <div class="font-semibold text-xs text-slate-800">
                                    {{ mode.label }}
                                </div>
                                <div class="text-[11px] text-slate-500 mt-0.5">
                                    {{ mode.desc }}
                                </div>
                            </div>
                            <input
                                type="radio"
                                name="pos_discount_mode"
                                :value="mode.value"
                                :checked="posForm.pos_discount_mode === mode.value"
                                class="radio radio-sm radio-primary mt-0.5"
                                @click.stop="posForm.pos_discount_mode = mode.value"
                            />
                        </div>
                    </div>
                    <div v-if="posForm.errors.pos_discount_mode" class="text-xs text-rose-500 mt-1">
                        {{ posForm.errors.pos_discount_mode }}
                    </div>
                </div>
            </div>

            <!-- Save POS Settings button -->
            <div class="flex justify-end pt-4 mt-4 border-t border-slate-100">
                <button
                    type="button"
                    class="btn btn-main btn-sm flex items-center gap-2 cursor-pointer"
                    :disabled="posForm.processing || !posForm.isDirty"
                    @click="savePosSettings"
                >
                    <FontAwesomeIcon :icon="faSave" />
                    <span>Simpan Konfigurasi POS</span>
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faCashRegister, faSave } from '@fortawesome/free-solid-svg-icons'
import Switch from '@/Components/Form/Switch.vue'
import NumberField from '@/Components/Form/NumberField.vue'

const props = defineProps({
    outlet: {
        type: Object,
        required: true,
    },
    posSettings: {
        type: Object,
        default: () => ({
            enable_supervisor_pin: false,
            allow_negative_stock: false,
            retained_cash_policy: 'zero',
            default_retained_cash_amount: 0,
            blind_close_shift: false,
            pos_discount_mode: 'both',
        }),
    },
})

const retainedPolicyOptions = [
    {
        value: 'zero',
        label: 'Kosongkan Laci (Rp 0)',
        desc: 'Semua kas aktual disetor saat tutup shift.',
    },
    {
        value: 'follow_opening',
        label: 'Ikuti Modal Awal Shift',
        desc: 'Sarankan saldo ditahan sama dengan modal awal shift.',
    },
    {
        value: 'fixed',
        label: 'Nominal Tetap Outlet',
        desc: 'Sarankan nominal tetap untuk kembalian shift berikutnya.',
    },
]

const posOrderTypeOptions = [
    {
        value: 'walk_in',
        label: 'Walk-In',
        desc: 'Pelanggan datang langsung ke kasir',
    },
    {
        value: 'dine_in',
        label: 'Dine-In',
        desc: 'Makan di tempat / meja restoran',
    },
    {
        value: 'take_away',
        label: 'Take-Away',
        desc: 'Bungkus bawa pulang',
    },
]

const posDiscountModeOptions = [
    {
        value: 'both',
        label: 'Persen (%) & Rupiah (Rp)',
        desc: 'Kasir dapat memilih diskon persentase maupun nominal rupiah.',
    },
    {
        value: 'percentage',
        label: 'Hanya Persen (%)',
        desc: 'Kasir hanya dapat memasukkan potongan persentase (%).',
    },
    {
        value: 'fixed',
        label: 'Hanya Rupiah (Rp)',
        desc: 'Kasir hanya dapat memasukkan potongan nominal rupiah (Rp).',
    },
]

const posForm = useForm({
    outlet_id: props.outlet?.id,
    enable_supervisor_pin: props.posSettings?.enable_supervisor_pin ?? false,
    pos_order_types: props.posSettings?.pos_order_types || ['walk_in', 'dine_in', 'take_away'],
    retained_cash_policy: props.posSettings?.retained_cash_policy || 'zero',
    default_retained_cash_amount: props.posSettings?.default_retained_cash_amount ?? 0,
    blind_close_shift: props.posSettings?.blind_close_shift ?? false,
    pos_discount_mode: props.posSettings?.pos_discount_mode || 'both',
})

const togglePosOrderType = type => {
    const types = [...posForm.pos_order_types]
    const idx = types.indexOf(type)
    if (idx > -1) {
        if (types.length <= 1) return
        types.splice(idx, 1)
    } else {
        types.push(type)
    }
    posForm.pos_order_types = types
}

watch(
    () => props.posSettings,
    newSettings => {
        posForm.outlet_id = props.outlet?.id
        posForm.enable_supervisor_pin = newSettings?.enable_supervisor_pin ?? false
        posForm.pos_order_types = newSettings?.pos_order_types || [
            'walk_in',
            'dine_in',
            'take_away',
        ]
        posForm.retained_cash_policy = newSettings?.retained_cash_policy || 'zero'
        posForm.default_retained_cash_amount = newSettings?.default_retained_cash_amount ?? 0
        posForm.blind_close_shift = newSettings?.blind_close_shift ?? false
        posForm.pos_discount_mode = newSettings?.pos_discount_mode || 'both'
    },
    { deep: true }
)

watch(
    () => props.outlet?.id,
    newOutletId => {
        posForm.outlet_id = newOutletId
    }
)

const savePosSettings = () => {
    posForm.put(route('settings.transactions.update'), {
        preserveScroll: true,
    })
}
</script>
