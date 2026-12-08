<template>
    <div class="space-y-3">
        <!-- Form Tambah / Edit Template -->
        <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3 space-y-2">
            <div class="flex items-center justify-between">
                <h4 class="text-xs font-bold text-slate-800">
                    {{ editingId ? 'Edit Template Rasio' : 'Tambah Template Rasio Baru' }}
                </h4>
                <button
                    v-if="editingId"
                    type="button"
                    class="text-xs text-slate-500 hover:text-slate-700 cursor-pointer"
                    @click="resetForm"
                >
                    Batal Edit
                </button>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <AsyncSelectField
                    id="tpl_source"
                    v-model="tplForm.source_inventory_item_id"
                    :selected-label="selectedSourceMeta?.name || ''"
                    label="Barang Sumber"
                    size="sm"
                    placeholder="Pilih barang sumber (mis. Aqua Dus)..."
                    search-placeholder="Cari nama, kode, atau barcode..."
                    :api-url="route('inventory.conversions.search-items')"
                    :api-params="{ role: 'all' }"
                    :limit="15"
                    :min-dropdown-width="320"
                    option-value="id"
                    option-label="name"
                    :clearable="false"
                    required
                    @select="onSourceSelected"
                >
                    <template #option="{ item }">
                        <div class="space-y-0.5">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-medium text-slate-800 truncate">
                                    {{ item.name }}
                                </span>
                                <span
                                    class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 shrink-0"
                                >
                                    {{ item.uom || 'Pcs' }}
                                </span>
                            </div>
                            <div class="text-[10px] text-slate-400 truncate">
                                <span>Kode: {{ getItemCode(item) }}</span>
                                <span v-if="item.barcode"> • Barcode: {{ item.barcode }}</span>
                            </div>
                        </div>
                    </template>
                </AsyncSelectField>

                <AsyncSelectField
                    id="tpl_target"
                    v-model="tplForm.target_inventory_item_id"
                    :selected-label="selectedTargetMeta?.name || ''"
                    label="Barang Tujuan"
                    size="sm"
                    placeholder="Pilih barang tujuan (mis. Aqua 600ml Pcs)..."
                    search-placeholder="Cari nama, kode, atau barcode..."
                    :api-url="route('inventory.conversions.search-items')"
                    :api-params="{
                        role: 'all',
                        exclude_id: tplForm.source_inventory_item_id || '',
                    }"
                    :limit="15"
                    :min-dropdown-width="320"
                    option-value="id"
                    option-label="name"
                    :clearable="false"
                    required
                    @select="onTargetSelected"
                >
                    <template #option="{ item }">
                        <div class="space-y-0.5">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-medium text-slate-800 truncate">
                                    {{ item.name }}
                                </span>
                                <span
                                    class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 shrink-0"
                                >
                                    {{ item.uom || 'Pcs' }}
                                </span>
                            </div>
                            <div class="text-[10px] text-slate-400 truncate">
                                <span>Kode: {{ getItemCode(item) }}</span>
                                <span v-if="item.barcode"> • Barcode: {{ item.barcode }}</span>
                            </div>
                        </div>
                    </template>
                </AsyncSelectField>

                <NumberField
                    id="tpl_source_qty"
                    v-model="tplForm.source_qty"
                    label="Qty Sumber"
                    size="sm"
                    :min="0.0001"
                    required
                />

                <NumberField
                    id="tpl_target_qty"
                    v-model="tplForm.target_qty"
                    label="Qty Hasil"
                    size="sm"
                    :min="0.0001"
                    required
                />
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                <div class="flex items-center gap-4 text-xs text-slate-700">
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <Switch v-model="tplForm.is_bidirectional" size="sm" />
                        <span>Bisa Dibalik (Bidirectional)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <Switch v-model="tplForm.is_active" size="sm" />
                        <span>Aktif</span>
                    </label>
                </div>

                <button
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    :disabled="isSaving"
                    @click="saveTemplate"
                >
                    <FontAwesomeIcon v-if="isSaving" :icon="faSpinner" class="animate-spin" />
                    <FontAwesomeIcon v-else :icon="faSave" />
                    <span>{{ editingId ? 'Simpan Perubahan' : 'Simpan Template' }}</span>
                </button>
            </div>
        </div>

        <!-- Pencarian Template Server-Side -->
        <div class="flex items-center justify-between gap-2">
            <div class="w-full sm:max-w-xs">
                <TextField
                    id="tpl_list_search"
                    v-model="searchQuery"
                    size="sm"
                    placeholder="Cari template, nama barang, kode, atau barcode..."
                />
            </div>
        </div>

        <!-- Tabel Daftar Template (Single-Line Horizontally-Scrollable Table) -->
        <div
            v-if="templates.length === 0 && !isLoading"
            class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
        >
            {{
                searchQuery
                    ? 'Template rasio yang kamu cari tidak ditemukan.'
                    : 'Belum ada template rasio konversi. Tambahkan preset di atas agar staf gudang tidak perlu menghitung rasio manual.'
            }}
        </div>

        <DrawerTableContainer v-else aria-label="Daftar template rasio konversi">
            <table class="w-full text-xs text-left min-w-[680px] border-collapse">
                <thead
                    class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                >
                    <tr>
                        <th class="px-2.5 py-2 min-w-[200px]">Barang Sumber</th>
                        <th class="px-2.5 py-2 min-w-[110px] text-center">Rasio</th>
                        <th class="px-2.5 py-2 min-w-[200px]">Barang Tujuan</th>
                        <th class="px-2.5 py-2 w-24 text-center">Status</th>
                        <th class="px-2.5 py-2 w-24 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    <tr
                        v-for="tpl in templates"
                        :key="tpl.id"
                        class="align-top whitespace-nowrap hover:bg-slate-50/60"
                    >
                        <td class="px-2.5 py-2">
                            <div
                                class="font-semibold text-slate-800 max-w-[200px] truncate"
                                :title="tpl.source_inventory_item?.name"
                            >
                                {{ tpl.source_inventory_item?.name || '-' }}
                            </div>
                            <div class="text-[11px] text-slate-400">
                                Kode: {{ getItemCode(tpl.source_inventory_item) }} •
                                {{ tpl.source_inventory_item?.uom?.code || 'Pcs' }}
                            </div>
                        </td>
                        <td class="px-2.5 py-2.5 text-center font-semibold text-slate-700">
                            {{ tpl.source_qty }}
                            {{ tpl.is_bidirectional ? '⇄' : '→' }}
                            {{ tpl.target_qty }}
                        </td>
                        <td class="px-2.5 py-2">
                            <div
                                class="font-semibold text-slate-800 max-w-[200px] truncate"
                                :title="tpl.target_inventory_item?.name"
                            >
                                {{ tpl.target_inventory_item?.name || '-' }}
                            </div>
                            <div class="text-[11px] text-slate-400">
                                Kode: {{ getItemCode(tpl.target_inventory_item) }} •
                                {{ tpl.target_inventory_item?.uom?.code || 'Pcs' }}
                            </div>
                        </td>
                        <td class="px-2.5 py-2.5 text-center">
                            <span
                                class="badge text-[11px]"
                                :class="tpl.is_active ? 'badge-success' : 'badge-gray'"
                            >
                                {{ tpl.is_active ? 'Aktif' : 'Nonaktif' }}
                            </span>
                        </td>
                        <td class="px-2 py-2 text-center">
                            <div class="inline-flex items-center gap-1">
                                <button
                                    type="button"
                                    class="btn btn-flat btn-sm h-[30px] text-slate-500 hover:text-main cursor-pointer"
                                    title="Edit Template"
                                    @click="startEdit(tpl)"
                                >
                                    <FontAwesomeIcon :icon="faPencil" />
                                </button>
                                <button
                                    type="button"
                                    class="btn btn-flat btn-sm h-[30px] text-slate-500 hover:text-danger cursor-pointer"
                                    title="Hapus Template"
                                    @click="confirmDelete(tpl)"
                                >
                                    <FontAwesomeIcon :icon="faTrash" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </DrawerTableContainer>
    </div>
