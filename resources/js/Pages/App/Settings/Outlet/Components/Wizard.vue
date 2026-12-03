<template>
    <form class="flex flex-col h-full space-y-3" @submit.prevent="submitForm">
        <div
            class="bg-blue-50 text-blue-800 p-3 rounded-xl text-xs flex gap-2.5 items-start border border-blue-100"
        >
            <FontAwesomeIcon :icon="faInfoCircle" class="mt-0.5 text-blue-600 shrink-0" />
            <p class="leading-relaxed">
                Lengkapi data cabang outlet baru di bawah ini. Outlet baru akan dibuat dan langsung
                aktif setelah proses checkout serta pembayaran prorate selesai diverifikasi.
            </p>
        </div>

        <div class="space-y-2.5">
            <TextField
                id="name"
                v-model="formOutlet.name"
                label="Nama Outlet"
                placeholder="Contoh: Cabang Sudirman / Outlet Pusat"
                :feedback="formOutlet.errors.name"
                required
            />

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <TextField
                    id="phone"
                    v-model="formOutlet.phone"
                    label="Nomor Telepon"
                    placeholder="Contoh: 081234567890"
                    :feedback="formOutlet.errors.phone"
                />
                <EmailField
                    id="email"
                    v-model="formOutlet.email"
                    label="Email Outlet"
                    placeholder="cabang@tokomu.com"
                    :feedback="formOutlet.errors.email"
                />
            </div>

            <TextareaField
                id="address"
                v-model="formOutlet.address"
                placeholder="Masukkan alamat lengkap outlet..."
                :feedback="formOutlet.errors.address"
                label="Alamat Lengkap"
                rows="3"
            />
        </div>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <div class="flex justify-between w-full gap-2">
                <button
                    type="button"
                    class="btn btn-secondary px-4 py-2 rounded-lg text-sm cursor-pointer"
                    @click="handleCancel"
                >
                    Batal
                </button>

                <button
                    type="submit"
                    class="btn btn-main px-5 py-2 rounded-lg text-sm font-medium inline-flex items-center gap-1.5 cursor-pointer"
                    :disabled="formOutlet.processing || !isSubmitAllowed"
                    @click="submitForm"
                >
                    <span>Lanjut ke Checkout</span>
                    <FontAwesomeIcon :icon="faArrowRight" class="text-xs" />
                </button>
            </div>
        </Teleport>
    </form>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faArrowRight, faInfoCircle } from '@fortawesome/free-solid-svg-icons'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'

import TextField from '@/Components/Form/TextField.vue'
import EmailField from '@/Components/Form/EmailField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'

const props = defineProps({
    draftOutlet: {
        type: Object,
        default: null,
    },
})

const isMounted = ref(false)
const isReady = ref(false)

const formOutlet = useForm({
    name: '',
    phone: '',
    email: '',
    address: '',
    timezone: 'Asia/Jakarta',
    currency_code: 'IDR',
})

const { handleCancel, forceClose } = useFormDirtyGuard(formOutlet, isReady)

watch(
    () => props.draftOutlet,
    draft => {
        if (draft) {
            formOutlet.name = draft.name || ''
            formOutlet.phone = draft.phone || ''
            formOutlet.email = draft.email || ''
            formOutlet.address = draft.address || ''
            formOutlet.timezone = draft.timezone || 'Asia/Jakarta'
            formOutlet.currency_code = draft.currency_code || 'IDR'
        }
        formOutlet.defaults()
        isReady.value = true
    },
    { immediate: true }
)

const isSubmitAllowed = computed(() => {
    if (props.draftOutlet && formOutlet.name.trim() !== '') {
        return true
    }

    return formOutlet.isDirty && formOutlet.name.trim() !== ''
})

const submitForm = () => {
    if (!formOutlet.name.trim()) {
        formOutlet.setError('name', 'Nama outlet wajib diisi.')
        return
    }

    formOutlet.clearErrors()
    formOutlet.post(route('settings.outlets.checkout.prepare'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            forceClose()
        },
    })
}

onMounted(() => {
    isMounted.value = true
})
</script>
