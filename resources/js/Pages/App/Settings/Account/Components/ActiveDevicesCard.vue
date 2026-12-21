<template>
    <div class="bg-white rounded-xl border border-slate-200 p-5">
        <div
            class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3 mb-4"
        >
            <h3 class="text-base font-semibold text-slate-800 flex items-center gap-2">
                <FontAwesomeIcon :icon="faShieldHalved" class="text-main" />
                <span>Perangkat & Sesi Aktif</span>
            </h3>

            <button
                v-if="otherDevicesCount > 0"
                type="button"
                class="text-xs font-medium text-rose-600 hover:text-rose-700 disabled:opacity-50"
                :disabled="processing"
                @click="confirmRevokeOthers"
            >
                Keluar dari semua perangkat lain
            </button>
        </div>

        <p class="text-xs text-slate-400 mb-4 leading-relaxed">
            Daftar perangkat yang menyimpan sesi login dengan fitur <strong>Ingat Saya</strong>.
            Setiap perangkat memiliki sesi terpisah dan dapat dicabut kapan saja.
        </p>

        <div
            v-if="devices.length === 0"
            class="rounded-lg border border-dashed border-slate-200 bg-slate-50/60 p-4 text-center text-xs text-slate-500"
        >
            Tidak ada perangkat dengan sesi <strong>Ingat Saya</strong> yang aktif saat ini.
        </div>

        <div v-else class="divide-y divide-slate-100">
            <div
                v-for="device in devices"
                :key="device.id"
                class="py-3 first:pt-0 last:pb-0 flex items-start justify-between gap-3"
            >
                <div class="flex items-start gap-3 min-w-0">
                    <div
                        class="h-9 w-9 rounded-lg border border-slate-200 bg-slate-50 text-slate-600 flex items-center justify-center shrink-0"
                    >
                        <FontAwesomeIcon :icon="resolveDeviceIcon(device.device_type)" />
                    </div>

                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-medium text-slate-800 truncate">
                                {{ device.device_name }}
                            </span>
                            <span
                                v-if="device.is_current"
                                class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200"
                            >
                                Perangkat ini
                            </span>
                        </div>

                        <div
                            class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-slate-500"
                        >
                            <span v-if="device.ip_address" class="inline-flex items-center gap-1">
                                <FontAwesomeIcon :icon="faLocationDot" class="text-slate-400" />
                                {{ device.ip_address }}
                            </span>
                            <span class="inline-flex items-center gap-1">
                                <FontAwesomeIcon :icon="faClock" class="text-slate-400" />
                                Aktif {{ formatRelativeTime(device.last_used_at) }}
                            </span>
                        </div>
                    </div>
                </div>

                <button
                    v-if="!device.is_current"
                    type="button"
                    class="btn btn-xs border border-slate-200 text-rose-600 hover:bg-rose-50 hover:border-rose-200 shrink-0 flex items-center gap-1.5"
                    :disabled="processing"
                    @click="confirmRevokeDevice(device)"
                >
                    <FontAwesomeIcon :icon="faRightFromBracket" />
                    <span>Keluar</span>
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faClock,
    faDesktop,
    faLocationDot,
    faMobileScreen,
    faRightFromBracket,
    faShieldHalved,
    faTabletScreenButton,
} from '@fortawesome/free-solid-svg-icons'
import { useModalStore } from '@/store/notification'

const props = defineProps({
    devices: {
        type: Array,
        default: () => [],
    },
})

const modalStore = useModalStore()
const processing = ref(false)

const otherDevicesCount = computed(
    () => props.devices.filter(device => !device.is_current).length
)

const resolveDeviceIcon = deviceType => {
    if (deviceType === 'mobile') return faMobileScreen
    if (deviceType === 'tablet') return faTabletScreenButton
    return faDesktop
}

const formatRelativeTime = isoString => {
    if (!isoString) return '-'
    const date = new Date(isoString)
    const diffSeconds = Math.floor((Date.now() - date.getTime()) / 1000)

    if (diffSeconds < 60) return 'baru saja'
    if (diffSeconds < 3600) return `${Math.floor(diffSeconds / 60)} menit lalu`
    if (diffSeconds < 86400) return `${Math.floor(diffSeconds / 3600)} jam lalu`
    if (diffSeconds < 604800) return `${Math.floor(diffSeconds / 86400)} hari lalu`

    return date.toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    })
}

const confirmRevokeDevice = device => {
    modalStore.confirm({
        type: 'danger',
        title: 'Keluarkan Perangkat?',
        message: `Sesi login pada ${device.device_name} akan segera diakhiri dan perlu masuk kembali.`,
        confirmText: 'Ya, Keluarkan',
        onConfirm: () => {
            processing.value = true
            router.delete(route('settings.account.devices.revoke', device.id), {
                preserveScroll: true,
                only: ['devices', 'app'],
                onFinish: () => {
                    processing.value = false
                },
            })
        },
    })
}

const confirmRevokeOthers = () => {
    modalStore.confirm({
        type: 'danger',
        title: 'Keluar dari Semua Perangkat Lain?',
        message:
            'Seluruh sesi login di perangkat lain akan langsung diakhiri. Perangkat ini akan tetap masuk.',
        confirmText: 'Ya, Keluarkan Semua',
        onConfirm: () => {
            processing.value = true
            router.delete(route('settings.account.devices.revoke-others'), {
                preserveScroll: true,
                only: ['devices', 'app'],
                onFinish: () => {
                    processing.value = false
                },
            })
        },
    })
}
</script>
