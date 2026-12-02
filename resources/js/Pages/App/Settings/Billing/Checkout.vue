<template>
    <MainPage>
        <div class="max-w-4xl mx-auto">
            <h2 class="text-xl font-bold text-gray-900 mb-3">
                {{ useTrial ? 'Aktivasi Uji Coba Gratis' : 'Selesaikan Pembayaran' }}
            </h2>

            <div class="grid grid-cols-1 md:grid-cols-5 gap-3">
                <!-- Main Content -->
                <div class="md:col-span-3 space-y-3">
                    <!-- Plan Info -->
                    <div class="bg-white border border-slate-200 rounded-xl p-3">
                        <div class="flex justify-between items-start">
                            <div>
                                <div class="text-xs text-gray-500 font-medium">Paket Terpilih</div>
                                <h3 class="text-lg font-bold text-gray-900">
                                    {{ plan.name }}
                                </h3>
                            </div>
                            <div class="text-right">
                                <div class="text-base font-bold text-main">
                                    {{ formatIDR(plan.price_per_outlet) }}
                                </div>
                                <div class="text-[11px] text-gray-500">/ outlet / bulan</div>
                            </div>
                        </div>
                        <div
                            v-if="!useTrial && plan.yearly_discount_percent > 0"
                            class="mt-3 bg-blue-50 text-blue-700 text-xs p-2.5 rounded-lg border border-blue-100 flex items-start gap-2"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" class="mt-0.5 shrink-0" />
                            <div>
                                Dapatkan diskon sebesar
                                <strong>{{ plan.yearly_discount_percent }}%</strong>
                                dengan memilih siklus penagihan tahunan!
                            </div>
                        </div>
                    </div>

                    <!-- Activation Mode Selector (Trial vs Paid) -->
                    <div
                        v-if="canUseTrial"
                        class="bg-white border border-slate-200 rounded-xl p-3 space-y-2.5"
                    >
                        <h4 class="font-bold text-gray-900 text-xs">Pilih Mode Aktivasi</h4>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <!-- Option 1: Free Trial (Default) -->
                            <button
                                type="button"
                                class="border rounded-xl p-3 text-left cursor-pointer transition-colors duration-200 relative outline-none focus:outline-none"
                                :class="
                                    useTrial
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-slate-200 bg-white hover:border-slate-300'
                                "
                                @click="useTrial = true"
                            >
                                <div class="flex items-center justify-between gap-2 mb-1">
                                    <span
                                        class="inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-bold rounded-full bg-emerald-100 text-emerald-800"
                                    >
                                        <FontAwesomeIcon :icon="faBolt" class="text-[9px]" />
                                        Gratis
                                    </span>
                                    <FontAwesomeIcon
                                        v-if="useTrial"
                                        :icon="faCheckCircle"
                                        class="text-main text-sm"
                                    />
                                </div>
                                <div class="font-bold text-slate-900 text-xs sm:text-sm">
                                    Uji Coba Gratis ({{ resolvedTrialDays }} Hari)
                                </div>
                                <p class="text-[11px] text-slate-500 mt-1 leading-relaxed">
                                    Langsung aktif tanpa tagihan invoice di muka. Bebas biaya selama
                                    {{ resolvedTrialDays }} hari penuh.
                                </p>
                            </button>

                            <!-- Option 2: Direct Paid -->
                            <button
                                type="button"
                                class="border rounded-xl p-3 text-left cursor-pointer transition-colors duration-200 relative outline-none focus:outline-none"
                                :class="
                                    !useTrial
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-slate-200 bg-white hover:border-slate-300'
                                "
                                @click="useTrial = false"
                            >
                                <div class="flex items-center justify-between gap-2 mb-1">
                                    <span
                                        class="inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-bold rounded-full bg-blue-100 text-blue-800"
                                    >
                                        Berbayar
                                    </span>
                                    <FontAwesomeIcon
                                        v-if="!useTrial"
                                        :icon="faCheckCircle"
                                        class="text-main text-sm"
                                    />
                                </div>
                                <div class="font-bold text-slate-900 text-xs sm:text-sm">
                                    Langsung Berlangganan
                                </div>
                                <p class="text-[11px] text-slate-500 mt-1 leading-relaxed">
                                    Mulai langsung dengan siklus bulanan atau hemat dengan paket
                                    tahunan.
                                </p>
                            </button>
                        </div>
                    </div>

                    <!-- Downgrade Conflict Resolution Wizard -->
                    <div
                        v-if="isDowngradeConflict"
                        class="bg-white border-2 border-amber-300 rounded-xl p-3 space-y-3"
                    >
                        <div class="flex items-start gap-2.5">
                            <div class="p-2 bg-amber-100 text-amber-700 rounded-lg shrink-0 mt-0.5">
                                <FontAwesomeIcon :icon="faTriangleExclamation" class="w-4 h-4" />
                            </div>
                            <div class="flex-1">
                                <div class="flex items-center justify-between">
                                    <h4 class="font-bold text-gray-900 text-xs">
                                        Pilih Cabang yang Tetap Aktif
                                    </h4>
                                    <span
                                        class="bg-amber-100 text-amber-800 text-[10px] font-bold px-2 py-0.5 rounded-full"
                                    >
                                        Maksimal {{ plan.max_outlets }} Cabang
                                    </span>
                                </div>
                                <p class="text-[11px] text-gray-600 mt-1 leading-relaxed">
                                    Paket <strong>{{ plan.name }}</strong> dibatasi maksimal
                                    <strong>{{ plan.max_outlets }} cabang</strong>. Karena Anda saat
                                    ini memiliki {{ allActiveOutlets.length }} cabang aktif, pilih
                                    cabang yang akan tetap beroperasi. Cabang yang tidak dipilih
                                    akan dinonaktifkan sementara dan kasir pada cabang tersebut
                                    terkunci, namun data transaksi dan stok cabang tetap aman.
                                </p>
                            </div>
                        </div>

                        <!-- Outlet Checklist -->
                        <div class="space-y-2 pt-1 border-t border-amber-100">
                            <div
                                v-for="outlet in allActiveOutlets"
                                :key="outlet.id"
                                class="flex items-center justify-between p-2.5 rounded-lg border transition-colors duration-200 cursor-pointer"
                                :class="
                                    selectedOutletIds.includes(outlet.id)
                                        ? 'border-main bg-main/5 ring-1 ring-inset ring-main/20'
                                        : 'border-gray-200 bg-gray-50 opacity-75'
                                "
                                @click="toggleOutletSelection(outlet.id)"
                            >
                                <div class="flex items-center gap-2.5">
                                    <FontAwesomeIcon
                                        v-if="selectedOutletIds.includes(outlet.id)"
                                        :icon="faCheckCircle"
                                        class="text-main h-4 w-4 shrink-0"
                                    />
                                    <div
                                        v-else
                                        class="h-4 w-4 rounded border border-slate-300 bg-white shrink-0"
                                    />
                                    <div>
                                        <div
                                            class="font-bold text-gray-900 text-xs flex items-center gap-1.5"
                                        >
                                            <span>{{ outlet.name }}</span>
                                            <span
                                                v-if="outlet.is_main_outlet"
                                                class="bg-blue-100 text-blue-700 text-[9px] font-bold px-1.5 py-0.2 rounded"
                                            >
                                                Cabang Utama
                                            </span>
                                        </div>
                                        <div class="text-[10px] text-gray-500">
                                            {{ outlet.slug || 'Outlet' }}
                                        </div>
                                    </div>
                                </div>

                                <div>
                                    <span
                                        v-if="selectedOutletIds.includes(outlet.id)"
                                        class="bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10px] font-bold px-2 py-0.5 rounded-full flex items-center gap-1"
                                    >
                                        <FontAwesomeIcon :icon="faCheckCircle" class="w-3 h-3" />
                                        Tetap Aktif
                                    </span>
                                    <span
                                        v-else
                                        class="bg-slate-100 text-slate-500 text-[10px] font-medium px-2 py-0.5 rounded-full"
                                    >
                                        Akan Dinonaktifkan
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="text-right text-[11px] text-gray-500 font-medium">
                            {{ selectedOutletIds.length }} dari {{ plan.max_outlets }} cabang
                            terpilih
                        </div>
                    </div>

                    <!-- Trial Info Notice (When Trial Mode Active) -->
                    <div
                        v-if="useTrial"
                        class="bg-emerald-50/70 border border-emerald-200 rounded-xl p-3 flex items-start gap-2.5"
                    >
                        <div class="p-2 bg-emerald-100 text-emerald-700 rounded-lg shrink-0 mt-0.5">
                            <FontAwesomeIcon :icon="faBolt" class="w-4 h-4" />
                        </div>
                        <div class="text-xs text-emerald-900 leading-relaxed">
                            <div class="font-bold mb-0.5">
                                Siap Langsung Jualan Tanpa Tagihan Awal
                            </div>
                            <p class="text-emerald-800 text-[11px]">
                                Tokomu akan langsung aktif menikmati seluruh fitur
                                <strong>{{ plan.name }}</strong> selama
                                <strong>{{ resolvedTrialDays }} hari</strong> tanpa diterbitkan
                                invoice. Kamu bebas beralih ke paket berbayar kapan saja sebelum
                                masa uji coba berakhir.
                            </p>
                        </div>
                    </div>

                    <!-- Billing Cycle Selector (Paid Mode Only) -->
                    <div v-if="!useTrial" class="bg-white border border-slate-200 rounded-xl p-3">
                        <h4 class="font-bold text-gray-900 text-xs mb-3">Pilih Siklus Tagihan</h4>
                        <div class="grid grid-cols-2 gap-3">
                            <!-- Monthly -->
                            <div
                                class="border rounded-lg p-3 cursor-pointer transition-colors duration-200 relative"
                                :class="
                                    billingCycle === 'monthly'
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-gray-200 hover:border-gray-300'
                                "
                                @click="billingCycle = 'monthly'"
                            >
                                <div class="font-semibold text-gray-800 text-xs">Bulanan</div>
                                <div class="text-[11px] text-gray-500 mt-0.5">
                                    Bayar setiap bulan
                                </div>
                                <div class="mt-2 text-base font-bold text-gray-900">
                                    {{ formatIDR(plan.price_per_outlet * activeOutlets) }}
                                </div>
                                <div class="text-[10px] text-gray-500">total / bulan</div>

                                <div
                                    v-if="billingCycle === 'monthly'"
                                    class="absolute top-3 right-3 text-main"
                                >
                                    <FontAwesomeIcon :icon="faCheckCircle" />
                                </div>
                            </div>

                            <!-- Yearly -->
                            <div
                                class="border rounded-lg p-3 cursor-pointer transition-colors duration-200 relative"
                                :class="
                                    billingCycle === 'yearly'
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-gray-200 hover:border-gray-300'
                                "
                                @click="billingCycle = 'yearly'"
                            >
                                <div
                                    v-if="plan.yearly_discount_percent > 0"
                                    class="absolute -top-2.5 right-3 bg-success text-white text-[10px] font-bold px-2 py-0.5 rounded-full"
                                >
                                    Hemat {{ plan.yearly_discount_percent }}%
                                </div>
                                <div class="font-semibold text-gray-800 text-xs">Tahunan</div>
                                <div class="text-[11px] text-gray-500 mt-0.5">
                                    Bayar untuk 1 tahun
                                </div>
                                <div class="mt-2 text-base font-bold text-gray-900">
                                    {{ formatIDR(yearlyTotal) }}
                                </div>
                                <div class="text-[10px] text-gray-500">total / tahun</div>

                                <div
                                    v-if="billingCycle === 'yearly'"
                                    class="absolute top-3 right-3 text-main"
                                >
                                    <FontAwesomeIcon :icon="faCheckCircle" />
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Payment Method Selector (Paid Mode Only) -->
                    <div v-if="!useTrial" class="bg-white border border-slate-200 rounded-xl p-3">
                        <h4 class="font-bold text-gray-900 text-xs mb-3">
                            Pilih Metode Pembayaran
                        </h4>
                        <div class="space-y-2.5">
                            <!-- Midtrans -->
                            <div
                                v-if="isMidtransEnabled"
                                class="border rounded-lg p-3 cursor-pointer transition-colors duration-200 relative flex items-start gap-3"
                                :class="
                                    paymentMethod === 'midtrans'
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-gray-200 hover:border-gray-300'
                                "
                                @click="paymentMethod = 'midtrans'"
                            >
                                <div
                                    class="p-2 bg-blue-50 text-blue-600 rounded-lg shrink-0 mt-0.5"
                                >
                                    <FontAwesomeIcon :icon="faCreditCard" class="w-4 h-4" />
                                </div>
                                <div class="flex-1 pr-5">
                                    <div class="flex items-center gap-2">
                                        <span class="font-bold text-gray-900 text-xs">
                                            Pembayaran Online Otomatis
                                        </span>
                                        <span
                                            class="bg-emerald-50 text-emerald-700 text-[10px] font-bold px-1.5 py-0.5 rounded border border-emerald-100"
                                        >
                                            Rekomendasi
                                        </span>
                                    </div>
                                    <p class="text-[11px] text-gray-500 mt-0.5 leading-relaxed">
                                        Bayar secara instan menggunakan QRIS, Virtual Account (BCA,
                                        Mandiri, BNI, dll), GoPay, ShopeePay, atau Kartu Kredit.
                                    </p>
                                </div>
                                <div
                                    v-if="paymentMethod === 'midtrans'"
                                    class="absolute top-3 right-3 text-main"
                                >
                                    <FontAwesomeIcon :icon="faCheckCircle" />
                                </div>
                            </div>

                            <!-- Manual Bank Transfer -->
                            <div
                                class="border rounded-lg p-3 cursor-pointer transition-colors duration-200 relative flex items-start gap-3"
                                :class="
                                    paymentMethod === 'manual'
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-gray-200 hover:border-gray-300'
                                "
                                @click="paymentMethod = 'manual'"
                            >
                                <div
                                    class="p-2 bg-slate-50 text-slate-650 rounded-lg shrink-0 mt-0.5"
                                >
                                    <FontAwesomeIcon :icon="faBuildingColumns" class="w-4 h-4" />
                                </div>
                                <div class="flex-1 pr-5">
                                    <div class="font-bold text-gray-900 text-xs">
                                        Transfer Bank Manual
                                    </div>
                                    <p class="text-[11px] text-gray-500 mt-0.5 leading-relaxed">
                                        Lakukan transfer ke rekening bank resmi perusahaan kami.
                                        Unggah bukti transfer setelah membayar untuk diverifikasi
                                        admin (1-24 jam).
                                    </p>

                                    <!-- Daftar Bank Dinamis -->
                                    <div
                                        v-if="
                                            paymentMethod === 'manual' &&
                                            manualPaymentMethods.length > 0
                                        "
                                        class="mt-2.5 grid grid-cols-1 gap-1.5 pt-2.5 border-t border-slate-200"
                                    >
                                        <div
                                            class="text-[10px] font-semibold text-gray-500 uppercase tracking-wider mb-0.5"
                                        >
                                            Rekening Tersedia:
                                        </div>
                                        <div
                                            v-for="bank in manualPaymentMethods"
                                            :key="bank.id"
                                            class="flex flex-col sm:flex-row sm:items-center justify-between bg-white border border-slate-100 p-2 rounded-lg"
                                        >
                                            <div class="flex flex-col">
                                                <span class="text-xs font-bold text-gray-800">
                                                    {{ bank.bank_name }}
                                                </span>
                                                <span class="text-[11px] text-gray-500">
                                                    {{ bank.account_number }} (a/n
                                                    {{ bank.account_name }})
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div
                                    v-if="paymentMethod === 'manual'"
                                    class="absolute top-3 right-3 text-main"
                                >
                                    <FontAwesomeIcon :icon="faCheckCircle" />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Order Summary -->
                <div class="md:col-span-2">
                    <div
                        class="bg-white border border-slate-200 rounded-xl p-3 sticky top-4 space-y-3"
                    >
                        <h4 class="font-bold text-gray-900 text-xs border-b border-slate-100 pb-2">
                            {{ useTrial ? 'Ringkasan Aktivasi' : 'Ringkasan Pembayaran' }}
                        </h4>

                        <div class="space-y-2 text-xs">
                            <div class="flex justify-between">
                                <span class="text-gray-600">
                                    {{ useTrial ? 'Mode Aktivasi' : 'Siklus Tagihan' }}
                                </span>
                                <span class="font-medium">
                                    <template v-if="useTrial">
                                        Uji Coba ({{ resolvedTrialDays }} Hari)
                                    </template>
                                    <template v-else>
                                        {{ billingCycle === 'monthly' ? 'Bulanan' : 'Tahunan' }}
                                    </template>
                                </span>
                            </div>

                            <div class="flex flex-col">
                                <div class="flex justify-between">
                                    <span class="text-gray-600">
                                        {{
                                            useTrial
                                                ? 'Jumlah Outlet Diaktifkan'
                                                : 'Jumlah Outlet Ditagihkan'
                                        }}
                                    </span>
                                    <span class="font-medium">{{ activeOutlets }} Outlet</span>
                                </div>
                                <div
                                    v-if="billedOutletsList.length > 0"
                                    class="mt-1 text-[11px] text-gray-500 pl-2 border-l-2 border-gray-200"
                                >
                                    <div v-for="outlet in billedOutletsList" :key="outlet.id">
                                        - {{ outlet.name }}
                                    </div>
                                </div>
                            </div>

                            <div class="border-t border-slate-100 pt-2"></div>

                            <template v-if="useTrial">
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Biaya Uji Coba</span>
                                    <span class="font-semibold text-emerald-600">Gratis</span>
                                </div>
                                <div class="border-t border-slate-100 pt-2"></div>
                                <div class="flex justify-between items-center">
                                    <span class="font-bold text-gray-900">Total Pembayaran</span>
                                    <span class="font-bold text-base text-emerald-600">
                                        {{ formatIDR(0) }}
                                    </span>
                                </div>
                            </template>

                            <template v-else>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Subtotal</span>
                                    <span class="font-medium text-gray-800">
                                        {{ formatIDR(subtotal) }}
                                    </span>
                                </div>

                                <div
                                    v-if="
                                        billingCycle === 'yearly' &&
                                        plan.yearly_discount_percent > 0
                                    "
                                    class="flex justify-between text-success font-medium"
                                >
                                    <span>Diskon ({{ plan.yearly_discount_percent }}%)</span>
                                    <span>-{{ formatIDR(discountAmount) }}</span>
                                </div>

                                <div class="border-t border-slate-100 pt-2"></div>

                                <div class="flex justify-between items-center">
                                    <span class="font-bold text-gray-900">Total Pembayaran</span>
                                    <span class="font-bold text-base text-main">
                                        {{ formatIDR(finalTotal) }}
                                    </span>
                                </div>
                            </template>
                        </div>

                        <div class="pt-2">
                            <Link
                                :href="checkoutTargetUrl"
                                method="post"
                                as="button"
                                :data="checkoutPayload"
                                :disabled="isSubmitDisabled"
                                class="btn btn-main w-full py-2.5 text-center flex justify-center items-center rounded-lg font-bold text-xs min-h-[40px]"
                                :class="{
                                    'opacity-50 cursor-not-allowed': isSubmitDisabled,
                                }"
                            >
                                {{ useTrial ? 'Aktifkan Uji Coba Gratis' : 'Lanjutkan Pembayaran' }}
                            </Link>
                            <p class="text-[11px] text-center text-gray-500 mt-2">
                                Dengan melanjutkan, Anda menyetujui syarat & ketentuan berlangganan.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </MainPage>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBolt,
    faBuildingColumns,
    faCheckCircle,
    faCreditCard,
    faInfoCircle,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons'
