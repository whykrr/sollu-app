<template>
    <form class="h-full flex flex-col justify-between overflow-hidden" @submit.prevent="login">
        <!-- Top: Logo -->
        <div class="w-full max-w-md shrink-0">
            <img class="h-7 sm:h-9 object-contain" src="img/logo-colored.png" alt="Logo" />
        </div>

        <!-- Middle: Form Inputs -->
        <div
            class="flex-1 min-h-0 flex flex-col justify-center py-1 sm:py-2 space-y-2 sm:space-y-3 overflow-y-auto no-scrollbar"
        >
            <div class="space-y-0.5">
                <div
                    class="text-xl sm:text-2xl lg:text-3xl font-bold text-neutral-900 leading-tight"
                >
                    Halo, <br />Selamat Datang
                </div>
                <div class="text-xs sm:text-sm text-gray-600">
                    Login sekarang dan mulai kelola bisnismu dengan mudah.
                </div>
            </div>

            <div v-if="flashSuccess" class="alert alert-info py-1.5 px-3 mb-1">
                <div class="flex justify-between items-center">
                    <span class="text-xs sm:text-sm">{{ flashSuccess }}</span>
                </div>
            </div>

            <div
                v-if="flashFailed"
                class="rounded-lg border border-rose-200 bg-rose-50 text-rose-700 py-2 px-3 mb-1 text-xs sm:text-sm"
            >
                {{ flashFailed }}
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
                            type="text"
                            placeholder="Email"
                            class="bg-white"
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
                            type="password"
                            placeholder="Kata Sandi"
                            class="bg-white"
                        />
                        <label for="password">Kata Sandi</label>
                    </div>
                    <span class="form-feedback">{{ form.errors.password }}</span>
                </div>
            </div>

            <div class="flex justify-between items-center text-xs sm:text-sm pt-0.5">
                <div class="form-check items-center">
                    <input id="remember" v-model="form.remember" type="checkbox" name="remember" />
                    <label for="remember">Ingat Saya</label>
                </div>
                <div class="text-blue-800 underline">
                    <Link :href="route('forgot')"> Lupa kata sandi </Link>
                </div>
            </div>
        </div>

        <!-- Bottom: Action Buttons & Register Link -->
        <div class="shrink-0 space-y-2 pt-2 safe-pb pb-14 sm:pb-0">
            <button
                type="submit"
                class="btn btn-main w-full sm:w-auto px-10 py-2.5 sm:py-2.5 text-base sm:text-lg justify-center min-h-[44px]"
                :disabled="form.processing"
            >
                Login
            </button>
            <div class="text-xs sm:text-sm text-neutral-600">
                Belum punya akun ?
                <Link :href="route('register')" class="underline text-blue-800 font-medium">
                    Daftar sekarang
                </Link>
            </div>
        </div>
    </form>
</template>
<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3'
import AuthLayout from '@/Layout/AuthLayout.vue'
import { computed } from 'vue'

const page = usePage()
const flashSuccess = computed(() => page.props.app?.flash?.success)
const flashFailed = computed(() => page.props.app?.flash?.failed || page.props.app?.flash?.error)

defineOptions({
    layout: AuthLayout,
})

const form = useForm({
    email: null,
    password: null,
    remember: false,
})

const login = () => form.post(route('login.attempt'))
</script>
