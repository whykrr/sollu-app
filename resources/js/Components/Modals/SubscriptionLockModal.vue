<template>
    <div
        v-if="shouldShowModal"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/75 backdrop-blur-xs p-3 sm:p-4"
    >
        <!-- MODE A: INTERACTIVE PLAN PICKER DIALOG (NEW MERCHANT ONBOARDING) -->
        <div
            v-if="lockReason === 'no_subscription'"
            class="bg-white rounded-2xl w-full max-h-[92svh] flex flex-col shadow-2xl border border-slate-200 overflow-hidden animate-in fade-in zoom-in duration-200"
            :class="pickerContainerWidthClass"
        >
            <!-- Header -->
            <div
                class="shrink-0 px-4 sm:px-6 pt-4 sm:pt-5 pb-3 border-b border-slate-100 text-center"
            >
                <span
                    class="inline-flex items-center gap-1.5 px-3 py-1 mb-2 text-xs font-bold rounded-full bg-main/10 text-main border border-main/20"
                >
                    <FontAwesomeIcon :icon="faRocket" class="text-[11px]" />
                    Langkah Aktivasi Toko
                </span>
                <h3 class="text-lg sm:text-2xl font-bold text-slate-900">
                    Yuk, Pilih Paket untuk Tokomu!
                </h3>
                <p class="text-xs sm:text-sm text-slate-600 mt-1 max-w-xl mx-auto">
                    Emailmu sudah terverifikasi. Pilih paket yang paling pas dengan kebutuhan
                    bisnismu — tersedia opsi uji coba gratis maupun berlangganan langsung.
                </p>
            </div>

            <!-- Scrollable Plan Cards -->
            <div class="flex-1 min-h-0 overflow-y-auto p-4 sm:p-5 bg-slate-50/60">
                <div v-if="availablePlans.length > 0" class="grid gap-3" :class="pickerGridClass">
                    <div
                        v-for="plan in availablePlans"
                        :key="plan.id"
                        class="group bg-white rounded-xl border p-3.5 sm:p-4 flex flex-col justify-between text-left cursor-pointer select-none transition-colors duration-200"
                        :class="[
                            selectedPlanId === plan.id
                                ? 'border-main bg-main/[0.03] ring-2 ring-inset ring-main/20'
                                : 'border-slate-200 hover:border-slate-300',
                        ]"
                        @click="selectedPlanId = plan.id"
                    >
                        <div>
                            <!-- Plan Title & Radio Indicator -->
                            <div class="flex items-start justify-between gap-2 mb-2">
                                <div>
                                    <span
                                        v-if="plan.is_custom"
                                        class="inline-block px-1.5 py-0.5 mb-1 text-[10px] font-bold uppercase tracking-wider rounded bg-purple-100 text-purple-700"
                                    >
                                        Khusus Tokomu
                                    </span>
                                    <h4 class="text-base sm:text-lg font-bold text-slate-900">
                                        {{ plan.name }}
                                    </h4>
                                </div>
                                <div class="shrink-0 mt-0.5">
                                    <FontAwesomeIcon
                                        v-if="selectedPlanId === plan.id"
                                        :icon="faCircleCheck"
                                        class="text-main text-lg"
                                    />
                                    <div
                                        v-else
                                        class="w-4 h-4 rounded-full border border-slate-300 group-hover:border-slate-400"
                                    />
                                </div>
                            </div>

                            <!-- Quota & Trial Badges -->
                            <div class="flex flex-wrap items-center gap-1.5 mb-2.5">
                                <span
                                    v-if="plan.is_unlimited_outlets"
                                    class="px-2 py-0.5 text-[11px] font-semibold rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200"
                                >
                                    Unlimited Cabang
                                </span>
                                <span
                                    v-else
                                    class="px-2 py-0.5 text-[11px] font-semibold rounded-md bg-slate-100 text-slate-700 border border-slate-200"
                                >
                                    Maks. {{ plan.max_outlets }} Cabang
                                </span>

                                <span
                                    v-if="canUseTrial && plan.has_trial"
                                    class="px-2 py-0.5 text-[11px] font-semibold rounded-md bg-amber-50 text-amber-700 border border-amber-200"
                                >
                                    Trial Gratis {{ plan.trial_duration_days }} Hari
                                </span>
                            </div>

                            <!-- Pricing -->
                            <div class="py-2.5 border-y border-slate-100 mb-2.5">
                                <div class="text-lg sm:text-xl font-black text-main">
                                    {{ formatIDR(plan.price_per_outlet) }}
                                    <span class="text-xs font-normal text-slate-500">
                                        / outlet / bln
                                    </span>
                                </div>
                                <div
                                    v-if="plan.yearly_discount_percent > 0"
                                    class="text-[11px] font-semibold text-emerald-600 mt-0.5"
                                >
                                    Hemat {{ plan.yearly_discount_percent }}% untuk langganan
                                    tahunan
                                </div>
                            </div>

                            <!-- Feature Highlights -->
                            <ul
                                v-if="plan.features && plan.features.length > 0"
                                class="space-y-1.5 text-xs text-slate-600 mb-3"
                            >
                                <li
                                    v-for="(feat, fIdx) in plan.features.slice(0, 4)"
                                    :key="fIdx"
                                    class="flex items-start gap-1.5"
                                >
                                    <FontAwesomeIcon
                                        :icon="faCheck"
                                        class="text-emerald-500 text-[11px] mt-0.5 shrink-0"
                                    />
                                    <span class="leading-snug text-slate-700">
                                        {{ feat.title }}
                                    </span>
                                </li>
                                <li
                                    v-if="plan.features.length > 4"
                                    class="text-[11px] text-slate-400 pl-4"
                                >
                                    + {{ plan.features.length - 4 }} fitur lainnya
                                </li>
                            </ul>
                        </div>

                        <Link
                            :href="route('settings.billing.checkout', plan.id)"
                            class="btn w-full py-2 text-xs sm:text-sm font-bold justify-center min-h-[40px]"
                            :class="selectedPlanId === plan.id ? 'btn-main' : 'btn-outline-main'"
                        >
                            Pilih {{ plan.name }}
                            <FontAwesomeIcon :icon="faArrowRight" class="ml-1 text-xs" />
                        </Link>
                    </div>
                </div>

                <!-- Fallback if no plans configured yet -->
                <div
                    v-else
                    class="bg-white rounded-xl border border-slate-200 p-6 text-center space-y-3"
                >
                    <p class="text-sm text-slate-600">
                        Belum ada paket publik yang tersedia saat ini. Silakan buka halaman katalog
                        paket atau hubungi tim dukungan kami.
                    </p>
                    <Link
                        v-if="plansUrl"
                        :href="plansUrl"
                        class="btn btn-main py-2 px-4 text-xs font-bold inline-flex justify-center"
                    >
                        Buka Halaman Paket
                    </Link>
                </div>
            </div>

            <!-- Footer Actions -->
            <div
                class="shrink-0 px-4 sm:px-6 py-3 bg-white border-t border-slate-100 flex flex-col sm:flex-row items-center justify-between gap-2.5"
            >
                <div class="flex items-center gap-4 text-xs text-slate-500 order-2 sm:order-1">
                    <Link
                        v-if="plansUrl"
                        :href="plansUrl"
                        class="hover:text-main font-medium underline underline-offset-2"
                    >
                        Bandingkan Detail Paket
                    </Link>
                    <Link
                        :href="route('logout')"
                        method="delete"
                        as="button"
                        class="hover:text-rose-600 font-medium inline-flex items-center gap-1 cursor-pointer"
                    >
                        <FontAwesomeIcon :icon="faRightFromBracket" class="w-3.5 h-3.5" />
                        Keluar Akun
                    </Link>
                </div>

                <Link
                    v-if="selectedPlan"
                    :href="route('settings.billing.checkout', selectedPlan.id)"
                    class="btn btn-main w-full sm:w-auto px-5 py-2.5 text-xs sm:text-sm font-bold justify-center min-h-[44px] sm:min-h-[38px] order-1 sm:order-2"
                >
                    Lanjut Checkout {{ selectedPlan.name }}
                    <FontAwesomeIcon :icon="faArrowRight" class="ml-1.5 text-xs" />
                </Link>
            </div>
        </div>

        <!-- MODE B: STANDARD LOCK MODAL (PAYMENT PENDING / EXPIRED) -->
        <div
            v-else
            class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-slate-100 text-center animate-in fade-in zoom-in duration-200"
        >
            <!-- Status Badge & Icon -->
            <div
                class="mx-auto flex h-16 w-16 items-center justify-center rounded-full mb-4 shadow-inner"
                :class="
                    lockReason === 'payment_pending'
                        ? 'bg-amber-100 text-amber-600 ring-8 ring-amber-50'
                        : lockReason === 'trial_expired'
                          ? 'bg-purple-100 text-purple-600 ring-8 ring-purple-50'
                          : 'bg-rose-100 text-rose-600 ring-8 ring-rose-50'
                "
            >
                <FontAwesomeIcon :icon="modalIcon" size="2x" class="h-8 w-8" />
            </div>

            <span
                class="inline-block px-3 py-1 mb-2 text-xs font-bold rounded-full uppercase tracking-wider"
                :class="
                    lockReason === 'payment_pending'
                        ? 'bg-amber-50 text-amber-700 border border-amber-200'
                        : lockReason === 'trial_expired'
                          ? 'bg-purple-50 text-purple-700 border border-purple-200'
                          : 'bg-rose-50 text-rose-700 border border-rose-200'
                "
            >
                {{ badgeText }}
            </span>

            <!-- Title -->
            <h3 class="text-xl font-bold text-gray-900 mb-2">
                {{ modalTitle }}
            </h3>

            <!-- Explanatory Guidance -->
            <p class="text-sm text-gray-600 mb-6 leading-relaxed">
                {{ modalMessage }}
            </p>

            <!-- Actions -->
            <div class="flex flex-col gap-2.5">
                <Link
                    v-if="primaryActionUrl"
                    :href="primaryActionUrl"
                    class="btn btn-main w-full py-2.5 text-sm font-bold justify-center min-h-[44px]"
                >
                    {{ primaryActionLabel }}
                </Link>

                <Link
                    v-if="lockReason === 'payment_pending' && plansUrl"
                    :href="plansUrl"
                    class="btn btn-slate-400 w-full py-2 text-xs font-semibold justify-center min-h-[40px]"
                >
                    Lihat Pilihan Paket Lain
                </Link>

                <div
                    class="pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-gray-500"
                >
                    <Link
                        :href="route('settings.billing.index')"
                        class="hover:text-main font-medium underline underline-offset-2"
                    >
                        Menu Billing & Riwayat
                    </Link>

                    <Link
                        :href="route('logout')"
                        method="delete"
                        as="button"
                        class="hover:text-rose-600 font-medium inline-flex items-center gap-1 cursor-pointer"
                    >
                        <FontAwesomeIcon :icon="faRightFromBracket" class="w-3.5 h-3.5" />
                        Keluar Akun
                    </Link>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faArrowRight,
    faCheck,
    faCircleCheck,
    faCreditCard,
    faHourglassEnd,
    faLock,
    faRightFromBracket,
    faRocket,
} from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'

