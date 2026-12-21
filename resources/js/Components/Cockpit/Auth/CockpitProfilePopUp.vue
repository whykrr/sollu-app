<template>
    <div class="p-4 space-y-4">
        <!-- Section 1: Profil Pengguna -->
        <div class="bg-white rounded-xl border border-slate-100 p-4 shadow-xs space-y-3">
            <div class="flex justify-between items-center border-b border-slate-100 pb-2">
                <div class="font-semibold text-neutral-800 text-sm flex items-center gap-1.5">
                    <FontAwesomeIcon :icon="faUser" class="text-indigo-600 text-xs" />
                    Informasi Profil
                </div>
                <span
                    class="text-[10px] uppercase font-bold px-2 py-0.5 bg-indigo-50 text-indigo-700 rounded-md"
                >
                    Cockpit User
                </span>
            </div>

            <form class="space-y-3" @submit.prevent="submitProfile">
                <TextField
                    v-model="profileForm.name"
                    label="Nama Lengkap"
                    :error="profileForm.errors.name"
                    placeholder="Masukkan nama pengguna"
                    required
                />

                <div>
                    <TextField :model-value="auth?.email || ''" label="Email Akun" disabled />
                    <p class="text-[11px] text-neutral-400 mt-1">
                        Email akun Cockpit bersifat permanen dan tidak dapat diubah.
                    </p>
                </div>

                <div class="flex justify-end pt-1">
                    <button
                        type="submit"
                        :disabled="profileForm.processing || !profileForm.isDirty"
                        class="btn bg-indigo-600 hover:bg-indigo-700 text-white text-xs py-1.5 px-3 rounded-lg font-medium transition-colors disabled:opacity-50"
                    >
                        Simpan Profil
                    </button>
                </div>
            </form>
        </div>

        <!-- Section 2: Keamanan / Ubah Kata Sandi -->
        <div class="bg-white rounded-xl border border-slate-100 p-4 shadow-xs space-y-3">
            <div class="flex justify-between items-center border-b border-slate-100 pb-2">
                <div class="font-semibold text-neutral-800 text-sm flex items-center gap-1.5">
                    <FontAwesomeIcon :icon="faKey" class="text-amber-500 text-xs" />
                    Keamanan & Kata Sandi
                </div>
            </div>

            <form class="space-y-3" @submit.prevent="submitPassword">
                <PasswordField
                    v-model="passwordForm.current_password"
                    label="Kata Sandi Saat Ini"
                    :error="passwordForm.errors.current_password"
                    placeholder="••••••••"
                    required
                />

                <PasswordField
                    v-model="passwordForm.new_password"
                    label="Kata Sandi Baru"
                    :error="passwordForm.errors.new_password"
                    placeholder="Minimal 8 karakter"
                    required
                />

                <PasswordField
                    v-model="passwordForm.new_password_confirmation"
                    label="Konfirmasi Kata Sandi Baru"
                    :error="passwordForm.errors.new_password_confirmation"
                    placeholder="Ketik ulang kata sandi baru"
                    required
                />

                <div class="flex justify-end pt-1">
                    <button
                        type="submit"
                        :disabled="passwordForm.processing || !passwordForm.isDirty"
                        class="btn bg-slate-800 hover:bg-slate-900 text-white text-xs py-1.5 px-3 rounded-lg font-medium transition-colors disabled:opacity-50"
                    >
                        Ubah Kata Sandi
                    </button>
                </div>
            </form>
        </div>

        <!-- Section 3: Perangkat & Sesi Aktif -->
        <div class="bg-white rounded-xl border border-slate-100 p-4 space-y-3">
            <div
                class="flex flex-wrap justify-between items-center gap-2 border-b border-slate-100 pb-2"
            >
                <div class="font-semibold text-neutral-800 text-sm flex items-center gap-1.5">
                    <FontAwesomeIcon :icon="faShieldHalved" class="text-indigo-600 text-xs" />
                    Perangkat & Sesi Aktif
                </div>
                <button
                    v-if="otherDevicesCount > 0"
                    type="button"
                    class="text-[11px] font-medium text-rose-600 hover:text-rose-700 disabled:opacity-50"
                    :disabled="deviceProcessing"
                    @click="confirmRevokeOthers"
                >
                    Keluar semua lainnya
                </button>
            </div>

            <div v-if="devicesLoading" class="py-4 text-center text-xs text-neutral-400">
                Memuat daftar perangkat...
            </div>

            <div v-else-if="devicesError" class="py-3 text-center text-xs text-rose-600">
                {{ devicesError }}
                <button
                    type="button"
                    class="ml-1 underline font-medium"
                    @click="fetchDevices"
                >
                    Coba lagi
                </button>
            </div>

            <div
                v-else-if="devices.length === 0"
                class="rounded-lg border border-dashed border-slate-200 bg-slate-50/70 p-3 text-center text-xs text-neutral-500"
            >
                Tidak ada perangkat dengan sesi <strong>Ingat Saya</strong> yang aktif saat ini.
            </div>

            <div v-else class="divide-y divide-slate-100">
                <div
                    v-for="device in devices"
                    :key="device.id"
                    class="py-2.5 first:pt-0 last:pb-0 flex items-start justify-between gap-2.5"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <div
                            class="h-8 w-8 rounded-lg border border-slate-200 bg-slate-50 text-slate-600 flex items-center justify-center shrink-0 text-xs"
                        >
                            <FontAwesomeIcon :icon="resolveDeviceIcon(device.device_type)" />
                        </div>
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="text-xs font-semibold text-neutral-800 truncate">
                                    {{ device.device_name }}
                                </span>
                                <span
                                    v-if="device.is_current"
                                    class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200"
                                >
                                    Perangkat ini
                                </span>
                            </div>
                            <div
                                class="mt-0.5 flex flex-wrap items-center gap-x-2 text-[11px] text-neutral-400"
                            >
                                <span v-if="device.ip_address">{{ device.ip_address }}</span>
                                <span>Aktif {{ formatRelativeTime(device.last_used_at) }}</span>
                            </div>
                        </div>
                    </div>

                    <button
                        v-if="!device.is_current"
                        type="button"
                        class="text-[11px] font-medium text-rose-600 border border-slate-200 hover:bg-rose-50 hover:border-rose-200 rounded-md px-2 py-1 shrink-0 disabled:opacity-50"
                        :disabled="deviceProcessing"
                        @click="confirmRevokeDevice(device)"
                    >
                        Keluar
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import axios from 'axios'
import { useForm, usePage } from '@inertiajs/vue3'
import { computed, onMounted, ref } from 'vue'
import TextField from '@/Components/Form/TextField.vue'
import PasswordField from '@/Components/Form/PasswordField.vue'
import { useModalStore, useToastStore } from '@/store/notification'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faDesktop,
    faKey,
    faMobileScreen,
    faShieldHalved,
    faTabletScreenButton,
    faUser,
} from '@fortawesome/free-solid-svg-icons'

