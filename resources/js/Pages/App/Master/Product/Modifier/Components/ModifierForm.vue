<template>
    <div>
        <form @submit.prevent="submit">
            <div class="grid grid-cols-2 gap-2 mb-4">
                <TextField
                    v-model="form.name"
                    label="Nama Grup Modifier"
                    :error="form.errors.name"
                    required
                />
                <DropdownField
                    v-model="form.selection_type"
                    :options="[
                        { label: 'Pilih Satu (Single)', value: 'single' },
                        { label: 'Pilih Banyak (Multi)', value: 'multi' },
                    ]"
                    label="Tipe Pilihan"
                    :error="form.errors.selection_type"
                />
                <div class="flex items-center gap-2 mt-6">
                    <Switch
                        id="is_required"
                        v-model="form.is_required"
                        size="sm"
                        labeling="Wajib Dipilih"
                    />
                </div>
                <NumberField
                    v-if="form.selection_type === 'multi'"
                    v-model="form.max_select"
                    label="Maksimal Pilih (Opsional)"
                    :error="form.errors.max_select"
                />
            </div>

            <hr class="my-4" />
            <div class="flex justify-between items-center mb-3">
                <h3 class="text-sm font-bold text-slate-800">Opsi Item</h3>
                <button
                    type="button"
                    class="btn btn-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="addOption"
                >
                    <FontAwesomeIcon :icon="faPlus" />
                    <span>Tambah Opsi</span>
                </button>
            </div>

            <div
                v-if="isLoadingOptions"
                class="py-8 flex flex-col items-center justify-center gap-2 text-neutral-400"
            >
                <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-2xl text-main" />
                <span class="text-xs">Memuat opsi modifier...</span>
            </div>

            <div
                v-else-if="form.options.length === 0"
                class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50 mb-4"
            >
                Belum ada opsi modifier ditambahkan.
            </div>

            <div
                v-else
                class="border border-slate-200 rounded-lg overflow-x-auto max-h-96 overflow-y-auto floating-scroll mb-3"
            >
                <table class="w-full text-xs text-left min-w-[600px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap sticky top-0 z-10"
                    >
                        <tr>
                            <th class="px-2.5 py-2 w-10 text-center">#</th>
                            <th class="px-2.5 py-2 min-w-[220px]">
                                Nama Opsi <span class="text-danger">*</span>
                            </th>
                            <th class="px-2.5 py-2 min-w-[165px]">Harga Tambahan (Rp)</th>
                            <th class="px-2.5 py-2 w-24 text-center">Default</th>
                            <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr
                            v-for="(opt, index) in form.options"
                            :key="index"
                            class="align-top whitespace-nowrap hover:bg-slate-50/60"
                        >
                            <td class="px-2.5 py-2.5 text-center font-semibold text-slate-400">
                                {{ index + 1 }}
                            </td>
                            <td class="px-2 py-2">
                                <TextField
                                    :id="'opt_name_' + index"
                                    v-model="opt.name"
                                    size="sm"
                                    placeholder="Nama Opsi"
                                    :error="form.errors[`options.${index}.name`]"
                                    required
                                />
                            </td>
                            <td class="px-2 py-2">
                                <NumberField
                                    :id="'opt_price_' + index"
                                    v-model="opt.additional_price"
                                    size="sm"
                                    placeholder="0"
                                    :error="form.errors[`options.${index}.additional_price`]"
                                />
                            </td>
                            <td class="px-2 py-2.5 text-center">
                                <div class="inline-flex items-center justify-center">
                                    <Switch
                                        :id="'default_opt_' + index"
                                        v-model="opt.is_default"
                                        size="sm"
                                    />
                                </div>
                            </td>
                            <td class="px-2 py-2 text-center">
                                <button
                                    type="button"
                                    class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                    title="Hapus opsi"
                                    @click="removeOption(index)"
                                >
                                    <FontAwesomeIcon :icon="faTrash" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="form.errors.options" class="text-danger text-xs mb-3">
                {{ form.errors.options }}
            </div>
        </form>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <div class="flex justify-end gap-2 w-full">
                <button type="button" class="btn btn-flat cursor-pointer" @click="handleCancel">
                    Batal
                </button>
                <button
                    type="button"
                    :disabled="form.processing || isLoadingOptions || !form.isDirty"
                    class="btn btn-main cursor-pointer"
                    @click="submit"
                >
                    Simpan
                </button>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faSpinner, faPlus, faTrash } from '@fortawesome/free-solid-svg-icons'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'

import TextField from '@/Components/Form/TextField.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import Switch from '@/Components/Form/Switch.vue'

const props = defineProps({
    modifier: Object,
})

const isMounted = ref(false)
const isLoadingOptions = ref(false)

const isEdit = ref(false)
const editingId = ref(null)

const form = useForm({
    name: '',
    selection_type: 'single',
    max_select: null,
    is_required: 0,
    options: [{ name: '', additional_price: 0, is_default: 0 }],
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

onMounted(async () => {
    isMounted.value = true
    if (props.modifier) {
        isEdit.value = true
        editingId.value = props.modifier.id
        form.name = props.modifier.name
        form.selection_type = props.modifier.selection_type
        form.max_select = props.modifier.max_select
        form.is_required = props.modifier.is_required ? 1 : 0

        if (props.modifier.options && props.modifier.options.length > 0) {
            form.options = props.modifier.options.map(o => ({
                name: o.name,
                additional_price: o.additional_price,
                is_default: o.is_default ? 1 : 0,
            }))
        } else {
            isLoadingOptions.value = true
            try {
                const response = await axios.get(route('master.modifiers.show', props.modifier.id))
                const loadedOptions = response.data?.options || []
                if (loadedOptions.length > 0) {
                    form.options = loadedOptions.map(o => ({
                        name: o.name,
                        additional_price: o.additional_price,
                        is_default: o.is_default ? 1 : 0,
                    }))
                }
            } catch (error) {
                console.error('Gagal memuat opsi modifier:', error)
            } finally {
                isLoadingOptions.value = false
            }
        }
    }
    form.defaults()
})

const addOption = () => {
    form.options.push({ name: '', additional_price: 0, is_default: 0 })
}

const removeOption = index => {
    form.options.splice(index, 1)
}

const submit = () => {
    if (isEdit.value) {
        form.put(route('master.modifiers.update', editingId.value), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => forceClose(),
        })
    } else {
        form.post(route('master.modifiers.store'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => forceClose(),
        })
    }
}
</script>
