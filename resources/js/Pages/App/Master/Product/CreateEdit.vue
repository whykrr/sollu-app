<template>
    <div class="space-y-3.5 pb-16">
        <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />
        <!-- Input Dasar Utama: Foto, Nama, Kategori, Harga Jual Dasar, Pengaturan Lanjutan -->
        <ProductBasicSection id="section-basic" />

        <!-- Card 1: Stok & Inventori (FeatureEnum: INVENTORY_MANAGEMENT) -->
        <ProductInventorySection id="card-inventory" v-model:is-open="isInventoryOpen" />

        <!-- Card 2: Varian Produk (FeatureEnum: PRODUCT_VARIANT) -->
        <ProductVariantSection id="card-variant" v-model:is-open="isVariantOpen" />

        <!-- Card 3: Matriks Harga (Kondisional: Cabang > 1 ATAU Varian Aktif, FeatureEnum: PRODUCT_PRICE_MATRIX) -->
        <ProductPricingMatrixSection
            v-if="showPricingMatrix"
            id="card-pricing"
            v-model:is-open="isPricingOpen"
        />

        <!-- Card 4: Resep BOM (FeatureEnum: PRODUCT_BOM) -->
        <ProductRecipeSection id="card-recipe" v-model:is-open="isRecipeOpen" />

        <!-- Card 5: Opsi Tambahan / Modifier (FeatureEnum: PRODUCT_MODIFIER) -->
        <ProductModifierSection id="card-modifier" v-model:is-open="isModifierOpen" />
    </div>

    <DraftFormFooter
        :processing="form.processing"
        :saving-draft="savingDraft"
        :show-draft-button="canUseDraft"
        @cancel="handleCancel"
        @save-draft="saveDraft()"
    >
        <template #primary>
            <button
                v-if="canSubmit"
                type="button"
                class="btn btn-main cursor-pointer"
                :disabled="form.processing || !isProductFormDirty"
                @click="submit"
            >
                <FontAwesomeIcon
                    :icon="form.processing ? faSpinner : faSave"
                    :class="{ 'animate-spin': form.processing }"
                    class="mr-1"
                />
                <span>Simpan</span>
            </button>
        </template>
    </DraftFormFooter>
</template>

<script setup>
import { ref, computed, watch, provide, nextTick, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faSave, faSpinner } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'

import ProductBasicSection from './Components/ProductBasicSection.vue'
import ProductInventorySection from './Components/ProductInventorySection.vue'
import ProductVariantSection from './Components/ProductVariantSection.vue'
import ProductPricingMatrixSection from './Components/ProductPricingMatrixSection.vue'
import ProductRecipeSection from './Components/ProductRecipeSection.vue'
import ProductModifierSection from './Components/ProductModifierSection.vue'

const emit = defineEmits(['close', 'category-created'])

const props = defineProps({
    editMode: { type: Boolean, default: false },
    product: { type: Object, default: null },
    initialDraft: { type: Object, default: null },
    targetStepId: { type: String, default: null },
    categories: { type: Array, default: () => [] },
    outlets: { type: Array, default: () => [] },
    uoms: { type: Array, default: () => [] },
    modifierGroups: { type: Array, default: () => [] },
    rawMaterials: { type: Array, default: () => [] },
})

const { selectedOutlet, can } = useAuth()

const isEdit = computed(() => props.editMode)
const canSubmit = computed(() => (isEdit.value ? can('product.update') : can('product.create')))
const isMounted = ref(false)
const isReady = ref(false)

const isBinaryLike = value => {
    if (typeof File !== 'undefined' && value instanceof File) return true
    if (typeof Blob !== 'undefined' && value instanceof Blob) return true
    return false
}

const cloneFormSnapshot = value => {
    if (value === null || typeof value !== 'object') return value
    if (isBinaryLike(value)) return value
    if (value instanceof Date) return new Date(value.getTime())
    if (Array.isArray(value)) return value.map(cloneFormSnapshot)

    const cloned = {}
    for (const key of Object.keys(value)) {
        cloned[key] = cloneFormSnapshot(value[key])
    }
    return cloned
}

