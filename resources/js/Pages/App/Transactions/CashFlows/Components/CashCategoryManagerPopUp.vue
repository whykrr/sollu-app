<template>
    <div class="space-y-4">
        <!-- Tambah Kategori Baru -->
        <div class="border border-slate-200 rounded-xl p-3 bg-slate-50/70 space-y-2.5">
            <div class="text-xs font-bold uppercase tracking-wider text-slate-700">
                Tambah Kategori Kas Baru
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <DropdownField
                    id="cat_type"
                    v-model="form.type"
                    label="Tipe"
                    :options="typeOptions"
                    :error="form.errors.type"
                    size="sm"
                />
                <TextField
                    id="cat_name"
                    v-model="form.name"
                    label="Nama Kategori"
                    placeholder="Misal: Biaya Kemasan"
                    :error="form.errors.name"
                    size="sm"
                />
                <TextField
                    id="cat_code"
                    v-model="form.code"
                    label="Kode (Opsional)"
                    placeholder="PKG"
                    :error="form.errors.code"
                    size="sm"
                />
            </div>
            <div class="flex justify-end">
                <button
                    type="button"
                    class="btn btn-main btn-sm"
                    :disabled="form.processing || !form.name"
                    @click="createCategory"
                >
                    Tambah Kategori
                </button>
            </div>
        </div>

        <!-- Daftar Kategori -->
        <div class="space-y-2">
            <div
                v-for="cat in localCategories"
                :key="cat.id"
                class="flex items-center justify-between p-2.5 border border-slate-200 rounded-lg bg-white text-xs"
            >
                <div class="min-w-0">
                    <div class="flex items-center gap-2">
                        <span class="font-semibold text-slate-800">{{ cat.name }}</span>
                        <span
                            class="badge text-[10px]"
                            :class="cat.type === 'cash_in' ? 'badge-success' : 'badge-danger'"
                        >
                            {{ cat.type === 'cash_in' ? 'Kas Masuk' : 'Kas Keluar' }}
                        </span>
                        <span v-if="cat.is_system" class="badge badge-neutral text-[10px]">
                            Bawaan
                        </span>
                    </div>
                    <div v-if="cat.code" class="text-[11px] text-slate-400">
                        Kode: {{ cat.code }}
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <Switch
                        :model-value="cat.is_active"
                        size="sm"
                        @update:model-value="toggleActive(cat, $event)"
                    />
                    <button
                        v-if="!cat.is_system"
                        type="button"
                        class="text-slate-400 hover:text-danger p-1 cursor-pointer"
                        title="Hapus kategori"
                        @click="deleteCategory(cat)"
                    >
                        <FontAwesomeIcon :icon="faTrash" />
                    </button>
                </div>
            </div>
        </div>

        <Teleport to="#popUpFooter">
            <button type="button" class="btn btn-flat btn-sm" @click="popUpStore.close()">
                Tutup
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash } from '@fortawesome/free-solid-svg-icons'
import DropdownField from '@/Components/Form/DropdownField.vue'
import Switch from '@/Components/Form/Switch.vue'
import TextField from '@/Components/Form/TextField.vue'
import { useModalStore } from '@/store/notification.js'
import { usePopUpStore } from '@/store/popup.js'

const props = defineProps({
    initialCategories: {
        type: Array,
        default: null,
    },
})

const popUpStore = usePopUpStore()
const modalStore = useModalStore()

const localCategories = ref(props.initialCategories || [])
const typeOptions = [
    { value: 'cash_out', label: 'Kas Keluar' },
    { value: 'cash_in', label: 'Kas Masuk' },
]

const form = useForm({
    type: 'cash_out',
    name: '',
    code: '',
})

const loadCategories = async () => {
    const res = await axios.get(route('transactions.cash-flows.categories.index'))
    localCategories.value = res.data?.data || []
}

onMounted(() => {
    if (props.initialCategories === null) {
        loadCategories()
    }
})

const createCategory = async () => {
    form.post(route('transactions.cash-flows.categories.store'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: async () => {
            form.reset('name', 'code')
            await loadCategories()
        },
    })
}

const toggleActive = (cat, val) => {
    router.put(
        route('transactions.cash-flows.categories.update', cat.id),
        { is_active: val },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: loadCategories,
        }
    )
}

const deleteCategory = cat => {
    modalStore.open({
        type: 'danger',
        title: 'Hapus Kategori Kas?',
        message: `Kategori "${cat.name}" akan dihapus permanen.`,
        confirmText: 'Hapus',
        cancelText: 'Batal',
        onConfirm: () => {
            router.delete(route('transactions.cash-flows.categories.destroy', cat.id), {
                preserveScroll: true,
                preserveState: true,
                onSuccess: loadCategories,
            })
        },
    })
}
</script>
