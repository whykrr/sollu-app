<template>
    <ActionBar>
        <template #filters>
            <!-- Date Preset & Range -->
            <FilterPresetDate
                v-model="filterForm.preset"
                v-model:start-date="filterForm.date_from"
                v-model:end-date="filterForm.date_to"
                @change="updateQuery"
            />

            <!-- Status Filter -->
            <FilterDropdown
                v-model="filterForm.status"
                label="Status"
                :options="statusOptions"
                all-option-label="Semua Status"
                @change="updateQuery"
            />

            <!-- Mode Filter -->
            <FilterDropdown
                v-model="filterForm.transfer_mode"
                label="Metode"
                :options="modeOptions"
                all-option-label="Semua Metode"
                @change="updateQuery"
            />

            <!-- From Outlet Filter -->
            <FilterDropdown
                v-if="outletOptions.length > 1 && !selectedOutlet"
                v-model="filterForm.from_outlet_id"
                label="Dari Outlet"
                :options="outletOptions"
                :icon="faStore"
                all-option-label="Semua Asal"
                @change="updateQuery"
            />

            <!-- To Outlet Filter -->
            <FilterDropdown
                v-if="outletOptions.length > 1 && !selectedOutlet"
                v-model="filterForm.to_outlet_id"
                label="Ke Outlet"
                :options="outletOptions"
                :icon="faStore"
                all-option-label="Semua Tujuan"
                @change="updateQuery"
            />
        </template>

        <template #search>
            <FilterSearch
                v-model="filterForm.search"
                placeholder="Cari no. transfer atau item..."
                @clear="updateQuery"
            />
        </template>

        <template #create>
            <div class="flex items-center gap-1.5">
                <ModuleDraftsButton
                    v-if="can('inventory.transfer.create')"
                    document-type="stock_transfer"
                    label="Transfer Stok"
                    :on-resume="draft => $emit('resume-draft', draft)"
                />
                <button
                    v-if="can('inventory.transfer.create')"
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="$emit('create')"
                >
                    <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                    <span>Mutasi Baru</span>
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
import { faPlus, faStore } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import ModuleDraftsButton from '@/Components/UI/ModuleDraftsButton.vue'

defineEmits(['create', 'resume-draft'])

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const { outlets: userOutlets, selectedOutlet, can } = useAuth()
const { getOptions } = useEnum()

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        value: String(store.id),
        label: store.name,
    }))
)

const statusOptions = computed(() =>
    getOptions('StockTransferStatus').filter(opt => opt.value !== 'approved' && opt.value !== 'draft')
)
const modeOptions = computed(() => getOptions('StockTransferMode'))

const filterForm = reactive({
    preset: props.filters?.preset || 'this_month',
    date_from: props.filters?.date_from || '',
    date_to: props.filters?.date_to || '',
    search: props.filters?.search ?? '',
    status: props.filters?.status ?? '',
    transfer_mode: props.filters?.transfer_mode ?? '',
    from_outlet_id: props.filters?.from_outlet_id ? String(props.filters.from_outlet_id) : '',
    to_outlet_id: props.filters?.to_outlet_id ? String(props.filters.to_outlet_id) : '',
})

watch(
    () => props.filters?.status,
    val => {
        filterForm.status = val ?? ''
    }
)

watch(
    () => filterForm.search,
    debounce(() => {
        updateQuery()
    }, 400)
)

const updateQuery = () => {
    const query = {
        ...route().params,
        preset: filterForm.preset !== 'this_month' ? filterForm.preset : undefined,
        date_from: filterForm.date_from || undefined,
        date_to: filterForm.date_to || undefined,
        search: filterForm.search || undefined,
        status: filterForm.status !== '' ? filterForm.status : undefined,
        transfer_mode: filterForm.transfer_mode !== '' ? filterForm.transfer_mode : undefined,
        from_outlet_id: filterForm.from_outlet_id !== '' ? filterForm.from_outlet_id : undefined,
        to_outlet_id: filterForm.to_outlet_id !== '' ? filterForm.to_outlet_id : undefined,
        page: 1,
    }

    router.get(route('inventory.transfers.index'), query, {
        preserveState: true,
        preserveScroll: true,
    })
}
</script>