const isSnapshotEqual = (a, b) => {
    if (Object.is(a, b)) return true
    if (a === null || b === null || typeof a !== 'object' || typeof b !== 'object') {
        return false
    }
    if (isBinaryLike(a) || isBinaryLike(b)) {
        if (!isBinaryLike(a) || !isBinaryLike(b)) return false
        return (
            a === b || (a.name === b.name && a.size === b.size && a.lastModified === b.lastModified)
        )
    }
    if (a instanceof Date || b instanceof Date) {
        return a instanceof Date && b instanceof Date && a.getTime() === b.getTime()
    }
    if (Array.isArray(a) !== Array.isArray(b)) return false
    if (Array.isArray(a)) {
        if (a.length !== b.length) return false
        return a.every((item, idx) => isSnapshotEqual(item, b[idx]))
    }
    const keysA = Object.keys(a)
    const keysB = Object.keys(b)
    if (keysA.length !== keysB.length) return false
    return keysA.every(
        key => Object.prototype.hasOwnProperty.call(b, key) && isSnapshotEqual(a[key], b[key])
    )
}

const getInitialUomId = (product = props.product) => {
    const items = product?.product_items || product?.inventory_items || []
    if (items.length > 0) {
        const defaultItem = !product?.has_variant
            ? items.find(item => !item.variant_combination) || items[0]
            : null
        const resolveUom = item =>
            item?.uom_id || item?.uom?.id || item?.inventory_item?.uom_id || ''
        if (defaultItem && resolveUom(defaultItem)) {
            return resolveUom(defaultItem)
        }
        const itemWithUom = items.find(item => resolveUom(item))
        if (itemWithUom) return resolveUom(itemWithUom)
    }
    return product?.uom_id || ''
}

const getInitialBarcode = (product = props.product) => {
    const items = product?.product_items || product?.inventory_items || []
    if (items.length > 0) {
        if (!product?.has_variant) {
            const defaultItem = items.find(item => !item.variant_combination) || items[0]
            if (defaultItem?.barcode) return defaultItem.barcode
        }
        const item = items.find(item => item.barcode)
        if (item?.barcode) return item.barcode
    }
    return product?.barcode || ''
}

const getInitialTrackInventory = (product = props.product) => {
    if (product?.track_inventory) return true
    const items = product?.product_items || product?.inventory_items || []
    return items.some(item => item.is_active !== false && Boolean(item.track_inventory))
}

const getInitialRecipeItems = (product = props.product) => {
    const rawItems =
        product?.active_recipe?.items ||
        product?.recipe_versions?.[0]?.items ||
        product?.recipe_items ||
        []
    return rawItems.map(item => ({
        product_item_id: item.product_item_id,
        qty: item.qty,
        uom: item.uom || item.product_item?.uom?.name || 'Pcs',
    }))
}

const getInitialModifierGroupIds = (product = props.product) => {
    if (Array.isArray(product?.modifier_groups)) {
        return product.modifier_groups.map(g => g.id)
    }
    return []
}

const form = useForm({
    id: null,
    name: '',
    code: '',
    product_category_id: '',
    description: '',
    product_type: 'basic',
    is_show: true,
    sellable: true,
    purchasable: false,
    has_variant: false,
    track_inventory: false,
    has_recipe: false,
    has_modifier: false,
    uom_id: '',
    barcode: '',
    base_price: '',
    minimum_stock: '',
    can_edit_initial_stock: true,
    initial_stock: '',
    purchase_price: '',
    initial_stocks: [],
    outlet_prices: [],
    outlets: [],
    variants: [],
    variant_combinations: [],
    recipe_items: [],
    recipes: [],
    modifier_group_ids: [],
    modifier_groups: [],
    images: [],
})

const outletPriceMap = ref({})
const outletStatusMap = ref({})
const variantOutletPriceMap = ref({})
const customizeVariantPrices = ref(false)
const customizeOutletPrices = ref(false)
const syncAllOutlets = ref(false)

// Progressive Disclosure Cards State
const isInventoryOpen = ref(false)
const isVariantOpen = ref(false)
const isPricingOpen = ref(false)
const isRecipeOpen = ref(false)
const isModifierOpen = ref(false)

const getComboKey = comboOptions => {
    return Object.keys(comboOptions)
        .sort()
        .map(k => `${k}:${comboOptions[k]}`)
        .join('|')
}

const getComboValuesKey = comboOptions => {
    return Object.values(comboOptions)
        .map(v => String(v).trim().toLowerCase())
        .sort()
        .join('|')
}

