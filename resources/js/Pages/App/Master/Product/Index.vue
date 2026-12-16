<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Produk Barang"
                description="Kelola data produk barang fisik, stok, varian, dan harga jual"
            />
        </template>

        <template #filter>
            <ProductFilter
                :filters="activeFilters"
                :categories="categories"
                :view-mode="viewMode"
                :is-transfer-running="isTransferRunning"
                @update:view-mode="setViewMode"
                @open-import="showImportModal = true"
                @create="openCreate"
                @resume-draft="openDraftForm"
            />
        </template>

        <!-- Table View -->
        <Table
            v-if="viewMode === 'table'"
            :headers="headers"
            :data="products.data"
            :sort="typeof activeFilters.sort === 'string' ? activeFilters.sort : 'created_at'"
            :sort-direction="
                typeof activeFilters.direction === 'string' ? activeFilters.direction : 'desc'
            "
            :action="true"
            @row-click="openEdit"
        >
            <template #image="{ row }">
                <img
                    v-if="row.cover_image_url"
                    :src="row.cover_image_url"
                    class="w-10 h-10 object-cover rounded-lg border border-slate-200"
                    alt="Product thumbnail"
                />
                <div
                    v-else
                    class="w-10 h-10 bg-slate-100 rounded-lg flex items-center justify-center text-slate-400 border border-slate-200"
                >
                    <FontAwesomeIcon :icon="faImage" class="text-sm" />
                </div>
            </template>
            <template #code="{ row }">
                {{ row.code || '-' }}
            </template>
            <template #type="{ row }">
                <span v-if="row.product_type === 'service'" class="badge badge-info">Layanan</span>
                <span v-else-if="row.product_type === 'bundle'" class="badge badge-warning"
                    >Bundle</span
                >
                <span v-else class="badge badge-neutral-400">Barang</span>
            </template>
            <template #category="{ row }">
                {{ row.category?.name || '-' }}
            </template>
            <template #base_price="{ row }">
                {{ getBasePrice(row) }}
            </template>
            <template #status="{ row }">
                <span v-if="row.is_show" class="badge badge-success">Aktif</span>
                <span v-else class="badge badge-neutral-500">Non-Aktif</span>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1 justify-end">
                    <button
                        class="btn btn-flat btn-sm"
                        title="Ubah Produk"
                        @click.stop="openEdit(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                    </button>
                    <button
                        class="btn btn-flat btn-sm text-danger"
                        title="Hapus"
                        @click.stop="archiveProduct(row.id)"
                    >
                        <FontAwesomeIcon :icon="faTrash" />
                    </button>
                </div>
            </template>
        </Table>

        <!-- Grid View (Cards) -->
        <DataGrid v-else :data="products.data">
            <template #default="{ row }">
                <ProductCard
                    :product="row"
                    :active-outlet-id="activeOutletId"
                    @click="openEdit(row)"
                    @edit="openEdit(row)"
                    @archive="archiveProduct"
                />
            </template>
        </DataGrid>

        <template #footer>
            <Pagination :meta="products.meta || products" />
        </template>

        <ImportCsvModal
            :show="showImportModal"
            module-name="Produk"
            :template-url="route('master.products.importTemplate')"
            :import-url="route('master.products.import')"
            note="Catatan Impor Ulang: Jika produk atau varian yang diimpor sudah terdaftar dan sudah memiliki stok di suatu outlet, kolom Stok Awal pada outlet tersebut dan Harga Beli akan diabaikan secara otomatis agar saldo stok tidak berubah."
            @close="showImportModal = false"
        />
    </MainPage>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { router } from '@inertiajs/vue3'
import MainPage from '@/Components/UI/MainPage.vue'
import Table from '@/Components/Tables/Table.vue'
import DataGrid from '@/Components/DataGrid/DataGrid.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPencil, faTrash, faImage } from '@fortawesome/free-solid-svg-icons'
import ProductFilter from './Components/ProductFilter.vue'
import ProductCard from './Components/ProductCard.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import { usePopUpStore } from '@/store/popup'
import CreateEdit from './CreateEdit.vue'
import ImportCsvModal from '@/Components/Modals/ImportCsvModal.vue'
import { useModalStore } from '@/store/notification.js'
import { useAuth } from '@/Composable/useAuth'
import { useProductTransferLock } from '@/Composable/useProductTransferLock'
import { useMasterFormOptionsCache } from '@/Composable/useMasterFormOptionsCache'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'
import axios from 'axios'

const VIEW_MODE_KEY = 'sollu_product_view_mode'

const getInitialViewMode = () => {
    if (typeof window === 'undefined') return 'table'
    const saved = localStorage.getItem(VIEW_MODE_KEY)
    if (saved === 'table' || saved === 'grid') return saved
    return window.innerWidth < 768 ? 'grid' : 'table'
}

const viewMode = ref(getInitialViewMode())

const setViewMode = mode => {
    viewMode.value = mode
    if (typeof window !== 'undefined') {
        localStorage.setItem(VIEW_MODE_KEY, mode)
    }
}

const handleResize = () => {
    if (!localStorage.getItem(VIEW_MODE_KEY)) {
        viewMode.value = window.innerWidth < 768 ? 'grid' : 'table'
    }
}

onMounted(() => {
    window.addEventListener('resize', handleResize)
})

onBeforeUnmount(() => {
    window.removeEventListener('resize', handleResize)
})

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { selectedOutlet } = useAuth()

