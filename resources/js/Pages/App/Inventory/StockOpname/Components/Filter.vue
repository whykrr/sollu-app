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
                placeholder="Cari no. opname..."
                @clear="updateQuery"
            />
        </template>

        <template #tools>
            <ActionsDropdown v-if="toolItems.length > 0" label="Opsi" :items="toolItems" />
        </template>

        <template #create>
            <div class="flex items-center gap-1.5">
                <ModuleDraftsButton
                    v-if="
                        opnameMode === 'quick' &&
                        can($enums.PermissionEnum.INVENTORY_OPNAME_CREATE)
                    "
                    document-type="stock_opname"
                    label="Stok Opname"
                    :on-resume="draft => $emit('resume-draft', draft)"
                />
                <button
                    v-if="can($enums.PermissionEnum.INVENTORY_OPNAME_CREATE)"
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="$emit('create')"
                >
                    <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                    <span>{{
                        opnameMode === 'managed' ? 'Mulai Sesi Opname' : 'Buat Opname Cepat'
                    }}</span>
                </button>
            </div>
        </template>
    </ActionBar>
</template>

<script setup>
import { reactive, watch, computed } from 'vue'
import { router } from '@inertiajs/vue3'
import { debounce } from 'lodash'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faLock, faPlus, faStore } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import ActionsDropdown from '@/Components/UI/ActionsDropdown.vue'
import ModuleDraftsButton from '@/Components/UI/ModuleDraftsButton.vue'

const emit = defineEmits(['create', 'freeze', 'resume-draft'])

const props = defineProps({
    filters: { type: Object, default: () => ({}) },
    opnameMode: { type: String, default: 'quick' },
})

const { outlets: userOutlets, selectedOutlet, can } = useAuth()
const { getOptions } = useEnum()

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        value: String(store.id),
        label: store.name,
    }))
)

const statusOptions = computed(() => getOptions('StockOpnameStatus'))

const toolItems = computed(() => {
    const items = []
    if (can('inventory.opname.validate') || can('inventory.adjust.validate')) {
        items.push({
            label: 'Kelola Pembekuan Stok',
            description: 'Kunci atau buka pergerakan stok per outlet',
            icon: faLock,
            action: () => emit('freeze'),
        })
    }
    return items
})

const filterForm = reactive({
    search: props.filters?.search ?? '',
    preset: props.filters?.preset ?? 'this_month',
    status: props.filters?.status ?? '',
    outlet_id: props.filters?.outlet_id ? String(props.filters.outlet_id) : '',
    date_from: props.filters?.date_from ?? '',
    date_to: props.filters?.date_to ?? '',
})

watch(
    () => filterForm.search,
    debounce(() => updateQuery(), 450)
)

const updateQuery = () => {
    const query = {
        ...route().params,
        search: filterForm.search || undefined,
        preset: filterForm.preset !== 'this_month' ? filterForm.preset : undefined,
        status: filterForm.status !== '' ? filterForm.status : undefined,
        outlet_id: filterForm.outlet_id !== '' ? filterForm.outlet_id : undefined,
        date_from: filterForm.date_from !== '' ? filterForm.date_from : undefined,
        date_to: filterForm.date_to !== '' ? filterForm.date_to : undefined,
        page: 1,
    }

    router.get(route('inventory.opnames.index'), query, {
        preserveState: true,
        preserveScroll: true,
    })
}
</script>