const generateCombinations = groups => {
    const activeGroups = groups.filter(
        g => g.name.trim() !== '' && g.options.some(o => o.name.trim() !== '')
    )
    if (activeGroups.length === 0) return []
    const results = []
    const helper = (groupIndex, currentCombo) => {
        if (groupIndex === activeGroups.length) {
            results.push(currentCombo)
            return
        }
        const group = activeGroups[groupIndex]
        group.options.forEach(opt => {
            if (opt.name.trim() !== '') {
                helper(groupIndex + 1, {
                    ...currentCombo,
                    [group.name]: opt.name,
                })
            }
        })
    }
    helper(0, {})
    return results
}

const generateSku = comboOptions => {
    const rawPrefix = form.code?.trim() || form.name?.trim().substring(0, 3).toUpperCase() || 'PRD'
    const baseCode = rawPrefix.toUpperCase().replace(/\s+/g, '-')
    const suffix = Object.values(comboOptions)
        .map(v => String(v).toUpperCase().replace(/\s+/g, ''))
        .join('-')
    return `${baseCode}-${suffix}`
}

const updateCombinations = () => {
    const newCombos = generateCombinations(form.variants)
    const existingMap = {}
    const existingValuesMap = {}
    form.variant_combinations.forEach(combo => {
        existingMap[getComboKey(combo.options)] = combo
        const valuesKey = getComboValuesKey(combo.options)
        if (!existingValuesMap[valuesKey]) {
            existingValuesMap[valuesKey] = combo
        }
    })

    form.variant_combinations = newCombos.map(options => {
        const key = getComboKey(options)
        const existing = existingMap[key] || existingValuesMap[getComboValuesKey(options)]
        if (!variantOutletPriceMap.value[key]) variantOutletPriceMap.value[key] = {}
        return {
            options: options,
            sku: existing ? existing.sku : generateSku(options),
            barcode: existing ? existing.barcode : '',
            price: existing ? String(existing.price) : String(form.base_price),
            initial_stock: existing ? existing.initial_stock : '',
            purchase_price: existing ? existing.purchase_price : '',
            can_edit_initial_stock: existing ? existing.can_edit_initial_stock : true,
            track_inventory: existing ? existing.track_inventory : Boolean(form.track_inventory),
            sellable: existing ? existing.sellable : Boolean(form.sellable),
            is_active: existing ? existing.is_active : true,
            is_show: existing ? existing.is_show : Boolean(form.is_show),
            image_url: existing ? existing.image_url : null,
        }
    })
}

const autoGenerateAllSkus = () => {
    form.variant_combinations.forEach(combo => {
        combo.sku = generateSku(combo.options)
    })
}

