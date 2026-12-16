<template>
    <div class="space-y-2">
        <ActionBar>
            <template #filters>
                <FilterPresetDate
                    v-model="filterForm.preset"
                    v-model:start-date="filterForm.start_date"
                    v-model:end-date="filterForm.end_date"
                    @change="updateQuery"
                />

                <FilterDropdown
                    v-model="filterForm.type"
                    label="Tipe"
                    :options="typeOptions"
                    all-option-label="Semua Tipe"
                    @change="updateQuery"
                />

                <FilterDropdown
                    v-model="filterForm.source"
                    label="Sumber"
                    :options="sourceOptions"
                    all-option-label="Semua Sumber"
                    @change="updateQuery"
                />

                <FilterDropdown
                    v-model="filterForm.cash_category_id"
                    label="Kategori"
                    :options="categoryOptions"
                    all-option-label="Semua Kategori"
                    @change="updateQuery"
                />

                <FilterDropdown
                    v-model="filterForm.status"
                    label="Status"
                    :options="statusOptions"
                    all-option-label="Semua Status"
                    @change="updateQuery"
                />
            </template>

            <template #search>
                <FilterSearch
                    v-model="filterForm.search"
                    placeholder="Cari no. bukti, kategori, atau keterangan..."
                    @clear="updateQuery"
                />
            </template>

            <template #tools>
                <button
                    v-can="$enums.PermissionEnum?.CASH_FLOW_CATEGORY_MANAGE"
                    type="button"
                    class="btn btn-flat btn-sm h-[30px] border border-slate-200 inline-flex items-center gap-1.5 text-xs whitespace-nowrap cursor-pointer"
                    @click="$emit('manage-categories')"
                >
                    <FontAwesomeIcon :icon="faTags" class="text-xs text-slate-500" />
                    <span class="hidden sm:inline">Kategori</span>
                </button>

                <ExportDropdown
                    v-can="$enums.PermissionEnum?.CASH_FLOW_VIEW"
                    label="Ekspor"
                    :items="exportItems"
                />
            </template>

            <template #create>
                <div class="flex items-center gap-1.5">
                    <ModuleDraftsButton
                        v-can="$enums.PermissionEnum?.CASH_FLOW_CREATE"
                        document-type="cash_flow"
                        label="Kas & Arus Kas"
                        :on-resume="draft => $emit('resume-draft', draft)"
                    />
                    <button
                        v-can="$enums.PermissionEnum?.CASH_FLOW_CREATE"
                        type="button"
                        class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer"
                        @click="$emit('create')"
                    >
                        <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                        <span>Catat Kas</span>
                    </button>
                </div>
            </template>
        </ActionBar>
    </div>
</template>

<script setup>
import { computed, reactive, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import debounce from 'lodash/debounce'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFileExcel, faPlus, faTags } from '@fortawesome/free-solid-svg-icons'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import ExportDropdown from '@/Components/UI/ExportDropdown.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import ModuleDraftsButton from '@/Components/UI/ModuleDraftsButton.vue'

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
    categories: {
        type: Array,
        default: () => [],
    },
})

defineEmits(['create', 'manage-categories', 'resume-draft'])

const typeOptions = [
    { value: 'cash_in', label: 'Kas Masuk' },
    { value: 'cash_out', label: 'Kas Keluar' },
]

const sourceOptions = [
    { value: 'manual', label: 'Input Manual' },
    { value: 'shift_cash_log', label: 'Mutasi Shift Kasir' },
    { value: 'shift_deposit', label: 'Setoran Tutup Shift' },
]

const statusOptions = [
    { value: 'posted', label: 'Tercatat' },
    { value: 'pending_approval', label: 'Menunggu Persetujuan' },
    { value: 'rejected', label: 'Ditolak' },
    { value: 'void', label: 'Void' },
]

const categoryOptions = computed(() =>
    props.categories.map(c => ({
        value: c.id,
        label: `${c.name} (${c.type === 'cash_in' ? 'Masuk' : 'Keluar'})`,
    }))
)

const filterForm = reactive({
    search: props.filters.search || '',
    preset: props.filters.preset || 'this_month',
    type: props.filters.type || '',
    source: props.filters.source || '',
    cash_category_id: props.filters.cash_category_id || '',
    status: props.filters.status || '',
    start_date: props.filters.start_date || '',
    end_date: props.filters.end_date || '',
    sort: props.filters.sort || '',
    direction: props.filters.direction || '',
})

const buildCleanQuery = () => {
    const query = {
        ...route().params,
        ...filterForm,
        page: 1,
    }
    if (query.preset === 'this_month') {
        delete query.preset
    }
    Object.keys(query).forEach(key => {
        if (query[key] === '' || query[key] === null || query[key] === undefined) {
            delete query[key]
        }
    })
    return query
}

const exportItems = [
    {
        label: 'Ekspor Excel (.xlsx)',
        icon: faFileExcel,
        action: () => {
            router.get(route('transactions.cash-flows.export'), buildCleanQuery(), {
                preserveState: true,
                preserveScroll: true,
            })
        },
    },
]

watch(
    () => filterForm.search,
    debounce(() => {
        updateQuery()
    }, 450)
)

const updateQuery = () => {
    router.get(location.pathname, buildCleanQuery(), {
        preserveState: true,
        preserveScroll: true,
    })
}
</script>
