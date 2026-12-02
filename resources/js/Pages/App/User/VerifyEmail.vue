<template>
    <div class="h-full flex flex-col justify-between overflow-hidden">
        <!-- Top: Logo & Badge -->
        <div class="shrink-0 flex items-center justify-between gap-2">
            <img class="h-7 sm:h-9 object-contain" src="/img/logo-colored.png" alt="Logo" />
            <span
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold bg-amber-50 text-amber-700 border border-amber-200"
            >
                <FontAwesomeIcon :icon="faEnvelopeOpenText" class="text-[11px]" />
                Menunggu Verifikasi
            </span>
        </div>

        <!-- Middle: Verification Info -->
        <div
            class="flex-1 min-h-0 flex flex-col justify-center py-2 space-y-3 overflow-y-auto no-scrollbar"
        >
            <div
                class="w-14 h-14 rounded-2xl bg-main/10 text-main flex items-center justify-center shrink-0"
            >
                <FontAwesomeIcon :icon="faEnvelopeCircleCheck" class="text-2xl" />
            </div>

            <div class="space-y-1">
                <h1
                    class="text-xl sm:text-2xl lg:text-3xl font-bold text-neutral-900 leading-tight"
                >
                    Cek Email Kamu, Yuk!
                </h1>
                <p class="text-xs sm:text-sm text-slate-600 leading-relaxed">
                    Kami sudah mengirimkan tautan verifikasi ke alamat email berikut untuk
                    mengamankan akun tokomu:
                </p>
            </div>

            <div
                v-if="displayEmail"
                class="bg-slate-50 border border-slate-200 rounded-xl p-3 flex items-center gap-2.5"
            >
                <div
                    class="w-8 h-8 rounded-lg bg-white border border-slate-200 flex items-center justify-center text-slate-600 shrink-0"
                >
                    <FontAwesomeIcon :icon="faAt" class="text-xs" />
                </div>
                <span class="text-xs sm:text-sm font-bold text-slate-900 break-all">
                    {{ displayEmail }}
                </span>
            </div>

            <div
                class="bg-blue-50/70 border border-blue-100 rounded-xl p-3 text-xs text-blue-800 leading-relaxed"
            >
                Buka kotak masuk (atau folder Spam/Promosi), lalu klik tombol
                <strong>Verifikasi Email</strong>. Kamu juga bisa membukanya dari HP — halaman ini
                akan lanjut otomatis begitu emailmu terverifikasi.
            </div>

            <div
                v-if="flashSuccess"
                class="bg-emerald-50 border border-emerald-200 rounded-xl p-2.5 text-xs text-emerald-800 font-medium"
            >
                {{ flashSuccess }}
            </div>

            <div
                v-if="statusHint || flashFailed"
                class="bg-amber-50 border border-amber-200 rounded-xl p-2.5 text-xs text-amber-800 font-medium"
            >
                {{ statusHint || flashFailed }}
            </div>
        </div>

        <!-- Bottom: Docked Actions -->
        <div class="shrink-0 space-y-2 pt-2 safe-pb pb-14 sm:pb-0">
            <button
                type="button"
                class="btn btn-main w-full py-2.5 text-sm sm:text-base font-bold justify-center min-h-[44px]"
                :disabled="checkingStatus"
                @click="checkVerificationStatus(true)"
            >
                <FontAwesomeIcon
                    :icon="faCircleCheck"
                    class="mr-1.5"
                    :class="{ 'animate-pulse': checkingStatus }"
                />
                {{ checkingStatus ? 'Memeriksa Status...' : 'Saya Sudah Verifikasi' }}
            </button>

            <div class="flex items-center justify-between gap-2 pt-1">
                <button
                    type="button"
                    class="btn btn-outline-main flex-1 py-2 text-xs sm:text-sm font-semibold justify-center min-h-[44px]"
                    :disabled="resendForm.processing || cooldownSeconds > 0"
                    @click="resendVerification"
                >
                    <FontAwesomeIcon :icon="faRotateRight" class="mr-1.5 text-xs" />
                    <span v-if="cooldownSeconds > 0"> Kirim Ulang ({{ cooldownSeconds }}d) </span>
                    <span v-else>Kirim Ulang Email</span>
                </button>

                <Link
                    :href="route('logout')"
                    method="delete"
                    as="button"
                    class="btn btn-flat px-3 py-2 text-xs sm:text-sm font-medium text-rose-600 hover:bg-rose-50 min-h-[44px] inline-flex items-center justify-center gap-1.5 shrink-0"
                >
                    <FontAwesomeIcon :icon="faRightFromBracket" class="text-xs" />
                    Keluar
                </Link>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faAt,
    faCircleCheck,
    faEnvelopeCircleCheck,
    faEnvelopeOpenText,
    faRightFromBracket,
    faRotateRight,
} from '@fortawesome/free-solid-svg-icons'
import AuthLayout from '@/Layout/AuthLayout.vue'