const hydrateForm = product => {
    outletPriceMap.value = {}
    outletStatusMap.value = {}
    variantOutletPriceMap.value = {}
    customizeVariantPrices.value = false
    customizeOutletPrices.value = false
    syncAllOutlets.value = false

    form.id = product?.id || null
    form.name = product?.name || ''
    form.code = product?.code || ''
    form.product_category_id = product?.product_category_id || ''
    form.description = product?.description || ''
    form.product_type = product?.product_type || 'basic'
    form.is_show = product?.is_show ?? true
    form.sellable = product?.sellable ?? true
    form.purchasable = product?.purchasable ?? false
    form.has_variant = Boolean(product?.has_variant)
    form.track_inventory = getInitialTrackInventory(product)
    form.has_recipe = Boolean(product?.has_recipe)
    form.has_modifier = Boolean(product?.has_modifier)
    form.uom_id = getInitialUomId(product)
    form.barcode = getInitialBarcode(product)
    form.base_price = ''
    form.minimum_stock =
        product?.minimum_stock !== undefined && product?.minimum_stock !== null
            ? String(product.minimum_stock)
            : ''
    form.can_edit_initial_stock = true
    form.initial_stock = ''
    form.purchase_price = ''
    form.initial_stocks = []
    form.outlet_prices = []
    form.outlets = []
    form.variants = []
    form.variant_combinations = []
    form.recipe_items = getInitialRecipeItems(product)
    form.recipes = []
    form.modifier_group_ids = getInitialModifierGroupIds(product)
    form.modifier_groups = []
    form.images = Array.isArray(product?.images) ? product.images.map(img => ({ ...img })) : []

    if (isEdit.value && Array.isArray(product?.prices)) {
        const bp =
            product.prices.find(p => !p.outlet_id && !p.product_item_id) ||
            product.prices.find(p => !p.outlet_id)
        if (bp && bp.amount !== undefined && bp.amount !== null) {
            form.base_price = String(bp.amount)
        }
    }

    if (isEdit.value && product) {
        const items = product.product_items || product.inventory_items || []
        const defaultProductItem = items.find(item => !item.variant_combination) || items[0]

        let hasCustomOutletPrices = false
        const hasPivotOutlets = Array.isArray(product.outlets) && product.outlets.length > 0
        props.outlets.forEach(o => {
            const prices = product.prices || []
            const p = product.has_variant
                ? prices.find(pr => pr.outlet_id === o.id && !pr.product_item_id)
                : prices.find(
                      pr =>
                          pr.outlet_id === o.id &&
                          (!pr.product_item_id || pr.product_item_id === defaultProductItem?.id)
                  ) || prices.find(pr => pr.outlet_id === o.id)
            if (p) {
                outletPriceMap.value[o.id] = p.amount
                hasCustomOutletPrices = true
            }
            const out = product.outlets?.find(out => out.id === o.id)
            outletStatusMap.value[o.id] = out
                ? Boolean(out.pivot?.is_enabled ?? true)
                : !hasPivotOutlets
        })
        if (hasCustomOutletPrices) customizeOutletPrices.value = true

        if (product.variant_groups && product.variant_groups.length > 0) {
            form.variants = product.variant_groups.map(vg => ({
                name: vg.name,
                options: vg.options.map(opt => ({ name: opt.name })),
            }))
            const variantItems = items.filter(
                item => item.item_type === 'variant_sku' || Boolean(item.variant_combination)
            )

            const generatedCombos = generateCombinations(form.variants)
            let hasCustomPrices = false

            form.variant_combinations = generatedCombos.map(comboOptions => {
                const comboKey = getComboKey(comboOptions)
                const optionValues = Object.values(comboOptions)
                const comboSuffix = optionValues.join(' - ')
                const comboSuffixLower = comboSuffix.toLowerCase()
                const expectedFullName = `${product.name} - ${comboSuffix}`

                const matchingItem =
                    variantItems.find(
                        item =>
                            item.variant_combination &&
                            item.variant_combination.trim() === comboSuffix
                    ) ||
                    variantItems.find(
                        item =>
                            item.variant_combination &&
                            item.variant_combination.trim().toLowerCase() === comboSuffixLower
                    ) ||
                    variantItems.find(item => item.name === expectedFullName) ||
                    variantItems.find(
                        item => item.name && item.name.endsWith(` - ${comboSuffix}`)
                    ) ||
                    variantItems.find(item => item.sku === generateSku(comboOptions))

                let price = form.base_price
                let imageUrl = null

                variantOutletPriceMap.value[comboKey] = {}

                if (matchingItem) {
                    const priceObj = product.prices?.find(
                        p =>
                            (p.product_item_id === matchingItem.id ||
                                p.inventory_item_id === matchingItem.id) &&
                            !p.outlet_id
                    )
                    if (priceObj) {
                        price = priceObj.amount
                        if (Number(priceObj.amount) !== Number(form.base_price)) {
                            hasCustomPrices = true
                        }
                    }

                    const itemImage = product.images?.find(
                        img =>
                            img.product_item_id === matchingItem.id ||
                            img.inventory_item_id === matchingItem.id
                    )
                    if (itemImage) {
                        imageUrl = itemImage.image_url
                    }

                    props.outlets.forEach(outlet => {
                        const op = product.prices?.find(
                            p =>
                                (p.product_item_id === matchingItem.id ||
                                    p.inventory_item_id === matchingItem.id) &&
                                p.outlet_id === outlet.id
                        )
                        if (op) {
                            variantOutletPriceMap.value[comboKey][outlet.id] = op.amount
                            hasCustomPrices = true
                        }
                    })
                }

                return {
                    options: comboOptions,
                    sku: matchingItem ? matchingItem.sku || '' : generateSku(comboOptions),
                    barcode: matchingItem ? matchingItem.barcode || '' : '',
                    price: String(price),
                    initial_stock: matchingItem?.initial_stock
                        ? String(matchingItem.initial_stock)
                        : '',
                    purchase_price: matchingItem?.purchase_price
                        ? String(matchingItem.purchase_price)
                        : '',
                    can_edit_initial_stock: matchingItem?.can_edit_initial_stock ?? true,
                    track_inventory: matchingItem
                        ? Boolean(matchingItem.track_inventory)
                        : Boolean(form.track_inventory),
                    sellable: matchingItem
                        ? Boolean(matchingItem.sellable)
                        : Boolean(form.sellable),
                    is_active: matchingItem ? Boolean(matchingItem.is_active) : true,
                    is_show: matchingItem ? Boolean(matchingItem.is_show) : Boolean(form.is_show),
                    image_url: imageUrl,
                }
            })

            if (hasCustomPrices) customizeVariantPrices.value = true
        } else {
            form.variants = [{ name: '', options: [{ name: '' }] }]
            if (defaultProductItem) {
                form.can_edit_initial_stock = defaultProductItem.can_edit_initial_stock ?? true
                form.initial_stock = defaultProductItem.initial_stock
                    ? String(defaultProductItem.initial_stock)
                    : ''
                form.purchase_price = defaultProductItem.purchase_price
                    ? String(defaultProductItem.purchase_price)
                    : ''
            }
        }

        const stocksMap = defaultProductItem?.initial_stocks_by_outlet || {}

        form.initial_stocks = props.outlets.map(o => {
            const existingStock = stocksMap[o.id]
            return {
                outlet_id: o.id,
                outlet_name: o.name,
                initial_stock: existingStock?.initial_stock
                    ? String(existingStock.initial_stock)
                    : '',
                purchase_price: existingStock?.purchase_price
                    ? String(existingStock.purchase_price)
                    : '',
                can_edit: existingStock ? Boolean(existingStock.can_edit_initial_stock) : true,
            }
        })
    } else {
        if (selectedOutlet.value) {
            props.outlets.forEach(o => {
                outletStatusMap.value[o.id] = o.id === selectedOutlet.value.id
            })
        } else {
            props.outlets.forEach(o => {
                outletStatusMap.value[o.id] = true
            })
        }
        form.variants = [{ name: '', options: [{ name: '' }] }]

        form.initial_stocks = props.outlets.map(o => ({
            outlet_id: o.id,
            outlet_name: o.name,
            initial_stock: '',
            purchase_price: '',
            can_edit: true,
        }))
    }

    isInventoryOpen.value = Boolean(form.track_inventory)
    isVariantOpen.value = Boolean(form.has_variant)
    isPricingOpen.value = Boolean(customizeOutletPrices.value || customizeVariantPrices.value)
    isRecipeOpen.value = Boolean(form.has_recipe)
    isModifierOpen.value = Boolean(form.has_modifier)
}