</template>

<script setup>
import { ref, reactive, watch, onMounted } from 'vue'
import axios from 'axios'
import { debounce } from 'lodash'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPencil, faSave, faSpinner, faTrash } from '@fortawesome/free-solid-svg-icons'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import TextField from '@/Components/Form/TextField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { useModalStore } from '@/store/notification'
import { useToastStore } from '@/store/toast'

const modalStore = useModalStore()
const toastStore = useToastStore()

const isLoading = ref(false)
const isSaving = ref(false)
const editingId = ref(null)
const templates = ref([])
const searchQuery = ref('')
const selectedSourceMeta = ref(null)
const selectedTargetMeta = ref(null)

const tplForm = reactive({
    source_inventory_item_id: '',
    target_inventory_item_id: '',
    source_qty: 1,
    target_qty: 1,
    is_bidirectional: false,
    is_active: true,
})

const getItemCode = item =>
    item?.code || item?.sku || item?.product_item?.sku || item?.product_item?.product?.code || '-'

const onSourceSelected = item => {
    selectedSourceMeta.value = item
    if (tplForm.target_inventory_item_id === item?.id) {
        tplForm.target_inventory_item_id = ''
        selectedTargetMeta.value = null
    }
}

const onTargetSelected = item => {
    selectedTargetMeta.value = item
}

