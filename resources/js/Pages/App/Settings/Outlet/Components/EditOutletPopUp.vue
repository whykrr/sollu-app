<template>
    <form class="space-y-2" @submit.prevent="submitForm">
        <TextField
            id="name"
            v-model="form.name"
            label="Nama Outlet"
            placeholder="Contoh: Outlet Pusat / Cabang Sudirman"
            :feedback="form.errors.name"
            required
        />

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <TextField
                id="phone"
                v-model="form.phone"
                label="Nomor Telepon"
                placeholder="08123456789"
                :feedback="form.errors.phone"
            />
            <EmailField
                id="email"
                v-model="form.email"
                label="Email Outlet"
                placeholder="outlet@tokomu.com"
                :feedback="form.errors.email"
            />
        </div>

        <TextareaField
            id="address"
            v-model="form.address"
            label="Alamat Lengkap"
            placeholder="Masukkan alamat lengkap outlet..."
            rows="3"
            :feedback="form.errors.address"
        />

        <div class="pt-2 space-y-2">
            <div>
                <label class="label">Logo Outlet (Opsional)</label>
                <p class="text-[11px] text-slate-500">
                    Jika diunggah, logo ini akan menimpa Logo Usaha pada struk kasir outlet ini.
                </p>
            </div>
            <LogoCropper
                :url="logoPreviewUrl"
                stencil="rectangle"
                empty-title="Unggah Logo Outlet"
                preview-size-class="size-28"
                @action="handleLogoAction"
            />
            <div v-if="form.errors.logo" class="text-danger text-xs">
                {{ form.errors.logo }}
            </div>
        </div>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <div class="flex justify-end gap-2 w-full">
                <button
                    type="button"
                    class="btn btn-secondary px-4 py-2 rounded-lg text-sm cursor-pointer"
                    @click="handleCancel"
                >
                    Batal
                </button>
                <button
                    type="button"
                    class="btn btn-main px-5 py-2 rounded-lg text-sm font-medium cursor-pointer"
                    :disabled="form.processing || !form.isDirty"
                    @click="submitForm"
                >
                    Simpan Perubahan
                </button>
            </div>
        </Teleport>
    </form>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import TextField from '@/Components/Form/TextField.vue'
import EmailField from '@/Components/Form/EmailField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import LogoCropper from '@/Pages/App/Settings/Business/Components/LogoCropper.vue'

const props = defineProps({
    outlet: {
        type: Object,
        default: null,
    },
})

const isMounted = ref(false)

const form = useForm({
    name: '',
    phone: '',
    email: '',
    address: '',
    logo: null,
    remove_logo: false,
})

const logoPreviewUrl = computed(() => {
    if (form.remove_logo) return null
    return props.outlet?.logo_url || null
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

watch(
    () => props.outlet,
    outlet => {
        if (outlet) {
            form.name = outlet.name || ''
            form.phone = outlet.phone || ''
            form.email = outlet.email || ''
            form.address = outlet.address || ''
            form.logo = null
            form.remove_logo = false
        }
        form.defaults()
    },
    { immediate: true }
)

const handleLogoAction = file => {
    if (file) {
        form.logo = file
        form.remove_logo = false
    } else {
        form.logo = null
        form.remove_logo = Boolean(props.outlet?.logo_url)
    }
}

const submitForm = () => {
    if (!props.outlet) return

    form.transform(data => ({
        ...data,
        _method: 'put',
    })).post(route('settings.outlets.update', { outlet: props.outlet.id }), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            forceClose()
        },
    })
}

onMounted(() => {
    isMounted.value = true
})
</script>