const initialFormSnapshot = ref({})
const initialOutletPriceMap = ref('{}')
const initialVariantOutletPriceMap = ref('{}')
const initialOutletStatusMap = ref('{}')
const initialCustomizeOutlet = ref(false)
const initialCustomizeVariant = ref(false)

const syncCleanSnapshot = () => {
    const cleanData = cloneFormSnapshot(form.data())
    initialFormSnapshot.value = cleanData
    // Pass deep-cloned defaults so nested arrays/objects do not share references with Inertia baseline
    form.defaults(cloneFormSnapshot(cleanData))
    form.isDirty = false

    initialOutletPriceMap.value = JSON.stringify(outletPriceMap.value)
    initialVariantOutletPriceMap.value = JSON.stringify(variantOutletPriceMap.value)
    initialOutletStatusMap.value = JSON.stringify(outletStatusMap.value)
    initialCustomizeOutlet.value = customizeOutletPrices.value
    initialCustomizeVariant.value = customizeVariantPrices.value
}

hydrateForm(props.product)
syncCleanSnapshot()

const isPricingDirty = computed(() => {
    if (!isReady.value) return false
    return (
        customizeOutletPrices.value !== initialCustomizeOutlet.value ||
        customizeVariantPrices.value !== initialCustomizeVariant.value ||
        JSON.stringify(outletPriceMap.value) !== initialOutletPriceMap.value ||
        JSON.stringify(variantOutletPriceMap.value) !== initialVariantOutletPriceMap.value ||
        JSON.stringify(outletStatusMap.value) !== initialOutletStatusMap.value
    )
})

const isProductFormDirty = computed(() => {
    if (!isReady.value) return false
    return (
        Boolean(form.isDirty) ||
        !isSnapshotEqual(form.data(), initialFormSnapshot.value) ||
        isPricingDirty.value
    )
})

