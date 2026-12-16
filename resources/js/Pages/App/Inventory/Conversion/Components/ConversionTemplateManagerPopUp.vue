<template>
    <div class="space-y-3">
        <!-- Form Tambah / Edit Template -->
        <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3 space-y-2.5">
            <div class="flex items-center justify-between gap-2">
                <h4 class="text-xs font-bold text-slate-800">
                    {{ editingId ? 'Edit Template Konversi' : 'Tambah Template Konversi Baru' }}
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

            <!-- Tipe Template -->
            <div class="grid grid-cols-3 gap-1.5">
                <button
                    v-for="opt in typeOptions"
                    :key="opt.value"
                    type="button"
                    class="px-2.5 py-1.5 rounded-lg border text-xs font-semibold text-center transition-colors cursor-pointer"
                    :class="
                        tplForm.template_type === opt.value
                            ? 'border-main bg-main/10 text-main'
                            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                    "
                    @click="switchTemplateType(opt.value)"
                >
                    {{ opt.label }}
                </button>
            </div>

            <TextField
                id="tpl_name"
                v-model="tplForm.name"
                label="Nama Preset / Template"
                size="sm"
                :placeholder="
                    tplForm.template_type === 'one_to_one'
                        ? 'Opsional (mis. Dus ke Pcs)'
                        : 'Contoh: Paket Hampers / Pecah Beras 25Kg'
                "
            />

            <!-- Mode 1-ke-1 -->
            <div
                v-if="tplForm.template_type === 'one_to_one'"
                class="grid grid-cols-1 md:grid-cols-2 gap-2"
            >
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

            <!-- Mode Banyak-ke-1 & 1-ke-Banyak -->
            <div v-else class="space-y-2.5">
                <div
                    v-if="tplForm.template_type === 'one_to_many'"
                    class="flex flex-wrap items-center gap-2 text-xs"
                >
                    <span class="font-semibold text-slate-700">Metode Alokasi HPP:</span>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer">
                        <input
                            v-model="tplForm.allocation_method"
                            type="radio"
                            value="conversion_factor"
                            class="accent-main"
                        />
                        <span>Faktor Rasio (1 : X)</span>
                    </label>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer">
                        <input
                            v-model="tplForm.allocation_method"
                            type="radio"
                            value="sales_value"
                            class="accent-main"
                        />
                        <span>Rasio Nilai Jual (PSAK 14)</span>
                    </label>
                </div>

                <!-- Daftar Sumber -->
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold text-slate-700">
                            Barang Sumber
                            {{ tplForm.template_type === 'many_to_one' ? '(Min. 2)' : '(1 SKU)' }}
                        </span>
                        <button
                            v-if="tplForm.template_type === 'many_to_one'"
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[26px] text-[11px] inline-flex items-center gap-1 cursor-pointer"
                            @click="addTemplateLine('sources')"
                        >
                            <FontAwesomeIcon :icon="faPlus" />
                            <span>Tambah Sumber</span>
                        </button>
                    </div>

                    <div
                        v-for="(line, idx) in tplForm.sources"
                        :key="line._key"
                        class="grid grid-cols-12 gap-1.5 items-end bg-white p-2 rounded border border-slate-200"
                    >
                        <div class="col-span-7">
                            <AsyncSelectField
                                :id="'tpl_src_' + line._key"
                                v-model="line.inventory_item_id"
                                :selected-label="line._meta?.name || ''"
                                size="sm"
                                placeholder="Pilih barang sumber..."
                                search-placeholder="Cari nama, kode, barcode..."
                                :api-url="route('inventory.conversions.search-items')"
                                :api-params="{ role: 'all' }"
                                :limit="15"
                                :min-dropdown-width="300"
                                option-value="id"
                                option-label="name"
                                :clearable="false"
                                @select="item => (line._meta = item)"
                            />
                        </div>
                        <div :class="tplForm.template_type === 'many_to_one' ? 'col-span-4' : 'col-span-5'">
                            <NumberField
                                :id="'tpl_src_qty_' + line._key"
                                v-model="line.qty"
                                size="sm"
                                :min="0.0001"
                                placeholder="Qty"
                            />
                        </div>
                        <div
                            v-if="tplForm.template_type === 'many_to_one'"
                            class="col-span-1 text-right"
                        >
                            <button
                                type="button"
                                class="btn btn-flat btn-sm h-[30px] text-slate-400 hover:text-danger cursor-pointer"
                                :disabled="tplForm.sources.length <= 2"
                                @click="tplForm.sources.splice(idx, 1)"
                            >
                                <FontAwesomeIcon :icon="faTrash" />
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Daftar Tujuan -->
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold text-slate-700">
                            Barang Tujuan
                            {{ tplForm.template_type === 'one_to_many' ? '(Min. 2)' : '(1 SKU)' }}
                        </span>
                        <button
                            v-if="tplForm.template_type === 'one_to_many'"
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[26px] text-[11px] inline-flex items-center gap-1 cursor-pointer"
                            @click="addTemplateLine('targets')"
                        >
                            <FontAwesomeIcon :icon="faPlus" />
                            <span>Tambah Tujuan</span>
                        </button>
                    </div>

                    <div
                        v-for="(line, idx) in tplForm.targets"
                        :key="line._key"
                        class="grid grid-cols-12 gap-1.5 items-end bg-white p-2 rounded border border-slate-200"
                    >
                        <div
                            :class="
                                tplForm.template_type === 'one_to_many' &&
                                tplForm.allocation_method === 'conversion_factor'
                                    ? 'col-span-5'
                                    : tplForm.template_type === 'one_to_many'
                                      ? 'col-span-7'
                                      : 'col-span-8'
                            "
                        >
                            <AsyncSelectField
                                :id="'tpl_tgt_' + line._key"
                                v-model="line.inventory_item_id"
                                :selected-label="line._meta?.name || ''"
                                size="sm"
                                placeholder="Pilih barang tujuan..."
                                search-placeholder="Cari nama, kode, barcode..."
                                :api-url="route('inventory.conversions.search-items')"
                                :api-params="{ role: 'all' }"
                                :limit="15"
                                :min-dropdown-width="300"
                                option-value="id"
                                option-label="name"
                                :clearable="false"
                                @select="item => (line._meta = item)"
                            />
                        </div>
                        <div
                            v-if="
                                tplForm.template_type === 'one_to_many' &&
                                tplForm.allocation_method === 'conversion_factor'
                            "
                            class="col-span-3"
                        >
                            <NumberField
                                :id="'tpl_tgt_factor_' + line._key"
                                v-model="line.conversion_factor"
                                size="sm"
                                :min="0.0001"
                                placeholder="Faktor 1:X"
                            />
                        </div>
                        <div
                            :class="
                                tplForm.template_type === 'one_to_many' &&
                                tplForm.allocation_method === 'conversion_factor'
                                    ? 'col-span-3'
                                    : 'col-span-4'
                            "
                        >
                            <NumberField
                                :id="'tpl_tgt_qty_' + line._key"
                                v-model="line.qty"
                                size="sm"
                                :min="0.0001"
                                placeholder="Qty"
                            />
                        </div>
                        <div
                            v-if="tplForm.template_type === 'one_to_many'"
                            class="col-span-1 text-right"
                        >
                            <button
                                type="button"
                                class="btn btn-flat btn-sm h-[30px] text-slate-400 hover:text-danger cursor-pointer"
                                :disabled="tplForm.targets.length <= 2"
                                @click="tplForm.targets.splice(idx, 1)"
                            >
                                <FontAwesomeIcon :icon="faTrash" />
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                <div class="flex items-center gap-4 text-xs text-slate-700">
                    <label
                        v-if="tplForm.template_type === 'one_to_one'"
                        class="inline-flex items-center gap-2 cursor-pointer"
                    >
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

        <!-- Filter & Pencarian Template -->
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-1 text-xs">
                <button
                    v-for="tab in filterTabs"
                    :key="tab.value"
                    type="button"
                    class="px-2.5 py-1 rounded-md border font-medium cursor-pointer"
                    :class="
                        filterType === tab.value
                            ? 'border-main bg-main/10 text-main'
                            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                    "
                    @click="setFilterType(tab.value)"
                >
                    {{ tab.label }}
                </button>
            </div>
            <div class="w-full sm:max-w-xs">
                <TextField
                    id="tpl_list_search"
                    v-model="searchQuery"
                    size="sm"
                    placeholder="Cari template, nama barang, kode..."
                />
            </div>
        </div>

        <!-- Tabel Daftar Template -->
        <div
            v-if="templates.length === 0 && !isLoading"
            class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
        >
            {{
                searchQuery
                    ? 'Template konversi yang kamu cari tidak ditemukan.'
                    : 'Belum ada template konversi. Tambahkan preset di atas agar staf gudang tidak perlu menghitung manual.'
            }}
        </div>

        <DrawerTableContainer v-else aria-label="Daftar template konversi">
            <table class="w-full text-xs text-left min-w-[680px] border-collapse">
                <thead
                    class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                >
                    <tr>
                        <th class="px-2.5 py-2 w-24">Tipe</th>
                        <th class="px-2.5 py-2 min-w-[210px]">Nama / Sumber</th>
                        <th class="px-2.5 py-2 min-w-[110px] text-center">Rasio / Komposisi</th>
                        <th class="px-2.5 py-2 min-w-[200px]">Tujuan</th>
                        <th class="px-2.5 py-2 w-20 text-center">Status</th>
                        <th class="px-2.5 py-2 w-24 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    <tr
                        v-for="tpl in templates"
                        :key="tpl.id"
                        class="align-top whitespace-nowrap hover:bg-slate-50/60"
                    >
                        <td class="px-2.5 py-2.5">
                            <span
                                class="badge text-[10px]"
                                :class="badgeClassForType(tpl.template_type)"
                            >
                                {{ labelForType(tpl.template_type) }}
                            </span>
                        </td>
                        <td class="px-2.5 py-2">
                            <template v-if="!tpl.template_type || tpl.template_type === 'one_to_one'">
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
                            </template>
                            <template v-else>
                                <div class="font-semibold text-slate-800 max-w-[220px] truncate">
                                    {{ tpl.name || 'Preset Tanpa Nama' }}
                                </div>
                                <div class="text-[11px] text-slate-400 truncate max-w-[220px]">
                                    {{ summarizeLines(tpl, 'source') }}
                                </div>
                            </template>
                        </td>
                        <td class="px-2.5 py-2.5 text-center font-semibold text-slate-700">
                            <template v-if="!tpl.template_type || tpl.template_type === 'one_to_one'">
                                {{ tpl.source_qty }}
                                {{ tpl.is_bidirectional ? '⇄' : '→' }}
                                {{ tpl.target_qty }}
                            </template>
                            <template v-else>
                                {{ countLines(tpl, 'source') }} → {{ countLines(tpl, 'target') }}
                            </template>
                        </td>
                        <td class="px-2.5 py-2">
                            <template v-if="!tpl.template_type || tpl.template_type === 'one_to_one'">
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
                            </template>
                            <template v-else>
                                <div class="text-slate-700 max-w-[220px] truncate">
                                    {{ summarizeLines(tpl, 'target') }}
                                </div>
                            </template>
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
import { faPencil, faPlus, faSave, faSpinner, faTrash } from '@fortawesome/free-solid-svg-icons'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import TextField from '@/Components/Form/TextField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { useModalStore } from '@/store/notification'
import { useToastStore } from '@/store/toast'