import MainPage from '@/Components/UI/MainPage.vue'
import { formatIDR } from '@/Composable/currency-format'

const props = defineProps({
    plan: Object,
    subscription: Object,
    isRenewal: {
        type: Boolean,
        default: false,
    },
    canUseTrial: {
        type: Boolean,
        default: false,
    },
    trialDurationDays: {
        type: Number,
        default: 14,
    },
    manualPaymentMethods: {
        type: Array,
        default: () => [],
    },
    isMidtransEnabled: {
        type: Boolean,
        default: true,
    },
    activeOutletsList: {
        type: Array,
        default: () => [],
    },
})

const page = usePage()

const useTrial = ref(Boolean(props.canUseTrial))
const billingCycle = ref(props.subscription ? props.subscription.billing_cycle : 'monthly')
const paymentMethod = ref(props.isMidtransEnabled ? 'midtrans' : 'manual')

const auth = computed(() => page.props.auth)
const resolvedTrialDays = computed(
    () => props.trialDurationDays || props.plan?.trial_duration_days || 14
)

const allActiveOutlets = computed(() => {
    if (props.activeOutletsList && props.activeOutletsList.length > 0) {
        return props.activeOutletsList
    }
    return auth.value?.outlets ? auth.value.outlets.filter(o => o.is_active) : []
})