const {
    draftMeta,
    staleWarnings,
    savingDraft,
    canUseDraft,
    saveDraft,
    draftSaverFn,
    applyDraftId,
    onPublished,
} = useDocumentDraft({
    documentType: 'product',
    isEdit,
    initialDraft: props.initialDraft,
    hasBinaryFiles: () =>
        (form.images || []).some(img => isBinaryLike(img?.image_file) || isBinaryLike(img)),
    getPayload: () => ({
        ...cloneFormSnapshot(form.data()),
        images: (form.images || []).filter(img => !isBinaryLike(img?.image_file) && img?.image_url),
        _ui_maps: {
            outletPriceMap: { ...outletPriceMap.value },
            outletStatusMap: { ...outletStatusMap.value },
            variantOutletPriceMap: JSON.parse(JSON.stringify(variantOutletPriceMap.value || {})),
            customizeVariantPrices: customizeVariantPrices.value,
            customizeOutletPrices: customizeOutletPrices.value,
            syncAllOutlets: syncAllOutlets.value,
        },
    }),
    getSummaryMeta: () => ({
        item_count: Array.isArray(form.variant_combinations) ? form.variant_combinations.length : 0,
        estimated_total: Number(form.base_price || 0) || null,
    }),
})

const { handleCancel, forceClose } = useFormDirtyGuard({
    form,
    isDirty: isProductFormDirty,
    onSaveDraft: draftSaverFn,
})

watch(
    () => [props.product, props.editMode, props.outlets],
    () => {
        isReady.value = false
        hydrateForm(props.product)
        syncCleanSnapshot()
        nextTick(() => {
            isReady.value = true
        })
    },
    { deep: true }
)

const localCategories = ref([...props.categories])

watch(
    () => props.categories,
    newCategories => {
        localCategories.value = [...newCategories]
    }
)

const addCategory = category => {
    if (!category || !category.id) return
    const exists = localCategories.value.some(c => String(c.id) === String(category.id))
    if (!exists) {
        localCategories.value = [...localCategories.value, category].sort((a, b) =>
            String(a.name || '').localeCompare(String(b.name || ''))
        )
    }
    emit('category-created', category)
}

provide('productForm', form)
provide('isEdit', isEdit)
provide('originalProduct', props.product)
provide('categories', localCategories)
provide('addCategory', addCategory)
provide(
    'outlets',
    computed(() => props.outlets)
)
provide(
    'uoms',
    computed(() => props.uoms)
)
provide(
    'modifierGroups',
    computed(() => props.modifierGroups)
)
provide(
    'rawMaterials',
    computed(() => props.rawMaterials)
)
provide('outletPriceMap', outletPriceMap)
provide('outletStatusMap', outletStatusMap)
provide('variantOutletPriceMap', variantOutletPriceMap)
provide('customizeVariantPrices', customizeVariantPrices)
provide('customizeOutletPrices', customizeOutletPrices)
provide('syncAllOutlets', syncAllOutlets)
provide('getComboKey', getComboKey)
provide('autoGenerateAllSkus', autoGenerateAllSkus)

watch(
    () => [
        syncAllOutlets.value,
        form.initial_stocks?.[0]?.initial_stock,
        form.initial_stocks?.[0]?.purchase_price,
    ],
    ([sync, firstStock, firstPrice]) => {
        if (!isReady.value) return
        if (sync && Array.isArray(form.initial_stocks) && form.initial_stocks.length > 1) {
            form.initial_stocks.slice(1).forEach(item => {
                if (item.can_edit) {
                    item.initial_stock = firstStock
                    item.purchase_price = firstPrice
                }
            })
        }
    }
)

watch(
    () => form.variants,
    () => {
        if (!isReady.value) return
        updateCombinations()
    },
    { deep: true }
)

watch(
    () => form.track_inventory,
    track => {
        if (!isReady.value) return
        if (!track) form.uom_id = ''
    }
)

watch(
    () => form.base_price,
    newVal => {
        if (!isReady.value) return
        form.variant_combinations.forEach(combo => {
            if (!combo.price || combo.price == 0) combo.price = newVal
        })
    }
)

watch(
    outletPriceMap,
    newMap => {
        if (!isReady.value || form.has_variant || customizeOutletPrices.value) return
        const hasAnyVal = Object.values(newMap).some(
            val => val !== '' && val !== null && val !== undefined
        )
        if (hasAnyVal) {
            customizeOutletPrices.value = true
        }
    },
    { deep: true }
)

watch(
    variantOutletPriceMap,
    newMap => {
        if (!isReady.value || !form.has_variant || customizeVariantPrices.value) return
        const hasAnyVal = Object.values(newMap).some(outletMap =>
            Object.values(outletMap || {}).some(
                val => val !== '' && val !== null && val !== undefined
            )
        )
        if (hasAnyVal) {
            customizeVariantPrices.value = true
        }
    },
    { deep: true }
)

