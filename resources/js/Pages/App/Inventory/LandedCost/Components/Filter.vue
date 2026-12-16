<template>
    <ActionBar>
        <template #filters>
            <FilterPresetDate
                v-model="filterForm.preset"
                v-model:start-date="filterForm.date_from"
                v-model:end-date="filterForm.date_to"
                @change="updateQuery"
            />
            <FilterDropdown
                v-model="filterForm.allocation_method"
                label="Metode"
                :options="methodOptions"
                all-option-label="Semua Metode"
                @change="updateQuery"
            />
            <FilterDropdown
                v-model="filterForm.status"
                label="Status"
                :options="statusOptions"
                all-option-label="Semua Status"
                @change="updateQuery"
            />
            <FilterDropdown
                v-if="outletOptions.length > 1 && !selectedOutlet"
                v-model="filterForm.outlet_id"
                label="Outlet"
                :options="outletOptions"
                :icon="faStore"
                all-option-label="Semua Outlet"
                @change="updateQuery"
            />
        </template>

        <template #search>
            <FilterSearch
                v-model="filterForm.search"
                placeholder="Cari no. dokumen, vendor, ref tagihan..."
                @clear="updateQuery"
            />
        </template>

        <template #create>
            <div class="flex items-center gap-1.5">
                <ModuleDraftsButton
                    v-if="can($enums.PermissionEnum.PURCHASE_LANDED_COST_CREATE)"
                    document-type="landed_cost"
                    label="Landed Cost"
                    :on-resume="draft => $emit('resume-draft', draft)"
                />
                <button
                    v-if="can($enums.PermissionEnum.PURCHASE_LANDED_COST_CREATE)"
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="$emit('create')"
                >
                    <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                    <span>Tambah Biaya</span>
                </button>
            </div>
        </template>
    </ActionBar>
</template>

<script setup>
import { computed, reactive, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { debounce } from 'lodash'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPlus, faStore } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import ModuleDraftsButton from '@/Components/UI/ModuleDraftsButton.vue'

const props = defineProps({
    filters: { type: Object, default: () => ({}) },
    outlets: { type: Array, default: () => [] },
})
defineEmits(['create', 'resume-draft'])

const { selectedOutlet, can } = useAuth()
const { getOptions } = useEnum()

const outletOptions = computed(() =>
    (props.outlets || []).map(o => ({ value: String(o.id), label: o.name }))
)
const methodOptions = computed(() => getOptions('LandedCostAllocationMethod'))
const statusOptions = computed(() => getOptions('LandedCostStatus').filter(opt => opt.value !== 'draft'))

const filterForm = reactive({
    preset: props.filters?.preset || 'this_month',
    date_from: props.filters?.date_from || '',
    date_to: props.filters?.date_to || '',
    allocation_method: props.filters?.allocation_method || '',
    status: props.filters?.status || '',
    outlet_id: props.filters?.outlet_id ? String(props.filters.outlet_id) : '',
    search: props.filters?.search || '',
})

watch(
    () => filterForm.search,
    debounce(() => updateQuery(), 400)
)

const updateQuery = () => {
    router.get(
        route('inventory.landed-costs.index'),
        {
            ...route().params,
            preset: filterForm.preset !== 'this_month' ? filterForm.preset : undefined,
            date_from: filterForm.date_from || undefined,
            date_to: filterForm.date_to || undefined,
            allocation_method: filterForm.allocation_method || undefined,
            status: filterForm.status || undefined,
            outlet_id: filterForm.outlet_id || undefined,
            search: filterForm.search || undefined,
            page: 1,
        },
        { preserveState: true, preserveScroll: true }
    )
}
</script>