const props = defineProps({
    initialTemplates: {
        type: Array,
        default: null,
    },
})

const modalStore = useModalStore()
const toastStore = useToastStore()

const isLoading = ref(false)
const isSaving = ref(false)
const editingId = ref(null)
const templates = ref(props.initialTemplates || [])
const searchQuery = ref('')
const filterType = ref('')
const selectedSourceMeta = ref(null)
const selectedTargetMeta = ref(null)
let lineKeyCounter = 0

const typeOptions = [
    { value: 'one_to_one', label: '1-ke-1' },
    { value: 'many_to_one', label: 'Banyak-ke-1' },
    { value: 'one_to_many', label: '1-ke-Banyak' },
]

const filterTabs = [
    { value: '', label: 'Semua' },
    { value: 'one_to_one', label: '1 : 1' },
    { value: 'many_to_one', label: 'Banyak → 1' },
    { value: 'one_to_many', label: '1 → Banyak' },
]

const makeLine = (qty = 1, conversionFactor = 1) => ({
    _key: ++lineKeyCounter,
    inventory_item_id: '',
    qty,
    conversion_factor: conversionFactor,
    _meta: null,
})

const tplForm = reactive({
    name: '',
    template_type: 'one_to_one',
    allocation_method: 'conversion_factor',
    source_inventory_item_id: '',
    target_inventory_item_id: '',
    source_qty: 1,
    target_qty: 1,
    is_bidirectional: false,
    is_active: true,
    sources: [],
    targets: [],
})