watch(
    () => form.variant_combinations.map(c => c.price),
    (newPrices, oldPrices = []) => {
        if (!isReady.value || !form.has_variant || customizeVariantPrices.value) return
        if (newPrices.length !== oldPrices.length) return
        const hasChangedCustomPrice = newPrices.some((price, idx) => {
            if (price === oldPrices[idx]) return false
            if (price === '' || price === null || price === undefined) return false
            return Number(price) !== Number(form.base_price || 0)
        })
        if (hasChangedCustomPrice) {
            customizeVariantPrices.value = true
        }
    }
)

const showPricingMatrix = computed(() => {
    return (props.outlets && props.outlets.length > 1) || Boolean(form.has_variant)
})

const scrollToElement = id => {
    const el = document.getElementById(id)
    if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' })
    }
}

const applyTargetStep = targetId => {
    if (!targetId || targetId === 'basic') return

    if (targetId === 'inventory') {
        isInventoryOpen.value = true
        nextTick(() => scrollToElement('card-inventory'))
    } else if (targetId === 'variant') {
        isVariantOpen.value = true
        nextTick(() => scrollToElement('card-variant'))
    } else if (targetId === 'pricing') {
        isPricingOpen.value = true
        nextTick(() => scrollToElement('card-pricing'))
    } else if (targetId === 'recipe') {
        isRecipeOpen.value = true
        nextTick(() => scrollToElement('card-recipe'))
    } else if (targetId === 'modifier') {
        isModifierOpen.value = true
        nextTick(() => scrollToElement('card-modifier'))
    }
}

watch(
    () => props.targetStepId,
    newId => {
        if (newId) {
            applyTargetStep(newId)
        }
    }
)

onMounted(() => {
    isMounted.value = true
    if (props.initialDraft?.payload && !isEdit.value) {
        const p = props.initialDraft.payload
        const excluded = new Set(['_ui_maps', 'id'])
        Object.keys(p).forEach(key => {
            if (!excluded.has(key) && key in form) {
                form[key] = p[key]
            }
        })
        if (p._ui_maps) {
            if (p._ui_maps.outletPriceMap) outletPriceMap.value = { ...p._ui_maps.outletPriceMap }
            if (p._ui_maps.outletStatusMap) {
                outletStatusMap.value = { ...p._ui_maps.outletStatusMap }
            }
            if (p._ui_maps.variantOutletPriceMap) {
                variantOutletPriceMap.value = { ...p._ui_maps.variantOutletPriceMap }
            }
            if (p._ui_maps.customizeVariantPrices !== undefined) {
                customizeVariantPrices.value = Boolean(p._ui_maps.customizeVariantPrices)
            }
            if (p._ui_maps.customizeOutletPrices !== undefined) {
                customizeOutletPrices.value = Boolean(p._ui_maps.customizeOutletPrices)
            }
            if (p._ui_maps.syncAllOutlets !== undefined) {
                syncAllOutlets.value = Boolean(p._ui_maps.syncAllOutlets)
            }
        }
        isInventoryOpen.value = Boolean(form.track_inventory)
        isVariantOpen.value = Boolean(form.has_variant)
        isPricingOpen.value = Boolean(customizeOutletPrices.value || customizeVariantPrices.value)
        isRecipeOpen.value = Boolean(form.has_recipe)
        isModifierOpen.value = Boolean(form.has_modifier)
    }
    nextTick(() => {
        syncCleanSnapshot()
        isReady.value = true
    })
    if (props.targetStepId) {
        setTimeout(() => {
            applyTargetStep(props.targetStepId)
        }, 150)
    }
})

// Auto-expand card on Server Validation Error (422)
watch(
    () => form.errors,
    errors => {
        if (!errors || Object.keys(errors).length === 0) return

        let firstTarget = null

        if (errors.uom_id || errors.track_inventory) {
            isInventoryOpen.value = true
            if (!firstTarget) firstTarget = 'card-inventory'
        }
        if (
            errors.variants ||
            errors.variant_combinations ||
            Object.keys(errors).some(k => k.startsWith('variant_combinations.'))
        ) {
            isVariantOpen.value = true
            if (!firstTarget) firstTarget = 'card-variant'
        }
        if (errors.outlet_prices || Object.keys(errors).some(k => k.includes('outlet_prices'))) {
            isPricingOpen.value = true
            if (!firstTarget) firstTarget = 'card-pricing'
        }
        if (
            errors.recipes ||
            errors.recipe_items ||
            Object.keys(errors).some(k => k.startsWith('recipes.'))
        ) {
            isRecipeOpen.value = true
            if (!firstTarget) firstTarget = 'card-recipe'
        }
        if (
            errors.modifier_groups ||
            errors.modifier_group_ids ||
            Object.keys(errors).some(k => k.startsWith('modifier_groups.'))
        ) {
            isModifierOpen.value = true
            if (!firstTarget) firstTarget = 'card-modifier'
        }

        if (firstTarget) {
            nextTick(() => scrollToElement(firstTarget))
        }
    },
    { deep: true }
)

