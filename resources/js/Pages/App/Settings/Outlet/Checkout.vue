<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Checkout Penambahan Outlet"
                description="Tinjau data calon outlet, perhitungan prorate langganan, dan pilih metode pembayaran."
            />
        </template>

        <div class="max-w-4xl mx-auto">
            <div class="mb-3">
                <Link
                    :href="route('settings.outlets.index', { open_create: 1 })"
                    class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-600 hover:text-main transition-colors"
                >
                    <FontAwesomeIcon :icon="faArrowLeft" class="text-[11px]" />
                    <span>Kembali & Ubah Data Outlet</span>
                </Link>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-5 gap-3">
                <!-- Left Column -->
                <div class="md:col-span-3 space-y-3">
                    <!-- 1. Preview Calon Outlet (Belum Dibuat) -->
                    <div class="bg-white border border-slate-200 rounded-xl p-4 space-y-3">
                        <div
                            class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2.5"
                        >
                            <div class="flex items-center gap-2">
                                <div
                                    class="size-8 rounded-lg bg-main/10 text-main flex items-center justify-center shrink-0"
                                >
                                    <FontAwesomeIcon :icon="faStore" class="text-sm" />
                                </div>
                                <div>
                                    <h3 class="text-sm font-bold text-slate-900">
                                        Calon Outlet Baru
                                    </h3>
                                    <p class="text-[11px] text-slate-500">
                                        Akan dibuat & diaktifkan otomatis setelah pembayaran lunas
                                    </p>
                                </div>
                            </div>
                            <span
                                class="px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-700 border border-amber-200"
                            >
                                Belum Dibuat
                            </span>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
                            <div class="bg-slate-50 border border-slate-100 rounded-lg p-2.5">
                                <div class="text-[11px] text-slate-400 font-medium">
                                    Nama Outlet
                                </div>
                                <div class="font-semibold text-slate-800 mt-0.5">
                                    {{ draftOutlet.name }}
                                </div>
                            </div>
                            <div class="bg-slate-50 border border-slate-100 rounded-lg p-2.5">
                                <div class="text-[11px] text-slate-400 font-medium">
                                    Nomor Telepon
                                </div>
                                <div class="font-semibold text-slate-800 mt-0.5 font-mono">
                                    {{ draftOutlet.phone || '-' }}
                                </div>
                            </div>
                            <div class="bg-slate-50 border border-slate-100 rounded-lg p-2.5">
                                <div class="text-[11px] text-slate-400 font-medium">
                                    Email Outlet
                                </div>
                                <div class="font-semibold text-slate-800 mt-0.5 truncate">
                                    {{ draftOutlet.email || '-' }}
                                </div>
                            </div>
                            <div class="bg-slate-50 border border-slate-100 rounded-lg p-2.5">
                                <div class="text-[11px] text-slate-400 font-medium">Zona Waktu</div>
                                <div class="font-semibold text-slate-800 mt-0.5">
                                    {{ draftOutlet.timezone || 'Asia/Jakarta' }}
                                </div>
                            </div>
                            <div
                                class="sm:col-span-2 bg-slate-50 border border-slate-100 rounded-lg p-2.5"
                            >
                                <div class="text-[11px] text-slate-400 font-medium">
                                    Alamat Lengkap
                                </div>
                                <div
                                    class="font-medium text-slate-700 mt-0.5 whitespace-pre-wrap leading-relaxed"
                                >
                                    {{ draftOutlet.address || '-' }}
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 2. Rincian Prorate Langganan -->
                    <div class="bg-white border border-slate-200 rounded-xl p-4 space-y-3">
                        <div
                            class="flex items-center justify-between border-b border-slate-100 pb-2.5"
                        >
                            <div>
                                <h3 class="text-sm font-bold text-slate-900">
                                    Perhitungan Prorate Langganan
                                </h3>
                                <p class="text-[11px] text-slate-500">
                                    Menyesuaikan sisa masa aktif paket {{ plan?.name }} Anda saat
                                    ini
                                </p>
                            </div>
                            <span
                                class="px-2 py-0.5 rounded bg-blue-50 text-blue-700 border border-blue-100 text-[11px] font-semibold"
                            >
                                {{
                                    subscription?.billing_cycle === 'yearly' ? 'Tahunan' : 'Bulanan'
                                }}
                            </span>
                        </div>

                        <div class="space-y-2 text-xs">
                            <div class="flex justify-between items-center text-slate-600">
                                <span>Paket Aktif</span>
                                <span class="font-semibold text-slate-800">{{ plan?.name }}</span>
                            </div>
                            <div class="flex justify-between items-center text-slate-600">
                                <span>Biaya Penuh per Outlet / Siklus</span>
                                <span class="font-semibold text-slate-800">
                                    {{ formatIDR(proration.unit_price) }}
                                </span>
                            </div>
                            <div class="flex justify-between items-center text-slate-600">
                                <span>Sisa Masa Aktif Periode Berjalan</span>
                                <span class="font-semibold text-slate-800">
                                    {{ proration.remaining_days }} dari
                                    {{ proration.total_cycle_days }} hari
                                </span>
                            </div>
                            <div
                                v-if="proration.expired_at"
                                class="flex justify-between items-center text-slate-600"
                            >
                                <span>Berlaku Hingga</span>
                                <span class="font-semibold text-slate-800">
                                    {{ formatDateID(proration.expired_at) }}
                                </span>
                            </div>
                        </div>

                        <div
                            class="bg-blue-50 text-blue-800 text-[11px] p-2.5 rounded-lg border border-blue-100 flex items-start gap-2"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" class="mt-0.5 shrink-0" />
                            <p class="leading-relaxed">
                                Biaya prorate dihitung proporsional ({{
                                    proration.remaining_days
                                }}
                                / {{ proration.total_cycle_days }} &times;
                                {{ formatIDR(proration.unit_price) }}). Pada periode perpanjangan
                                berikutnya, tagihan akan mencakup {{ activeOutletsCount + 1 }}
                                outlet aktif.
                            </p>
                        </div>
                    </div>

                    <!-- 3. Pilih Metode Pembayaran -->
                    <div
                        v-if="proration.prorated_amount > 0"
                        class="bg-white border border-slate-200 rounded-xl p-4"
                    >
                        <h3 class="font-bold text-slate-900 text-sm mb-3">
                            Pilih Metode Pembayaran
                        </h3>
                        <div class="space-y-2.5">
                            <!-- Midtrans -->
                            <div
                                v-if="isMidtransEnabled"
                                class="border rounded-lg p-3 cursor-pointer transition-colors duration-200 relative flex items-start gap-3"
                                :class="
                                    form.payment_method === 'midtrans'
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-slate-200 hover:border-slate-300'
                                "
                                @click="form.payment_method = 'midtrans'"
                            >
                                <div
                                    class="p-2 bg-blue-50 text-blue-600 rounded-lg shrink-0 mt-0.5"
                                >
                                    <FontAwesomeIcon :icon="faCreditCard" class="w-4 h-4" />
                                </div>
                                <div class="flex-1 pr-5">
                                    <div class="flex items-center gap-2">
                                        <span class="font-bold text-slate-900 text-xs">
                                            Pembayaran Online Otomatis
                                        </span>
                                        <span
                                            class="bg-emerald-50 text-emerald-700 text-[10px] font-bold px-1.5 py-0.5 rounded border border-emerald-100"
                                        >
                                            Rekomendasi
                                        </span>
                                    </div>
                                    <p class="text-[11px] text-slate-500 mt-0.5 leading-relaxed">
                                        Bayar secara instan menggunakan QRIS, Virtual Account (BCA,
                                        Mandiri, BNI, dll), GoPay, ShopeePay, atau Kartu Kredit.
                                    </p>
                                </div>
                                <div
                                    v-if="form.payment_method === 'midtrans'"
                                    class="absolute top-3 right-3 text-main"
                                >
                                    <FontAwesomeIcon :icon="faCheckCircle" />
                                </div>
                            </div>

                            <!-- Manual Bank Transfer -->
                            <div
                                class="border rounded-lg p-3 cursor-pointer transition-colors duration-200 relative flex items-start gap-3"
                                :class="
                                    form.payment_method === 'manual'
                                        ? 'border-main bg-main/5 ring-2 ring-inset ring-main/20'
                                        : 'border-slate-200 hover:border-slate-300'
                                "
                                @click="form.payment_method = 'manual'"
                            >
                                <div
                                    class="p-2 bg-slate-50 text-slate-600 rounded-lg shrink-0 mt-0.5"
                                >
                                    <FontAwesomeIcon :icon="faBuildingColumns" class="w-4 h-4" />
                                </div>
                                <div class="flex-1 pr-5">
                                    <div class="font-bold text-slate-900 text-xs">
                                        Transfer Bank Manual
                                    </div>
                                    <p class="text-[11px] text-slate-500 mt-0.5 leading-relaxed">
                                        Transfer langsung ke rekening resmi kami dan unggah bukti
                                        pembayaran untuk diverifikasi admin.
                                    </p>

                                    <div
                                        v-if="
                                            form.payment_method === 'manual' &&
                                            manualPaymentMethods.length > 0
                                        "
                                        class="mt-2.5 grid grid-cols-1 gap-1.5 pt-2.5 border-t border-slate-200"
                                    >
                                        <div
                                            class="text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-0.5"
                                        >
                                            Rekening Tersedia:
                                        </div>
                                        <div
                                            v-for="bank in manualPaymentMethods"
                                            :key="bank.id"
                                            class="flex flex-col sm:flex-row sm:items-center justify-between bg-white border border-slate-100 p-2 rounded-lg"
                                        >
                                            <div class="flex flex-col">
                                                <span class="text-xs font-bold text-slate-800">
                                                    {{ bank.bank_name }}
                                                </span>
                                                <span class="text-[11px] text-slate-500">
                                                    {{ bank.account_number }} (a/n
                                                    {{ bank.account_name }})
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div
                                    v-if="form.payment_method === 'manual'"
                                    class="absolute top-3 right-3 text-main"
                                >
                                    <FontAwesomeIcon :icon="faCheckCircle" />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Order Summary -->
                <div class="md:col-span-2">
                    <div
                        class="bg-white border border-slate-200 rounded-xl p-4 sticky top-4 space-y-3"
                    >
                        <h3 class="font-bold text-slate-900 text-sm border-b border-slate-100 pb-2">
                            Ringkasan Pembayaran
                        </h3>

                        <div class="space-y-2 text-xs">
                            <div class="flex justify-between">
                                <span class="text-slate-600">Item</span>
                                <span class="font-semibold text-slate-800 text-right">
                                    Tambah 1 Outlet ({{ draftOutlet.name }})
                                </span>
                            </div>

                            <div class="flex justify-between">
                                <span class="text-slate-600">Paket Langganan</span>
                                <span class="font-medium text-slate-800">{{ plan?.name }}</span>
                            </div>

                            <div class="flex justify-between">
                                <span class="text-slate-600">Prorate Sisa Periode</span>
                                <span class="font-medium text-slate-800">
                                    {{ proration.remaining_days }} /
                                    {{ proration.total_cycle_days }} hari
                                </span>
                            </div>

                            <div class="flex justify-between">
                                <span class="text-slate-600">Kuota Setelah Aktif</span>
                                <span class="font-medium text-slate-800">
                                    {{ activeOutletsCount + 1 }}
                                    <template v-if="plan?.max_outlets">
                                        / {{ plan.max_outlets }}
                                    </template>
                                    <template v-else> (Unlimited) </template>
                                </span>
                            </div>

                            <div class="border-t border-slate-100 pt-2"></div>

                            <div class="flex justify-between items-center">
                                <span class="font-bold text-slate-900">Total Pembayaran</span>
                                <span class="font-bold text-base text-main">
                                    {{ formatIDR(proration.prorated_amount) }}
                                </span>
                            </div>
                        </div>

                        <div class="pt-2">
                            <button
                                type="button"
                                :disabled="form.processing"
                                class="btn btn-main w-full py-2.5 text-center flex justify-center items-center rounded-lg font-bold text-xs min-h-[40px] cursor-pointer"
                                :class="{ 'opacity-50 cursor-not-allowed': form.processing }"
                                @click="confirmCheckout"
                            >
                                {{
                                    form.processing
                                        ? 'Memproses Tagihan...'
                                        : proration.prorated_amount > 0
                                          ? 'Lanjutkan Pembayaran'
                                          : 'Aktifkan Outlet Sekarang'
                                }}
                            </button>
                            <p class="text-[11px] text-center text-slate-500 mt-2">
                                Outlet akan otomatis aktif setelah pembayaran Anda berhasil
                                diverifikasi.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </MainPage>
</template>

<script setup>
import { Link, useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faArrowLeft,
    faBuildingColumns,
    faCheckCircle,
    faCreditCard,
    faInfoCircle,
    faStore,
} from '@fortawesome/free-solid-svg-icons'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatDateID } from '@/Composable/date'

const props = defineProps({
    draftOutlet: {
        type: Object,
        required: true,
    },
    subscription: {
        type: Object,
        required: true,
    },
    plan: {
        type: Object,
        required: true,
    },
    proration: {
        type: Object,
        required: true,
    },
    manualPaymentMethods: {
        type: Array,
        default: () => [],
    },
    isMidtransEnabled: {
        type: Boolean,
        default: true,
    },
    activeOutletsCount: {
        type: Number,
        default: 0,
    },
})

const form = useForm({
    payment_method: props.isMidtransEnabled ? 'midtrans' : 'manual',
})

const confirmCheckout = () => {
    form.post(route('settings.outlets.store'), {
        preserveScroll: true,
    })
}
</script>