defineOptions({
    layout: AuthLayout,
})

const props = defineProps({
    email: {
        type: String,
        default: null,
    },
})

const page = usePage()
const resendForm = useForm({})

const checkingStatus = ref(false)
const statusHint = ref('')
const cooldownSeconds = ref(0)

let pollTimer = null
let cooldownTimer = null

const displayEmail = computed(() => props.email || page.props.auth?.email || '')
const flashSuccess = computed(() => page.props.app?.flash?.success)
const flashFailed = computed(() => page.props.app?.flash?.failed || page.props.app?.flash?.error)

const startCooldown = (seconds = 30) => {
    cooldownSeconds.value = seconds
    if (cooldownTimer) {
        clearInterval(cooldownTimer)
    }
    cooldownTimer = setInterval(() => {
        if (cooldownSeconds.value > 0) {
            cooldownSeconds.value--
        } else {
            clearInterval(cooldownTimer)
            cooldownTimer = null
        }
    }, 1000)
}

const checkVerificationStatus = async (isManual = false) => {
    if (checkingStatus.value) {
        return
    }

    if (isManual) {
        checkingStatus.value = true
        statusHint.value = ''
    }

    try {
        const { data } = await axios.get(route('verification.status'), {
            headers: {
                'X-No-Progress': '1',
            },
        })

        if (data?.verified) {
            stopPolling()
            router.visit(route('overview'))
            return
        }

        if (isManual) {
            statusHint.value =
                'Verifikasi belum terdeteksi nih. Pastikan kamu sudah klik tautan di email ya!'
        }
    } catch {
        if (isManual) {
            statusHint.value = 'Gagal memeriksa status verifikasi. Coba lagi sebentar lagi ya.'
        }
    } finally {
        if (isManual) {
            checkingStatus.value = false
        }
    }
}

const resendVerification = () => {
    statusHint.value = ''
    resendForm.post(route('verification.send'), {
        preserveScroll: true,
        onSuccess: () => {
            startCooldown(30)
        },
    })
}

const handleVisibilityOrFocus = () => {
    if (document.visibilityState === 'visible') {
        checkVerificationStatus(false)
    }
}

const stopPolling = () => {
    if (pollTimer) {
        clearInterval(pollTimer)
        pollTimer = null
    }
}

onMounted(() => {
    pollTimer = setInterval(() => {
        if (document.visibilityState === 'visible') {
            checkVerificationStatus(false)
        }
    }, 5000)

    window.addEventListener('focus', handleVisibilityOrFocus)
    document.addEventListener('visibilitychange', handleVisibilityOrFocus)
})

onBeforeUnmount(() => {
    stopPolling()
    if (cooldownTimer) {
        clearInterval(cooldownTimer)
        cooldownTimer = null
    }
    window.removeEventListener('focus', handleVisibilityOrFocus)
    document.removeEventListener('visibilitychange', handleVisibilityOrFocus)
})
</script>