const getItemCode = item =>
    item?.code || item?.sku || item?.product_item?.sku || item?.product_item?.product?.code || '-'

const badgeClassForType = type => {
    if (type === 'many_to_one') return 'badge-info'
    if (type === 'one_to_many') return 'badge-purple'
    return 'badge-gray'
}

const labelForType = type => {
    if (type === 'many_to_one') return 'Banyak → 1'
    if (type === 'one_to_many') return '1 → Banyak'
    return '1 : 1'
}

const countLines = (tpl, role) =>
    (tpl.lines || []).filter(l => l.role === role).length

const summarizeLines = (tpl, role) => {
    const list = (tpl.lines || []).filter(l => l.role === role)
    if (list.length === 0) return '-'
    return list
        .map(l => `${l.inventory_item?.name || '-'} (${Number(l.qty)})`)
        .join(', ')
}

const switchTemplateType = type => {
    tplForm.template_type = type
    if (type === 'many_to_one') {
        if (tplForm.sources.length < 2) tplForm.sources = [makeLine(1), makeLine(1)]
        if (tplForm.targets.length !== 1) tplForm.targets = [makeLine(1)]
    } else if (type === 'one_to_many') {
        if (tplForm.sources.length !== 1) tplForm.sources = [makeLine(1)]
        if (tplForm.targets.length < 2) tplForm.targets = [makeLine(1, 1), makeLine(1, 1)]
    }
}

