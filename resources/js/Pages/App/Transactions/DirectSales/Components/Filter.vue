<template>
    <div class="space-y-3">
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
                    label="Tipe Order"
                    :options="typeOptions"
                    all-option-label="Semua Tipe"
                    @change="updateQuery"
                />
            </template>

            <template #search>
                <FilterSearch
                    v-model="filterForm.search"
                    placeholder="Cari no. transaksi, kasir, atau pelanggan..."
                    @clear="updateQuery"
                />
            </template>
        </ActionBar>

        <div class="flex items-center">
            <FilterSegmented
                :model-value="filterForm.status"
                :options="statusOptions"
                @update:model-value="onStatusChanged"
            />
        </div>
    </div>
</template>

<script setup>
import { reactive, computed, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import debounce from 'lodash/debounce'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import FilterSegmented from '@/Components/UI/Filter/FilterSegmented.vue'
import { useEnum } from '@/Composable/useEnum.js'

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const { getOptions } = useEnum()

const posTypeValues = ['walk_in', 'dine_in', 'take_away']

const typeOptions = computed(() => {
    const opts = getOptions('TransactionTypeEnum').filter(opt => posTypeValues.includes(opt.value))
    if (opts.length > 0) return opts
    return [
        { value: 'walk_in', label: 'Walk-In' },
        { value: 'dine_in', label: 'Dine In' },
        { value: 'take_away', label: 'Take Away' },
    ]
})

const statusOptions = [
    { value: '', label: 'Semua Status' },
    { value: 'completed', label: 'Selesai' },
    { value: 'void', label: 'Void' },
    { value: 'cancelled', label: 'Dibatalkan' },
]

const filterForm = reactive({
    search: props.filters.search || '',
    preset: props.filters.preset || 'this_month',
    type: props.filters.type || '',
    status: props.filters.status || '',
    start_date: props.filters.start_date || '',
    end_date: props.filters.end_date || '',
    sort: props.filters.sort || '',
    direction: props.filters.direction || '',
})

const onStatusChanged = val => {
    filterForm.status = val
    updateQuery()
}

watch(
    () => filterForm.search,
    debounce(() => {
        updateQuery()
    }, 400)
)

const updateQuery = () => {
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

    router.get(location.pathname, query, {
        preserveState: true,
        preserveScroll: true,
    })
}
</script>