const resetForm = () => {
    editingId.value = null
    tplForm.source_inventory_item_id = ''
    tplForm.target_inventory_item_id = ''
    tplForm.source_qty = 1
    tplForm.target_qty = 1
    tplForm.is_bidirectional = false
    tplForm.is_active = true
    selectedSourceMeta.value = null
    selectedTargetMeta.value = null
}

const startEdit = tpl => {
    editingId.value = tpl.id
    tplForm.source_inventory_item_id = tpl.source_inventory_item_id
    tplForm.target_inventory_item_id = tpl.target_inventory_item_id
    tplForm.source_qty = Number(tpl.source_qty)
    tplForm.target_qty = Number(tpl.target_qty)
    tplForm.is_bidirectional = Boolean(tpl.is_bidirectional)
    tplForm.is_active = Boolean(tpl.is_active)
    selectedSourceMeta.value = tpl.source_inventory_item || null
    selectedTargetMeta.value = tpl.target_inventory_item || null
}

const fetchTemplates = async () => {
    isLoading.value = true
    try {
        const res = await axios.get(route('inventory.conversions.templates.index'), {
            params: {
                search: searchQuery.value.trim() || undefined,
                limit: 50,
            },
        })
        templates.value = res.data?.data || []
    } finally {
        isLoading.value = false
    }
}

watch(
    searchQuery,
    debounce(() => {
        fetchTemplates()
    }, 300)
)

const saveTemplate = async () => {
    if (!tplForm.source_inventory_item_id || !tplForm.target_inventory_item_id) {
        toastStore.error('Pilih barang sumber dan barang tujuan terlebih dahulu ya.')
        return
    }

    isSaving.value = true
    try {
        if (editingId.value) {
            await axios.put(route('inventory.conversions.templates.update', editingId.value), {
                ...tplForm,
            })
            toastStore.success('Template rasio konversi berhasil diperbarui!')
        } else {
            await axios.post(route('inventory.conversions.templates.store'), { ...tplForm })
            toastStore.success('Template rasio konversi berhasil ditambahkan!')
        }
        resetForm()
        await fetchTemplates()
    } catch (e) {
        toastStore.error(e.response?.data?.message || 'Gagal menyimpan template rasio.')
    } finally {
        isSaving.value = false
    }
}

const confirmDelete = tpl => {
    modalStore.confirm({
        title: 'Hapus Template Rasio Ini?',
        message: 'Dokumen konversi yang sudah dibuat sebelumnya tidak akan terpengaruh.',
        type: 'danger',
        confirmText: 'Hapus',
        cancelText: 'Batal',
        onConfirm: async () => {
            await axios.delete(route('inventory.conversions.templates.destroy', tpl.id))
            toastStore.success('Template rasio konversi berhasil dihapus.')
            await fetchTemplates()
        },
    })
}

onMounted(fetchTemplates)
</script>
