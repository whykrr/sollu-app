<template>
    <ProductDisclosureCard
        :id="id"
        title="Resep & Komposisi (BOM)"
        description="Tentukan bahan baku yang dikonsumsi setiap kali produk ini terjual"
        :icon="faUtensils"
        :feature="$enums.FeatureEnum.PRODUCT_BOM"
        :switch-value="Boolean(form.has_recipe)"
        :is-open="isOpen"
        :badge="badgeText"
        :error="hasError"
        @switch-change="handleSwitchChange"
        @update:is-open="$emit('update:isOpen', $event)"
    >
        <div class="space-y-3">
            <div class="flex items-center justify-between pb-2 border-b border-slate-100">
                <div class="text-[11px] text-slate-500">
                    Bahan baku akan dipotong dari stok gudang/outlet secara otomatis saat transaksi
                    penjualan.
                </div>
                <button
                    type="button"
                    class="btn btn-secondary btn-sm inline-flex items-center gap-1.5 shrink-0"
                    @click="addIngredient"
                >
                    <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                    <span>Tambah Bahan</span>
                </button>
            </div>

            <!-- Empty State -->
            <div
                v-if="form.recipe_items.length === 0"
                class="py-6 text-center text-slate-400 border border-dashed border-slate-200 rounded-lg"
            >
                <FontAwesomeIcon :icon="faUtensils" class="text-xl text-slate-300 mb-1.5" />
                <div class="text-xs font-medium text-slate-600">
                    Belum ada bahan baku dalam resep
                </div>
                <div class="text-[11px] text-slate-400 mt-0.5">
                    Klik tombol "Tambah Bahan" untuk menentukan komposisi produk ini.
                </div>
            </div>

            <!-- Recipe Table -->
            <div v-else class="space-y-2">
                <div
                    class="border border-slate-200 rounded-lg overflow-x-auto max-h-96 overflow-y-auto floating-scroll"
                >
                    <table class="w-full text-left text-xs min-w-[680px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap sticky top-0 z-10"
                        >
                            <tr>
                                <th class="px-2.5 py-2 min-w-[230px]">Bahan Baku</th>
                                <th class="px-2.5 py-2 min-w-[125px]">Jumlah (Qty)</th>
                                <th class="px-2.5 py-2 min-w-[85px] text-center">Satuan</th>
                                <th class="px-2.5 py-2 min-w-[130px] text-right">Estimasi Biaya</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in form.recipe_items"
                                :key="index"
                                class="align-top whitespace-nowrap hover:bg-slate-50/60 transition-colors"
                            >
                                <td class="px-2 py-2">
                                    <SearchableDropdownField
                                        v-model="item.product_item_id"
                                        size="sm"
                                        :options="rawMaterialOptions"
                                        placeholder="Pilih Bahan Baku"
                                        search-placeholder="Cari bahan baku..."
                                        :error="form.errors[`recipes.${index}.product_item_id`]"
                                        @update:model-value="onRawMaterialChange(item)"
                                    />
                                </td>
                                <td class="px-2 py-2">
                                    <NumberField
                                        v-model="item.qty"
                                        size="sm"
                                        placeholder="0.0"
                                        step="0.001"
                                        min="0.0001"
                                        :error="form.errors[`recipes.${index}.qty`]"
                                    />
                                </td>
                                <td class="px-2.5 py-2.5 text-center">
                                    <span
                                        class="inline-block px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-medium text-xs"
                                    >
                                        {{ item.uom || '-' }}
                                    </span>
                                </td>
                                <td class="px-2.5 py-2.5 text-right font-medium text-slate-700">
                                    {{ formatIDR(getItemCost(item)) }}
                                </td>
                                <td class="px-2 py-2 text-center">
                                    <button
                                        type="button"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Hapus baris"
                                        @click="removeIngredient(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Ringkasan Total Estimasi HPP Bahan Baku (di luar container table) -->
                <div
                    class="flex items-center justify-between p-3 bg-slate-50 border border-slate-200 rounded-lg"
                >
                    <span class="text-xs font-semibold text-slate-700">
                        Total Estimasi HPP Bahan Baku
                    </span>
                    <span class="text-sm font-bold text-main">
                        {{ formatIDR(totalEstimatedCost) }}
                    </span>
                </div>
            </div>

            <div v-if="recipeErrorMessage" class="text-xs text-red-500 mt-1">
                {{ recipeErrorMessage }}
            </div>
        </div>
    </ProductDisclosureCard>
</template>

<script setup>
import { inject, computed } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPlus, faTrash, faUtensils } from '@fortawesome/free-solid-svg-icons'
import ProductDisclosureCard from './ProductDisclosureCard.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import { formatIDR } from '@/Composable/currency-format'

defineProps({
    id: { type: String, default: 'card-recipe' },
    isOpen: { type: Boolean, default: false },
})

defineEmits(['update:isOpen'])

const form = inject('productForm')
const rawMaterials = inject(
    'rawMaterials',
    computed(() => [])
)

const rawMaterialList = computed(() => {
    const list =
        rawMaterials && rawMaterials.value !== undefined ? rawMaterials.value : rawMaterials
    return Array.isArray(list) ? list : []
})

const rawMaterialOptions = computed(() => {
    return rawMaterialList.value.map(rm => ({
        label: rm.name,
        value: rm.id,
    }))
})

const badgeText = computed(() => {
    if (!form.has_recipe) return null
    const count = form.recipe_items?.length || 0
    return count > 0 ? `${count} bahan` : 'Resep Aktif'
})

const hasError = computed(() => {
    return Boolean(
        form.errors.recipe_items ||
        form.errors.recipes ||
        Object.keys(form.errors).some(k => k.startsWith('recipes.'))
    )
})

const recipeErrorMessage = computed(() => {
    if (form.errors.recipe_items) return form.errors.recipe_items
    if (form.errors.recipes) return form.errors.recipes
    const itemErrKey = Object.keys(form.errors).find(k => k.startsWith('recipes.'))
    if (itemErrKey) return form.errors[itemErrKey]
    return null
})

const handleSwitchChange = val => {
    form.has_recipe = val
    if (val && (!form.recipe_items || form.recipe_items.length === 0)) {
        addIngredient()
    }
}

const addIngredient = () => {
    if (!form.recipe_items) {
        form.recipe_items = []
    }
    form.recipe_items.push({
        product_item_id: '',
        qty: 1,
        uom: '',
    })
}

const removeIngredient = index => {
    form.recipe_items.splice(index, 1)
}

const onRawMaterialChange = item => {
    const rm = rawMaterialList.value.find(r => r.id === item.product_item_id)
    if (rm) {
        item.uom = rm.uom?.name || 'Pcs'
    } else {
        item.uom = ''
    }
}

const getItemAvgCost = item => {
    const rm = rawMaterialList.value.find(r => r.id === item.product_item_id)
    if (!rm) return 0
    if (rm.avg_cost !== undefined && rm.avg_cost !== null) {
        return parseFloat(rm.avg_cost) || 0
    }
    const balances = rm.inventory_item?.balances || rm.inventoryItem?.balances || []
    if (balances.length === 0) return 0
    const total = balances.reduce((sum, b) => sum + (parseFloat(b.average_cost) || 0), 0)
    return total / balances.length
}

const getItemCost = item => {
    const qty = parseFloat(item.qty) || 0
    const avg = getItemAvgCost(item)
    return qty * avg
}

const totalEstimatedCost = computed(() => {
    return (form.recipe_items || []).reduce((sum, item) => sum + getItemCost(item), 0)
})
</script>
