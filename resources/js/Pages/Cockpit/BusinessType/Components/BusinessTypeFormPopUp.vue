<template>
    <div>
        <form class="space-y-2" @submit.prevent="submit">
            <!-- Informasi Dasar Jenis Bisnis -->
            <div class="bg-white border border-slate-200 rounded-lg p-3 space-y-2">
                <h4
                    class="text-sm font-bold text-slate-800 border-b border-slate-100 pb-1.5 flex items-center justify-between"
                >
                    <span>Informasi Jenis Bisnis</span>
                    <span
                        v-if="isEdit"
                        class="text-xs font-mono font-semibold px-2 py-0.5 bg-slate-100 rounded text-slate-600"
                    >
                        {{ currentCode }}
                    </span>
                </h4>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <TextField
                        v-model="form.name"
                        label="Nama Jenis Bisnis"
                        placeholder="cth. Minimarket / Coffee Shop"
                        :feedback="form.errors.name"
                        @input="handleNameInput"
                    />

                    <TextField
                        v-model="form.code"
                        label="Kode Jenis Bisnis (Unik)"
                        placeholder="cth. minimarket"
                        :feedback="form.errors.code"
                    />
                </div>

                <NumberField
                    v-model="form.sort_order"
                    label="Urutan Prioritas Tampilan"
                    placeholder="cth. 1"
                    :feedback="form.errors.sort_order"
                />

                <!-- Toggle Switch Visibilitas Registrasi -->
                <div
                    class="flex items-center justify-between p-2.5 bg-slate-50 rounded-lg border border-slate-200"
                >
                    <div>
                        <div class="text-xs font-semibold text-slate-800">
                            Tampilkan di Pendaftaran Merchant
                        </div>
                        <div class="text-[11px] text-slate-500">
                            Jika aktif, calon merchant dapat memilih opsi jenis bisnis ini saat
                            registrasi awal
                        </div>
                    </div>
                    <Switch v-model="form.is_visible" />
                </div>
            </div>

            <Teleport v-if="isMounted" to="#popUpFooter">
                <div class="flex justify-end gap-2 w-full">
                    <button
                        type="button"
                        class="btn btn-outline-slate-400"
                        :disabled="form.processing"
                        @click="close"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        class="btn btn-main"
                        :disabled="form.processing || !form.isDirty"
                        @click="submit"
                    >
                        {{
                            form.processing
                                ? 'Menyimpan...'
                                : isEdit
                                  ? 'Simpan Perubahan'
                                  : 'Buat Jenis Bisnis'
                        }}
                    </button>
                </div>
            </Teleport>
        </form>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import TextField from '@/Components/Form/TextField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import Switch from '@/Components/Form/Switch.vue'
import { usePopUpStore } from '@/store/popup'

const props = defineProps({
    businessTypeId: {
        type: Number,
        default: null,
    },
    initialData: {
        type: Object,
        default: null,
    },
})

const popUpStore = usePopUpStore()
const isMounted = ref(false)
const isEdit = computed(() => Boolean(props.businessTypeId))
const currentCode = ref(props.initialData?.code || '')

const form = useForm({
    code: props.initialData?.code || '',
    name: props.initialData?.name || '',
    sort_order: props.initialData ? Number(props.initialData.sort_order) || 0 : 1,
    is_visible: props.initialData ? Boolean(props.initialData.is_visible) : true,
})

const handleNameInput = () => {
    if (!isEdit.value && !form.code) {
        form.code = (form.name || '')
            .toLowerCase()
            .trim()
            .replace(/[^a-z0-9]+/g, '_')
            .replace(/^_+|_+$/g, '')
    }
}

onMounted(() => {
    isMounted.value = true
    form.defaults()
})

const close = () => {
    popUpStore.close()
}

const submit = () => {
    if (isEdit.value) {
        form.put(route('cockpit.business-types.update', props.businessTypeId), {
            preserveScroll: true,
            onSuccess: () => {
                popUpStore.close()
            },
        })
    } else {
        form.post(route('cockpit.business-types.store'), {
            preserveScroll: true,
            onSuccess: () => {
                popUpStore.close()
            },
        })
    }
}
</script>