const isDowngradeConflict = computed(() => {
    return props.plan.max_outlets !== null && allActiveOutlets.value.length > props.plan.max_outlets
})

const initializeSelectedOutlets = () => {
    if (!isDowngradeConflict.value) {
        return allActiveOutlets.value.map(o => o.id)
    }
    const max = props.plan.max_outlets || 1
    const sorted = [...allActiveOutlets.value].sort((a, b) => {
        if (a.is_main_outlet && !b.is_main_outlet) return -1
        if (!a.is_main_outlet && b.is_main_outlet) return 1
        return 0
    })
    return sorted.slice(0, max).map(o => o.id)
}

const selectedOutletIds = ref(initializeSelectedOutlets())

const toggleOutletSelection = outletId => {
    if (selectedOutletIds.value.includes(outletId)) {
        if (selectedOutletIds.value.length > 1) {
            selectedOutletIds.value = selectedOutletIds.value.filter(id => id !== outletId)
        }
    } else {
        const max = props.plan.max_outlets || 1
        if (selectedOutletIds.value.length < max) {
            selectedOutletIds.value.push(outletId)
        }
    }
}

const billedOutletsList = computed(() => {
    if (isDowngradeConflict.value) {
        return allActiveOutlets.value.filter(o => selectedOutletIds.value.includes(o.id))
    }
    return allActiveOutlets.value
})