const page = usePage()

const selectedPlanId = ref(null)

const lockData = computed(() => page.props.subscription_lock || {})
const isLocked = computed(() => Boolean(lockData.value.is_locked))
const lockReason = computed(() => lockData.value.lock_reason || 'subscription_expired')
const invoiceUrl = computed(() => lockData.value.invoice_url)
const plansUrl = computed(() => lockData.value.plans_url)
const canUseTrial = computed(() => Boolean(lockData.value.can_use_trial))
const availablePlans = computed(() => lockData.value.available_plans || [])

const selectedPlan = computed(() => {
    return (
        availablePlans.value.find(p => p.id === selectedPlanId.value) ||
        availablePlans.value[0] ||
        null
    )
})

// Do not show modal on Billing pages, Account/Profile pages, or Verification/Logout routes
const isExemptRoute = computed(() => {
    const url = page.url || ''
    return (
        url.startsWith('/settings/billing') ||
        url.startsWith('/settings/account') ||
        url.startsWith('/settings/profile') ||
        url.startsWith('/email/verify') ||
        url.startsWith('/logout')
    )
})

const shouldShowModal = computed(() => isLocked.value && !isExemptRoute.value)

const pickerContainerWidthClass = computed(() => {
    const count = availablePlans.value.length
    if (count <= 1) {
        return 'max-w-lg'
    }
    if (count === 2) {
        return 'max-w-3xl'
    }
    return 'max-w-5xl'
})