const addTemplateLine = key => {
    tplForm[key].push(makeLine(1, 1))
}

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
    tplForm.name = ''
    tplForm.template_type = 'one_to_one'
    tplForm.allocation_method = 'conversion_factor'
    tplForm.source_inventory_item_id = ''
    tplForm.target_inventory_item_id = ''
    tplForm.source_qty = 1
    tplForm.target_qty = 1
    tplForm.is_bidirectional = false
    tplForm.is_active = true
    tplForm.sources = []
    tplForm.targets = []
    selectedSourceMeta.value = null
    selectedTargetMeta.value = null
}

const startEdit = tpl => {
    editingId.value = tpl.id
    tplForm.name = tpl.name || ''
    tplForm.template_type = tpl.template_type || 'one_to_one'
    tplForm.allocation_method = tpl.allocation_method || 'conversion_factor'
    tplForm.is_active = Boolean(tpl.is_active)

    if (tplForm.template_type === 'one_to_one') {
        tplForm.source_inventory_item_id = tpl.source_inventory_item_id
        tplForm.target_inventory_item_id = tpl.target_inventory_item_id
        tplForm.source_qty = Number(tpl.source_qty || 1)
        tplForm.target_qty = Number(tpl.target_qty || 1)
        tplForm.is_bidirectional = Boolean(tpl.is_bidirectional)
        selectedSourceMeta.value = tpl.source_inventory_item || null
        selectedTargetMeta.value = tpl.target_inventory_item || null
    } else {
        const mapLine = l => ({
            _key: ++lineKeyCounter,
            inventory_item_id: l.inventory_item_id,
            qty: Number(l.qty || 1),
            conversion_factor: Number(l.conversion_factor || 1),
            _meta: l.inventory_item || null,
        })
        tplForm.sources = (tpl.lines || []).filter(l => l.role === 'source').map(mapLine)
        tplForm.targets = (tpl.lines || []).filter(l => l.role === 'target').map(mapLine)
    }
}