defineOptions({
    name: 'CockpitProfilePopUp',
})

const auth = computed(() => usePage().props.auth)
const modalStore = useModalStore()
const toastStore = useToastStore()

const devices = ref([])
const devicesLoading = ref(false)
const devicesError = ref('')
const deviceProcessing = ref(false)

const otherDevicesCount = computed(() => devices.value.filter(device => !device.is_current).length)

const profileForm = useForm({
    name: auth.value?.name || '',
})

const passwordForm = useForm({
    current_password: '',
    new_password: '',
    new_password_confirmation: '',
})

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

const fetchDevices = async () => {
    devicesLoading.value = true
    devicesError.value = ''
    try {
        const { data } = await axios.get(route('cockpit.profile.devices.index'))
        devices.value = Array.isArray(data?.devices) ? data.devices : []
    } catch {
        devicesError.value = 'Gagal memuat daftar perangkat.'
    } finally {
        devicesLoading.value = false
    }
}

const confirmRevokeDevice = device => {
    modalStore.confirm({
        type: 'danger',
        title: 'Keluarkan Perangkat?',
        message: `Sesi login pada ${device.device_name} akan segera diakhiri dan perlu masuk kembali.`,
        confirmText: 'Ya, Keluarkan',
        onConfirm: async () => {
            deviceProcessing.value = true
            try {
                const { data } = await axios.delete(route('cockpit.profile.devices.revoke', device.id))
                toastStore.addToast({
                    type: 'success',
                    message: data?.message || 'Perangkat berhasil dikeluarkan.',
                })
                await fetchDevices()
            } catch (error) {
                toastStore.addToast({
                    type: 'error',
                    message: error?.response?.data?.message || 'Gagal mengeluarkan perangkat.',
                })
            } finally {
                deviceProcessing.value = false
            }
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
        onConfirm: async () => {
            deviceProcessing.value = true
            try {
                const { data } = await axios.delete(route('cockpit.profile.devices.revoke-others'))
                toastStore.addToast({
                    type: 'success',
                    message: data?.message || 'Semua sesi di perangkat lain berhasil dikeluarkan.',
                })
                await fetchDevices()
            } catch (error) {
                toastStore.addToast({
                    type: 'error',
                    message:
                        error?.response?.data?.message || 'Gagal mengeluarkan perangkat lain.',
                })
            } finally {
                deviceProcessing.value = false
            }
        },
    })
}

const submitProfile = () => {
    profileForm.patch(route('cockpit.profile.update'), {
        preserveScroll: true,
    })
}

const submitPassword = () => {
    passwordForm.put(route('cockpit.profile.password.update'), {
        preserveScroll: true,
        onSuccess: () => {
            passwordForm.reset()
            fetchDevices()
        },
    })
}

onMounted(fetchDevices)
</script>