const activeOutlets = computed(() => {
    if (isDowngradeConflict.value) {
        return selectedOutletIds.value.length
    }
    return allActiveOutlets.value.length > 0 ? allActiveOutlets.value.length : 1
})

const subtotal = computed(() => {
    const basePrice = props.plan.price_per_outlet * activeOutlets.value
    if (billingCycle.value === 'yearly') {
        return basePrice * 12
    }
    return basePrice
})

const discountAmount = computed(() => {
    if (billingCycle.value === 'yearly' && props.plan.yearly_discount_percent > 0) {
        return subtotal.value * (props.plan.yearly_discount_percent / 100)
    }
    return 0
})

const yearlyTotal = computed(() => {
    const baseYearly = props.plan.price_per_outlet * activeOutlets.value * 12
    const discount = baseYearly * (props.plan.yearly_discount_percent / 100)
    return baseYearly - discount
})

const finalTotal = computed(() => {
    return subtotal.value - discountAmount.value
})

const isSubmitDisabled = computed(() => {
    return (
        isDowngradeConflict.value &&
        (selectedOutletIds.value.length === 0 ||
            selectedOutletIds.value.length > props.plan.max_outlets)
    )
})

const checkoutTargetUrl = computed(() => {
    if (useTrial.value) {
        return route('settings.subscriptions.subscribe')
    }
    if (props.isRenewal) {
        return route('settings.subscriptions.renew')
    }
    if (props.subscription) {
        return route('settings.subscriptions.change-plan')
    }
    return route('settings.subscriptions.subscribe')
})

const checkoutPayload = computed(() => {
    if (useTrial.value) {
        return {
            plan_id: props.plan.id,
            use_trial: true,
            selected_outlet_ids: isDowngradeConflict.value ? selectedOutletIds.value : null,
        }
    }

    return {
        plan_id: props.plan.id,
        use_trial: false,
        billing_cycle: billingCycle.value,
        payment_method: paymentMethod.value,
        selected_outlet_ids: isDowngradeConflict.value ? selectedOutletIds.value : null,
    }
})
</script>