const props = defineProps({
    products: {
        type: Object,
        default: () => ({}),
    },
    params: {
        type: Object,
        default: () => ({}),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
    categories: {
        type: Array,
        default: () => [],
    },
    activeTransferJob: {
        type: Object,
        default: null,
    },
})

const { isTransferRunning } = useProductTransferLock(
    () => props.activeTransferJob,
    ['products', 'activeTransferJob']
)

const activeFilters = computed(() => {
    if (props.params && typeof props.params === 'object' && !Array.isArray(props.params)) {
        return props.params
    }
    if (props.filters && typeof props.filters === 'object' && !Array.isArray(props.filters)) {
        return props.filters
    }
    return {}
})

const headers = [
    { label: 'Foto', field: 'image', slot: 'image', sortable: false },
    { label: 'Kode', field: 'code', slot: 'code', sortable: true },
    { label: 'Nama Produk', field: 'name', sortable: true },
    { label: 'Kategori', field: 'category', slot: 'category', sortable: false },
    {
        label: 'Harga Jual',
        field: 'base_price',
        slot: 'base_price',
        sortable: false,
    },
    { label: 'Status', field: 'is_show', slot: 'status', sortable: false },
]

const showImportModal = ref(false)

const activeOutletId = computed(() => {
    return props.params?.outlet || selectedOutlet.value?.id || null
})

const getBasePrice = product => {
    if (!product.prices || product.prices.length === 0) return '-'

    let price = null
    if (activeOutletId.value) {
        price = product.prices.find(p => p.outlet_id === activeOutletId.value)
    }
    if (!price) {
        price = product.prices.find(p => !p.outlet_id)
    }
    if (!price) {
        price = product.prices[0]
    }

    return price
        ? new Intl.NumberFormat('id-ID', {
              style: 'currency',
              currency: 'IDR',
          }).format(price.amount)
        : '-'
}

const archiveProduct = id => {
    modalStore.confirm({
        title: 'Hapus Produk Barang Ini?',
        type: 'danger',
        message: 'Data produk barang akan dipindahkan ke sampah dan dapat dipulihkan kapan saja.',
        confirmText: 'Ya, Pindahkan ke Sampah',
        cancelText: 'Batal',
        onConfirm: () => {
            router.delete(route('master.products.destroy', id))
        },
    })
}

const {
    options: cachedFormOptions,
    isLoaded: isFormOptionsLoaded,
    loadOptions: loadFormOptions,
    syncCategories,
    appendCategory,
} = useMasterFormOptionsCache()

watch(
    () => props.categories,
    newCategories => {
        if (Array.isArray(newCategories) && newCategories.length > 0 && isFormOptionsLoaded.value) {
            cachedFormOptions.value = {
                ...cachedFormOptions.value,
                categories: newCategories
                    .map(c => ({ id: c.id ?? c.value, name: c.name ?? c.label }))
                    .sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''))),
            }
        }
    }
)

const fetchProductFormOptions = () => loadFormOptions(route('master.products.formOptions'))

const mapFormOptionProps = data => ({
    categories: data?.categories || [],
    outlets: data?.outlets || [],
    uoms: data?.uoms || [],
    modifierGroups: data?.modifierGroups || [],
    rawMaterials: data?.rawMaterials || [],
})

// Drawer configurations for Popup
const openCreate = () => {
    syncCategories(props.categories)
    const needsOptions = !isFormOptionsLoaded.value

    popUpStore.open({
        title: 'Tambah Produk Barang',
        size: 'xl',
        component: CreateEdit,
        requestKey: 'product:create',
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Data Produk',
        props: {
            editMode: false,
            targetStepId: 'basic',
            ...mapFormOptionProps(cachedFormOptions.value),
        },
        events: {
            'category-created': appendCategory,
        },
        loader: needsOptions
            ? async () => {
                  const data = await fetchProductFormOptions()
                  return { props: mapFormOptionProps(data) }
              }
            : undefined,
    })
}

const openDraftForm = draft => {
    syncCategories(props.categories)
    const needsOptions = !isFormOptionsLoaded.value

    popUpStore.open({
        title: 'Lanjutkan Draf Produk Barang',
        subTitle: draft?.title || undefined,
        size: 'xl',
        component: CreateEdit,
        requestKey: `product:draft:${draft?.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Data Produk',
        props: {
            editMode: false,
            initialDraft: draft,
            targetStepId: 'basic',
            ...mapFormOptionProps(cachedFormOptions.value),
        },
        events: {
            'category-created': appendCategory,
        },
        loader: needsOptions
            ? async () => {
                  const data = await fetchProductFormOptions()
                  return { props: mapFormOptionProps(data) }
              }
            : undefined,
    })
}

useModuleDraftResume({
    documentType: 'product',
    onOpenDraft: openDraftForm,
})

const openEdit = (row, targetStepId = 'basic') => {
    syncCategories(props.categories)
    popUpStore.open({
        title: `${row.name}`,
        subTitle: row.code ? `#${row.code}` : undefined,
        size: 'xl',
        component: CreateEdit,
        requestKey: `product:edit:${row.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Data Produk',
        props: {
            editMode: true,
            targetStepId: typeof targetStepId === 'string' ? targetStepId : 'basic',
            product: null,
            ...mapFormOptionProps(cachedFormOptions.value),
        },
        events: {
            'category-created': appendCategory,
        },
        loader: async ({ signal }) => {
            const [optionsData, productRes] = await Promise.all([
                isFormOptionsLoaded.value
                    ? Promise.resolve(cachedFormOptions.value)
                    : fetchProductFormOptions(),
                axios.get(route('master.products.show', row.id), { signal }),
            ])

            return {
                props: {
                    ...mapFormOptionProps(optionsData),
                    product: productRes.data.data,
                },
            }
        },
    })
}
</script>