const setFilterType = type => {
    filterType.value = type
    fetchTemplates()
}

const fetchTemplates = async () => {
    isLoading.value = true
    try {
        const res = await axios.get(route('inventory.conversions.templates.index'), {
            params: {
                search: searchQuery.value.trim() || undefined,
                template_type: filterType.value || undefined,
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
    let payload
    if (tplForm.template_type === 'one_to_one') {
        if (!tplForm.source_inventory_item_id || !tplForm.target_inventory_item_id) {
            toastStore.error('Pilih barang sumber dan barang tujuan terlebih dahulu ya.')
            return
        }
        payload = {
            name: tplForm.name || null,
            template_type: 'one_to_one',
            source_inventory_item_id: tplForm.source_inventory_item_id,
            target_inventory_item_id: tplForm.target_inventory_item_id,
            source_qty: tplForm.source_qty,
            target_qty: tplForm.target_qty,
            is_bidirectional: tplForm.is_bidirectional,
            is_active: tplForm.is_active,
        }
    } else {
        const sources = tplForm.sources
            .filter(s => s.inventory_item_id)
            .map(s => ({ inventory_item_id: s.inventory_item_id, qty: Number(s.qty || 1) }))
        const targets = tplForm.targets
            .filter(t => t.inventory_item_id)
            .map(t => ({
                inventory_item_id: t.inventory_item_id,
                qty: Number(t.qty || 1),
                conversion_factor:
                    tplForm.template_type === 'one_to_many' &&
                    tplForm.allocation_method === 'conversion_factor'
                        ? Number(t.conversion_factor || 1)
                        : null,
            }))
        payload = {
            name: tplForm.name || null,
            template_type: tplForm.template_type,
            allocation_method:
                tplForm.template_type === 'one_to_many' ? tplForm.allocation_method : null,
            is_active: tplForm.is_active,
            sources,
            targets,
        }
    }

    isSaving.value = true
    try {
        if (editingId.value) {
            await axios.put(route('inventory.conversions.templates.update', editingId.value), payload)
            toastStore.success('Template konversi berhasil diperbarui!')
        } else {
            await axios.post(route('inventory.conversions.templates.store'), payload)
            toastStore.success('Template konversi berhasil ditambahkan!')
        }
        resetForm()
        await fetchTemplates()
    } catch (e) {
        toastStore.error(e.response?.data?.message || 'Gagal menyimpan template konversi.')
    } finally {
        isSaving.value = false
    }
}

const confirmDelete = tpl => {
    modalStore.confirm({
        title: 'Hapus Template Konversi Ini?',
        message: 'Dokumen konversi yang sudah dibuat sebelumnya tidak akan terpengaruh.',
        type: 'danger',
        confirmText: 'Hapus',
        cancelText: 'Batal',
        onConfirm: async () => {
            await axios.delete(route('inventory.conversions.templates.destroy', tpl.id))
            toastStore.success('Template konversi berhasil dihapus.')
            await fetchTemplates()
        },
    })
}

onMounted(() => {
    if (props.initialTemplates === null) {
        fetchTemplates()
    }
})
</script>
