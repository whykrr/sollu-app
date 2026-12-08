<template>
    <div :id="id" class="space-y-3">
        <!-- 1. Foto Produk -->
        <div>
            <label
                class="block text-xs font-semibold uppercase tracking-wider text-slate-700 mb-1.5"
            >
                Foto Produk
            </label>
            <ProductImagesUploader v-model="form.images" :error="form.errors.images" />
        </div>

        <!-- 2. Core Inputs (80/20 Wajib): Nama, Kategori, Harga Jual Dasar -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <div class="col-span-1 sm:col-span-2">
                <TextField
                    v-model="form.name"
                    label="Nama Produk"
                    placeholder="Misal: Kopi Susu Gula Aren"
                    :error="form.errors.name"
                    required
                />
            </div>

            <div class="col-span-1">
                <SearchableDropdownField
                    v-model="form.product_category_id"
                    :options="categoryOptions"
                    label="Kategori Produk"
                    placeholder="Pilih Kategori"
                    search-placeholder="Cari kategori produk..."
                    :error="form.errors.product_category_id"
                    :searchable="true"
                    :creatable="canCreateCategory"
                    :creating="isCreatingCategory"
                    create-label="Tambah kategori"
                    clearable
                    @create="handleQuickCreateCategory"
                />
            </div>

            <div class="col-span-1">
                <NumberField
                    v-model="form.base_price"
                    label="Harga Jual"
                    placeholder="0"
                    prefix="Rp"
                    :error="form.errors.base_price"
                    required
                />
            </div>
        </div>

        <!-- 3. Pengaturan Lanjutan (Progressive Disclosure Accordion) -->
        <DisclosureSection
            title="Pengaturan Lanjutan"
            description="Kode SKU, barcode, deskripsi, visibilitas kasir & outlet"
            :default-open="hasAdvancedData"
            :error="hasAdvancedError"
        >
            <div class="space-y-2 pt-1">
                <!-- Kode & Barcode -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <TextField
                        v-model="form.code"
                        label="Kode Produk / SKU"
                        placeholder="Misal: KOP-AREN-01 (Opsional)"
                        :error="form.errors.code"
                    />

                    <TextField
                        v-model="form.barcode"
                        label="Barcode"
                        placeholder="Scan atau input barcode (Opsional)"
                        :error="form.errors.barcode"
                    />
                </div>

                <!-- Deskripsi -->
                <TextareaField
                    v-model="form.description"
                    label="Deskripsi Produk"
                    placeholder="Tuliskan keterangan detail atau komposisi produk..."
                    rows="2"
                    :error="form.errors.description"
                />

                <!-- Switch Visibilitas Faktur Penjualan & Kasir (Independen) -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1">
                    <div
                        v-feature.hide="$enums.FeatureEnum.SALES_INVOICE"
                        class="flex items-center justify-between border border-slate-200 p-2.5 rounded-xl hover:bg-slate-50 transition"
                    >
                        <div class="pr-2">
                            <div class="font-semibold text-xs text-slate-800">
                                Tampilkan di Faktur Penjualan
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Tersedia untuk transaksi di Faktur / Pesanan Penjualan
                            </div>
                        </div>
                        <Switch v-model="form.sellable" size="sm" />
                    </div>
                    <div
                        class="flex items-center justify-between border border-slate-200 p-2.5 rounded-xl hover:bg-slate-50 transition"
                    >
                        <div class="pr-2">
                            <div class="font-semibold text-xs text-slate-800">
                                Tampilkan di Kasir
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Muncul di katalog transaksi kasir
                            </div>
                        </div>
                        <Switch v-model="form.is_show" size="sm" />
                    </div>
                </div>

                <!-- Ketersediaan Outlet (Multi-Outlet) -->
                <div
                    v-if="outletsList.length > 1 && !selectedOutlet"
                    class="border border-slate-200 p-2.5 rounded-xl space-y-1.5"
                >
                    <div class="font-semibold text-xs text-slate-800">Ketersediaan di Outlet</div>
                    <div class="text-[11px] text-slate-500">
                        Pilih cabang / outlet yang menjual produk ini:
                    </div>
                    <div class="bg-slate-50 border border-slate-200 p-2 rounded-lg">
                        <SelectionGroupField
                            v-model="selectedOutlets"
                            multiple
                            :options="formattedOutlets"
                            name="outlet_ids"
                            class="sm btn-sm"
                            show-select-all
                        />
                    </div>
                </div>
            </div>
        </DisclosureSection>
    </div>
</template>

<script setup>
import { inject, computed } from 'vue'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useQuickCreate } from '@/Composable/useQuickCreate'
import TextField from '@/Components/Form/TextField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import SelectionGroupField from '@/Components/Form/SelectionGroupField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import ProductImagesUploader from './ProductImagesUploader.vue'

defineProps({
    id: { type: String, default: 'section-basic' },
})

const { selectedOutlet, can } = useAuth()
const { enums } = useEnum()
const form = inject('productForm')
const categories = inject('categories', [])
const addCategory = inject('addCategory', null)
const outlets = inject('outlets', [])
const outletStatusMap = inject('outletStatusMap', {})

const canCreateCategory = computed(() => {
    return can(enums.value?.PermissionEnum?.PRODUCT_CATEGORY_CREATE || 'product_category.create')
})

const { isCreating: isCreatingCategory, createItem: createCategory } = useQuickCreate({
    url: () => route('master.categories.store'),
    errorMessage: 'Gagal menambahkan kategori baru.',
    onSuccess: created => {
        if (created?.id) {
            if (typeof addCategory === 'function') {
                addCategory(created)
            }
            form.product_category_id = created.id
            form.clearErrors('product_category_id')
        }
    },
})

const handleQuickCreateCategory = async name => {
    await createCategory({ name })
}

const outletsList = computed(() => {
    const list = outlets && outlets.value !== undefined ? outlets.value : outlets
    return Array.isArray(list) ? list : []
})

const formattedOutlets = computed(() => {
    return outletsList.value.map(o => ({
        value: o.id,
        label: o.name,
    }))
})

const selectedOutlets = computed({
    get: () => {
        return Object.keys(outletStatusMap.value)
            .filter(id => outletStatusMap.value[id])
            .map(id => Number(id) || id)
    },
    set: newVal => {
        outletsList.value.forEach(o => {
            outletStatusMap.value[o.id] = false
        })
        newVal.forEach(id => {
            outletStatusMap.value[id] = true
        })
    },
})

const categoryOptions = computed(() => {
    const raw = categories && categories.value !== undefined ? categories.value : categories
    const list = Array.isArray(raw) ? raw : []
    return list.map(c => ({
        label: c.label || c.name || '',
        value: c.value !== undefined && c.value !== null ? c.value : c.id || '',
    }))
})

const hasAdvancedData = computed(() => {
    const hasCode = form.code !== undefined && form.code !== null && String(form.code).trim() !== ''
    const hasBarcode =
        form.barcode !== undefined && form.barcode !== null && String(form.barcode).trim() !== ''
    const hasDescription =
        form.description !== undefined &&
        form.description !== null &&
        String(form.description).trim() !== ''
    const hasCustomVisibility = form.sellable === false || form.is_show === false

    return hasCode || hasBarcode || hasDescription || hasCustomVisibility
})

const hasAdvancedError = computed(() => {
    return Boolean(
        form.errors.code ||
        form.errors.barcode ||
        form.errors.description ||
        form.errors.is_show ||
        form.errors.sellable ||
        form.errors.outlets
    )
})
</script>
