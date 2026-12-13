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
            <FilterDropdown
                v-model="formFilters.channel"
                label="Channel"
                :options="channelOptions"
                :icon="faLayerGroup"
                all-option-label="Semua Channel"
                @change="applyFilters"
            />
            <FilterDropdown
                v-model="formFilters.include_cash_flow"
                label="Arus Kas"
                :options="cashFlowModeOptions"
                :icon="faSliders"
                :show-all-option="false"
                @change="applyFilters"
            />
            <FilterSegmented
                :model-value="tab"
                :options="tabOptions"
                @update:model-value="handleTabChange"
            />
        </template>

        <template #tools>
            <ActionsDropdown
                v-can="$enums.PermissionEnum.REPORT_EXPORT"
                label="Opsi"
                :items="actionItems"
            />
        </template>
    </ActionBar>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import {
    faFileExcel,
    faFilePdf,
    faLayerGroup,
    faSliders,
    faStore,
} from '@fortawesome/free-solid-svg-icons'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterSegmented from '@/Components/UI/Filter/FilterSegmented.vue'
import ActionsDropdown from '@/Components/UI/ActionsDropdown.vue'
import { useAuth } from '@/Composable/useAuth'

const props = defineProps({
    tab: {
        type: String,
        default: 'statement',
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const emit = defineEmits(['update:tab'])

const tabOptions = [
    { value: 'statement', label: 'Laba Rugi' },
    { value: 'daily', label: 'Tren Harian' },
    { value: 'category', label: 'Kategori Produk' },
]

const channelOptions = [
    { value: 'pos', label: 'Kasir POS' },
    { value: 'wholesale', label: 'Faktur Penjualan' },
]

const cashFlowModeOptions = [
    { value: '1', label: 'Lengkap (+ Arus Kas)' },
    { value: '0', label: 'Gross Mode (Tanpa Arus Kas)' },
]

const { outlets: userOutlets, selectedOutlet } = useAuth()

const outletOptions = computed(() => {
    if (!userOutlets.value || !Array.isArray(userOutlets.value)) return []
    return userOutlets.value.map(store => ({
        value: store.id,
        label: store.name,
    }))
})

const normalizeBoolStr = val =>
    val === false || val === '0' || val === 0 || val === 'false' ? '0' : '1'

const formFilters = ref({
    outlet: props.filters?.outlet ?? '',
    period: props.filters?.period ?? 'this_month',
    start_date: props.filters?.start_date ?? '',
    end_date: props.filters?.end_date ?? '',
    channel: props.filters?.channel ?? '',
    include_cash_flow: normalizeBoolStr(props.filters?.include_cash_flow ?? true),
})

watch(
    () => props.filters,
    newFilters => {
        if (newFilters) {
            formFilters.value.outlet = newFilters.outlet ?? ''
            formFilters.value.period = newFilters.period ?? 'this_month'
            formFilters.value.start_date = newFilters.start_date ?? ''
            formFilters.value.end_date = newFilters.end_date ?? ''
            formFilters.value.channel = newFilters.channel ?? ''
            formFilters.value.include_cash_flow = normalizeBoolStr(
                newFilters.include_cash_flow ?? true
            )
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
    channel: formFilters.value.channel || undefined,
    include_cash_flow: formFilters.value.include_cash_flow,
    tab: props.tab || 'statement',
    page: 1,
    ...overrides,
})

const applyFilters = (overrides = {}) => {
    router.get(route('reports.profit-loss.index'), buildParams(overrides), {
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

const exportPayload = () => ({
    outlet: formFilters.value.outlet || undefined,
    period: formFilters.value.period || undefined,
    start_date: formFilters.value.start_date || undefined,
    end_date: formFilters.value.end_date || undefined,
    channel: formFilters.value.channel || undefined,
    include_cash_flow: formFilters.value.include_cash_flow,
})

const exportPdf = () => {
    router.post(route('reports.profit-loss.export.pdf'), exportPayload(), {
        preserveScroll: true,
        preserveState: true,
    })
}

const exportCsv = () => {
    router.post(route('reports.profit-loss.export.csv'), exportPayload(), {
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
        label: 'Ekspor Excel (.xlsx)',
        icon: faFileExcel,
        handler: exportCsv,
    },
])
</script>