const buildSubmitPayload = data => {
    const payload = cloneFormSnapshot(data)

    if (!payload.has_variant) {
        if (customizeOutletPrices.value) {
            payload.outlet_prices = Object.keys(outletPriceMap.value)
                .filter(
                    k =>
                        outletPriceMap.value[k] !== undefined &&
                        outletPriceMap.value[k] !== null &&
                        outletPriceMap.value[k] !== ''
                )
                .map(k => ({
                    outlet_id: k,
                    amount: outletPriceMap.value[k],
                }))
        } else {
            payload.outlet_prices = []
        }
        payload.variants = []
        payload.variant_combinations = []
    } else {
        payload.outlet_prices = []
        if (customizeVariantPrices.value) {
            payload.variant_combinations = (payload.variant_combinations || []).map(combo => {
                const key = getComboKey(combo.options)
                const map = variantOutletPriceMap.value[key] || {}
                return {
                    ...combo,
                    outlet_prices: Object.keys(map)
                        .filter(
                            oId => map[oId] !== undefined && map[oId] !== null && map[oId] !== ''
                        )
                        .map(oId => ({ outlet_id: oId, amount: map[oId] })),
                }
            })
        } else {
            payload.variant_combinations = (payload.variant_combinations || []).map(combo => ({
                ...combo,
                price: payload.base_price,
                outlet_prices: [],
            }))
        }
    }

    payload.outlets = Object.keys(outletStatusMap.value).map(k => ({
        outlet_id: k,
        is_enabled: outletStatusMap.value[k],
        is_available: outletStatusMap.value[k],
    }))

    if (Array.isArray(payload.initial_stocks) && payload.initial_stocks.length > 0) {
        payload.initial_stocks = payload.initial_stocks
            .filter(s => outletStatusMap.value[s.outlet_id] !== false)
            .map(s => ({
                outlet_id: s.outlet_id,
                qty:
                    s.initial_stock !== '' && s.initial_stock !== null
                        ? Number(s.initial_stock)
                        : null,
                initial_stock:
                    s.initial_stock !== '' && s.initial_stock !== null
                        ? Number(s.initial_stock)
                        : null,
                purchase_price:
                    s.purchase_price !== '' && s.purchase_price !== null
                        ? Number(s.purchase_price)
                        : null,
                unit_cost:
                    s.purchase_price !== '' && s.purchase_price !== null
                        ? Number(s.purchase_price)
                        : null,
            }))

        const firstStock = payload.initial_stocks[0]
        if (firstStock) {
            payload.initial_stock = firstStock.initial_stock
            payload.purchase_price = firstStock.purchase_price
        }
    }

    // Prepare modifier groups payload
    payload.has_modifier = Boolean(payload.has_modifier)
    if (payload.has_modifier) {
        payload.modifier_groups = (payload.modifier_group_ids || []).map(id => ({
            modifier_group_id: id,
        }))
    } else {
        payload.modifier_groups = []
        payload.modifier_group_ids = []
    }

    // Prepare recipe items (BOM) payload
    payload.has_recipe = Boolean(payload.has_recipe)
    if (payload.has_recipe) {
        payload.recipes = (payload.recipe_items || [])
            .filter(item => item.product_item_id || item.qty)
            .map(item => ({
                product_item_id: item.product_item_id,
                qty: item.qty,
                uom: item.uom,
            }))
    } else {
        payload.recipes = []
    }

    return payload
}

const submit = () => {
    if (isEdit.value && props.product?.id) {
        form.transform(data => ({ ...buildSubmitPayload(data), _method: 'PUT' })).post(
            route('master.products.update', props.product.id),
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => forceClose(),
            }
        )
    } else {
        form.transform(data => applyDraftId(buildSubmitPayload(data))).post(
            route('master.products.store'),
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: page => {
                    if (!page.props.app?.flash?.failed) {
                        onPublished()
                        forceClose()
                    }
                },
            }
        )
    }
}
</script>