const pickerGridClass = computed(() => {
    const count = availablePlans.value.length
    if (count <= 1) {
        return 'grid-cols-1 max-w-md mx-auto'
    }
    if (count === 2) {
        return 'grid-cols-1 md:grid-cols-2'
    }
    return 'grid-cols-1 md:grid-cols-3'
})

const modalIcon = computed(() => {
    if (lockReason.value === 'payment_pending') return faCreditCard
    if (lockReason.value === 'trial_expired') return faHourglassEnd
    return faLock
})

const badgeText = computed(() => {
    if (lockReason.value === 'payment_pending') return 'Menunggu Pembayaran'
    if (lockReason.value === 'trial_expired') return 'Masa Uji Coba Berakhir'
    return 'Langganan Kedaluwarsa'
})

const modalTitle = computed(() => {
    if (lockReason.value === 'payment_pending') return 'Pembayaran Tagihan Diperlukan'
    if (lockReason.value === 'trial_expired') return 'Masa Uji Coba Gratis Selesai'
    return 'Masa Langganan Telah Berakhir'
})

const modalMessage = computed(() => {
    if (lockReason.value === 'payment_pending') {
        return 'Bisnis Anda memiliki tagihan langganan yang belum diselesaikan. Harap selesaikan pembayaran tagihan agar operasional kasir dan manajemen produk dapat dibuka kembali.'
    }
    if (lockReason.value === 'trial_expired') {
        return 'Masa uji coba gratis tokomu telah selesai. Pilih salah satu paket langganan Sollu untuk melanjutkan aktivitas penjualan dan operasional usahamu.'
    }
    return 'Masa aktif paket langganan tokomu telah berakhir. Silakan lakukan perpanjangan atau pilih paket baru untuk membuka kembali akses fitur tokomu.'
})

const primaryActionUrl = computed(() => {
    if (lockReason.value === 'payment_pending' && invoiceUrl.value) {
        return invoiceUrl.value
    }
    return plansUrl.value
})

const primaryActionLabel = computed(() => {
    if (lockReason.value === 'payment_pending') return 'Bayar Tagihan Sekarang'
    if (lockReason.value === 'trial_expired') return 'Pilih Paket Langganan'
    return 'Perpanjang / Pilih Paket'
})

watch(
    availablePlans,
    plans => {
        if (plans.length > 0 && !plans.some(p => p.id === selectedPlanId.value)) {
            selectedPlanId.value = plans[0].id
        }
    },
    { immediate: true }
)
</script>
