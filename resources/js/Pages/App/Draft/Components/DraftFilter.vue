<template>
    <div class="space-y-2">
        <!-- Segmented Tabs: Draf Saya | Diserahkan | Draf Tim -->
        <div
            class="inline-flex flex-wrap items-center gap-1 rounded-lg bg-slate-100 p-1 border border-slate-200/70"
            role="tablist"
            aria-label="Kategori draf dokumen"
        >
            <button
                v-for="tab in tabs"
                :key="tab.value"
                type="button"
                role="tab"
                :aria-selected="activeTab === tab.value ? 'true' : 'false'"
                class="px-3 py-1.5 rounded-md text-xs font-semibold inline-flex items-center gap-1.5 transition-colors cursor-pointer"
                :class="
                    activeTab === tab.value
                        ? 'bg-white text-slate-900 border border-slate-200/80'
                        : 'text-slate-600 hover:text-slate-900'
                "
                @click="emit('change-tab', tab.value)"
            >
                <span>{{ tab.label }}</span>
                <span
                    class="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full text-[10px] font-bold"
                    :class="
                        activeTab === tab.value
                            ? 'bg-main text-white'
                            : 'bg-slate-200 text-slate-700'
                    "
                >
                    {{ tab.count }}
                </span>
            </button>
        </div>

        <FilterBar>
            <div class="flex flex-wrap items-center gap-2 w-full">
                <div class="flex-1 min-w-[200px]">
                    <FilterSearch
                        v-model="localSearch"
                        placeholder="Cari judul draf atau catatan serah terima..."
                        width-class="w-full"
                        @clear="emitFilter"
                    />
                </div>

                <FilterDropdown
                    v-model="localDocType"
                    label="Tipe Dokumen"
                    :options="documentTypeOptions"
                    all-option-label="Semua Tipe"
                    @change="emitFilter"
                />

                <FilterDropdown
                    v-if="outlets.length > 0"
                    v-model="localOutletId"
                    label="Outlet"
                    :options="outletOptions"
                    all-option-label="Semua Outlet"
                    @change="emitFilter"
                />

                <button
                    v-if="hasActiveFilters"
                    type="button"
                    class="btn btn-flat btn-sm h-[30px] text-xs cursor-pointer"
                    @click="resetFilters"
                >
                    Reset
                </button>
            </div>
        </FilterBar>
    </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import FilterBar from '@/Components/UI/Filter/FilterBar.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'

const props = defineProps({
    filters: { type: Object, required: true },
    counts: { type: Object, required: true },
    outlets: { type: Array, default: () => [] },
    documentTypes: { type: Array, default: () => [] },
    canManageTeam: { type: Boolean, default: false },
})

const emit = defineEmits(['update', 'change-tab'])

const activeTab = computed(() => props.filters.tab || 'mine')
const localSearch = ref(props.filters.search || '')
const localDocType = ref(props.filters.document_type || '')
const localOutletId = ref(props.filters.outlet_id || '')

watch(
    () => props.filters,
    next => {
        localSearch.value = next.search || ''
        localDocType.value = next.document_type || ''
        localOutletId.value = next.outlet_id || ''
    },
    { deep: true }
)

let searchDebounce = null
watch(localSearch, (next, prev) => {
    if (next === prev || next === (props.filters.search || '')) return
    if (searchDebounce) clearTimeout(searchDebounce)
    searchDebounce = setTimeout(() => emitFilter(), 400)
})

const tabs = computed(() => {
    const list = [
        { value: 'mine', label: 'Draf Saya', count: Number(props.counts.total_mine ?? 0) },
        {
            value: 'handed_over',
            label: 'Diserahkan',
            count: Number(props.counts.total_handed_over ?? 0),
        },
    ]
    if (props.canManageTeam) {
        list.push({
            value: 'team',
            label: 'Draf Tim',
            count: Number(props.counts.total_team ?? 0),
        })
    }
    return list
})

const documentTypeOptions = computed(() =>
    props.documentTypes.map(t => ({ value: t.value, label: t.label }))
)

const outletOptions = computed(() => props.outlets.map(o => ({ value: o.id, label: o.name })))

const hasActiveFilters = computed(() =>
    Boolean(localSearch.value || localDocType.value || localOutletId.value)
)

const emitFilter = () => {
    emit('update', {
        search: localSearch.value || undefined,
        document_type: localDocType.value || undefined,
        outlet_id: localOutletId.value || undefined,
        page: 1,
    })
}

const resetFilters = () => {
    localSearch.value = ''
    localDocType.value = ''
    localOutletId.value = ''
    emitFilter()
}
</script>
