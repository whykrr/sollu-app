<template>
    <ActionBar>
        <template #filters>
            <FilterDropdown
                v-if="outletOptions.length > 1 && !selectedOutlet"
                v-model="formFilters.outlet"
                label="Outlet"
                :options="outletOptions"
                :icon="faStore"
                all-option-label="Semua Outlet"
                :searchable="true"
                @change="applyFilters"
            />
            <FilterPresetDate
                v-model="formFilters.period"
                v-model:start-date="formFilters.start_date"
                v-model:end-date="formFilters.end_date"
                @change="handleDateChange"
            />
            <FilterSegmented
                :model-value="tab"
                :options="tabOptions"
                @update:model-value="handleTabChange"
            />
        </template>

        <template #tools>
            <ActionsDropdown label="Opsi" :items="actionItems" />
        </template>
    </ActionBar>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { faFileCsv, faFilePdf, faStore } from '@fortawesome/free-solid-svg-icons'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterSegmented from '@/Components/UI/Filter/FilterSegmented.vue'
import ActionsDropdown from '@/Components/UI/ActionsDropdown.vue'
import { useAuth } from '@/Composable/useAuth'

const props = defineProps({
    tab: {
        type: String,
        default: 'daily',
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const emit = defineEmits(['update:tab'])

const tabOptions = [
    { value: 'daily', label: 'Penjualan Harian' },
    { value: 'payment', label: 'Metode Pembayaran' },
]

const { outlets: userOutlets, selectedOutlet } = useAuth()

const outletOptions = computed(() => {
    if (!userOutlets.value || !Array.isArray(userOutlets.value)) return []
    return userOutlets.value.map(store => ({
        value: store.id,
        label: store.name,
    }))
})

const formFilters = ref({
    outlet: props.filters?.outlet ?? '',
    period: props.filters?.period ?? 'this_month',
    start_date: props.filters?.start_date ?? '',
    end_date: props.filters?.end_date ?? '',
})

watch(
    () => props.filters,
    newFilters => {
        if (newFilters) {
            formFilters.value.outlet = newFilters.outlet ?? ''
            formFilters.value.period = newFilters.period ?? 'this_month'
            formFilters.value.start_date = newFilters.start_date ?? ''
            formFilters.value.end_date = newFilters.end_date ?? ''
        }
    },
    { deep: true }
)

const buildParams = (overrides = {}) => ({
    ...(route().params || {}),
    outlet: formFilters.value.outlet || undefined,
    period: formFilters.value.period || undefined,
    start_date: formFilters.value.start_date || undefined,
    end_date: formFilters.value.end_date || undefined,
    tab: props.tab || 'daily',
    page: 1,
    ...overrides,
})

const applyFilters = (overrides = {}) => {
    router.get(route('reports.sales.index'), buildParams(overrides), {
        preserveState: true,
        preserveScroll: true,
    })
}

const handleTabChange = nextTab => {
    if (nextTab === props.tab) return
    emit('update:tab', nextTab)
    applyFilters({
        tab: nextTab,
        sort: undefined,
        direction: undefined,
        page: 1,
    })
}

const handleDateChange = range => {
    formFilters.value.period = range.preset
    formFilters.value.start_date = range.startDate
    formFilters.value.end_date = range.endDate
    applyFilters()
}

const exportPdf = () => {
    router.post(route('reports.sales.export.pdf'), formFilters.value, {
        preserveScroll: true,
        preserveState: true,
    })
}

const exportCsv = () => {
    router.post(route('reports.sales.export.csv'), formFilters.value, {
        preserveScroll: true,
        preserveState: true,
    })
}

const actionItems = computed(() => [
    {
        label: 'Ekspor PDF',
        icon: faFilePdf,
        handler: exportPdf,
    },
    {
        label: 'Ekspor CSV',
        icon: faFileCsv,
        handler: exportCsv,
    },
])
</script>
