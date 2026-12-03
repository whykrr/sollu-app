<template>
    <form
        class="h-full flex flex-col justify-between overflow-hidden"
        @submit.prevent="submitReset"
    >
        <!-- Top: Logo -->
        <div class="w-full max-w-md shrink-0">
            <img class="h-7 sm:h-9 object-contain" src="/img/logo-colored.png" alt="Logo" />
        </div>

        <!-- Middle: Form Content -->
        <div
            class="flex-1 min-h-0 flex flex-col justify-center py-1 sm:py-2 space-y-2 sm:space-y-3 overflow-y-auto no-scrollbar"
        >
            <div class="space-y-0.5">
                <div
                    class="text-xl sm:text-2xl lg:text-3xl font-bold text-neutral-900 leading-tight"
                >
                    Atur Ulang Kata Sandi
                </div>
                <div class="text-xs sm:text-sm text-gray-600">
                    <template v-if="hasValidToken">
                        Buat kata sandi baru yang kuat untuk mengamankan akun tokomu.
                    </template>
                    <template v-else>
                        Tautan atur ulang kata sandi tidak lengkap atau sudah tidak berlaku.
                    </template>
                </div>
            </div>

            <!-- Missing Token Fallback -->
            <div
                v-if="!hasValidToken"
                class="bg-rose-50 border border-rose-200 rounded-xl p-3.5 space-y-2 text-rose-800"
            >
                <div class="flex items-start gap-2.5">
                    <FontAwesomeIcon
                        :icon="faTriangleExclamation"
                        class="text-rose-600 mt-0.5 shrink-0"
                    />
                    <div class="text-xs sm:text-sm leading-relaxed">
                        Token atur ulang kata sandi tidak ditemukan pada tautan ini. Silakan ajukan
                        permintaan tautan baru melalui halaman Lupa Kata Sandi.
                    </div>
                </div>
            </div>

            <template v-else>
                <div
                    v-if="form.errors.token"
                    class="bg-rose-50 border border-rose-200 rounded-xl p-3 flex items-start gap-2.5 text-rose-800"
                >
                    <FontAwesomeIcon
                        :icon="faTriangleExclamation"
                        class="text-rose-600 mt-0.5 shrink-0"
                    />
                    <div class="text-xs sm:text-sm leading-relaxed">
                        {{ form.errors.token }}
                        <Link
                            :href="route('forgot')"
                            class="underline font-semibold ml-1 text-rose-900"
                        >
                            Kirim ulang tautan
                        </Link>
                    </div>
                </div>

                <div class="space-y-2">
                    <div>
                        <div
                            class="form-floating"
                            :class="{
                                'is-invalid': form.errors.email,
                            }"
                        >
                            <input
                                id="email"
                                v-model="form.email"
                                type="email"
                                placeholder="Email"
                                autocomplete="email"
                                :readonly="hasPrefilledEmail"
                                :class="
                                    hasPrefilledEmail
                                        ? 'bg-slate-50 text-slate-600 cursor-not-allowed'
                                        : 'bg-white'
                                "
                            />
                            <label for="email">Email</label>
                        </div>
                        <span class="form-feedback">{{ form.errors.email }}</span>
                    </div>

                    <div>
                        <div
                            class="form-floating"
                            :class="{
                                'is-invalid': form.errors.password,
                            }"
                        >
                            <input
                                id="password"
                                v-model="form.password"
                                :type="showPassword ? 'text' : 'password'"
                                placeholder="Kata Sandi Baru"
                                autocomplete="new-password"
                                class="bg-white pr-10"
                            />
                            <label for="password">Kata Sandi Baru</label>
                            <button
                                type="button"
                                class="absolute inset-y-0 right-0 pr-3 flex items-center text-slate-400 hover:text-slate-600 focus:outline-none"
                                :aria-label="
                                    showPassword ? 'Sembunyikan kata sandi' : 'Lihat kata sandi'
                                "
                                @click="showPassword = !showPassword"
                            >
                                <FontAwesomeIcon
                                    :icon="showPassword ? faEyeSlash : faEye"
                                    class="text-sm"
                                />
                            </button>
                        </div>
                        <span class="form-feedback">{{ form.errors.password }}</span>
                    </div>

                    <div>
                        <div
                            class="form-floating"
                            :class="{
                                'is-invalid': form.errors.password_confirmation,
                            }"
                        >
                            <input
                                id="password_confirmation"
                                v-model="form.password_confirmation"
                                :type="showPasswordConfirmation ? 'text' : 'password'"
                                placeholder="Konfirmasi Kata Sandi Baru"
                                autocomplete="new-password"
                                class="bg-white pr-10"
                            />
                            <label for="password_confirmation">Konfirmasi Kata Sandi Baru</label>
                            <button
                                type="button"
                                class="absolute inset-y-0 right-0 pr-3 flex items-center text-slate-400 hover:text-slate-600 focus:outline-none"
                                :aria-label="
                                    showPasswordConfirmation
                                        ? 'Sembunyikan konfirmasi kata sandi'
                                        : 'Lihat konfirmasi kata sandi'
                                "
                                @click="showPasswordConfirmation = !showPasswordConfirmation"
                            >
                                <FontAwesomeIcon
                                    :icon="showPasswordConfirmation ? faEyeSlash : faEye"
                                    class="text-sm"
                                />
                            </button>
                        </div>
                        <span class="form-feedback">{{ form.errors.password_confirmation }}</span>
                    </div>
                </div>
            </template>
        </div>

        <!-- Bottom: Actions & Back Link -->
        <div class="shrink-0 space-y-2 pt-2 safe-pb pb-14 sm:pb-0">
            <button
                v-if="hasValidToken"
                type="submit"
                class="btn btn-main w-full sm:w-auto px-10 py-2.5 sm:py-2.5 text-base sm:text-lg justify-center min-h-[44px]"
                :disabled="form.processing"
            >
                Simpan Kata Sandi Baru
            </button>
            <Link
                v-else
                :href="route('forgot')"
                class="btn btn-main w-full sm:w-auto px-10 py-2.5 sm:py-2.5 text-base sm:text-lg justify-center min-h-[44px] inline-flex items-center"
            >
                Minta Tautan Reset Baru
            </Link>

            <div class="text-xs sm:text-sm text-neutral-600">
                <Link
                    :href="route('login')"
                    class="underline text-blue-800 font-medium inline-flex items-center gap-1.5"
                >
                    <FontAwesomeIcon :icon="faArrowLeft" />
                    Kembali ke Login
                </Link>
            </div>
        </div>
    </form>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import AuthLayout from '@/Layout/AuthLayout.vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faArrowLeft,
    faEye,
    faEyeSlash,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons'

defineOptions({
    layout: AuthLayout,
})

const props = defineProps({
    token: {
        type: String,
        default: '',
    },
    email: {
        type: String,
        default: '',
    },
})

const showPassword = ref(false)
const showPasswordConfirmation = ref(false)

const hasValidToken = computed(() => Boolean(props.token && props.token.trim().length > 0))
const hasPrefilledEmail = computed(() => Boolean(props.email && props.email.trim().length > 0))

const form = useForm({
    token: props.token || '',
    email: props.email || '',
    password: '',
    password_confirmation: '',
})

const submitReset = () => {
    form.post(route('password.reset.attempt'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    })
}
</script>
