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
                v-model="filterForm.conversion_kind"
                label="Tipe Konversi"
                :options="conversionKindOptions"
                all-option-label="Semua Tipe"
                @change="updateQuery"
            />

            <FilterDropdown
                v-if="allowCrossOutlet"
                v-model="filterForm.scope"
                label="Lokasi"
                :options="scopeOptions"
                all-option-label="Semua Lokasi"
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
                placeholder="Cari no. konversi..."
                @clear="updateQuery"
            />
        </template>

        <template #tools>
            <ActionsDropdown v-if="toolItems.length > 0" label="Opsi" :items="toolItems" />
        </template>

        <template #create>
            <div class="flex items-center gap-1.5">
                <ModuleDraftsButton
                    v-if="can($enums.PermissionEnum.INVENTORY_CONVERSION_CREATE)"
                    document-type="stock_conversion"
                    label="Konversi Stok"
                    :on-resume="draft => $emit('resume-draft', draft)"
                />
                <button
                    v-if="can($enums.PermissionEnum.INVENTORY_CONVERSION_CREATE)"
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="$emit('create')"
                >
                    <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                    <span>Konversi Baru</span>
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
import { faArrowsRotate, faLock, faPlus, faStore } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterPresetDate from '@/Components/UI/Filter/FilterPresetDate.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import ActionsDropdown from '@/Components/UI/ActionsDropdown.vue'
import ModuleDraftsButton from '@/Components/UI/ModuleDraftsButton.vue'

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
    allowCrossOutlet: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['create', 'templates', 'freeze', 'resume-draft'])

const { outlets: userOutlets, selectedOutlet, can } = useAuth()
const { getOptions, enums } = useEnum()

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        value: String(store.id),
        label: store.name,
    }))
)

const statusOptions = computed(() => getOptions('StockConversionStatus').filter(opt => opt.value !== 'draft'))
const conversionKindOptions = computed(() => getOptions('StockConversionType'))

const scopeOptions = [
    { value: 'intra', label: 'Dalam Outlet' },
    { value: 'cross_outlet', label: 'Lintas Outlet' },
]

const toolItems = computed(() => {
    const items = [
        {
            label: 'Template Rasio Konversi',
            description: 'Kelola preset rasio pecah/gabung barang',
            icon: faArrowsRotate,
            action: () => emit('templates'),
        },
    ]

    if (
        can(
            enums.value?.PermissionEnum?.INVENTORY_CONVERSION_VALIDATE ||
                'inventory.conversion.validate'
        ) ||
        can(enums.value?.PermissionEnum?.INVENTORY_ADJUST_VALIDATE || 'inventory.adjust.validate')
    ) {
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
    preset: props.filters?.preset || 'this_month',
    date_from: props.filters?.date_from || '',
    date_to: props.filters?.date_to || '',
    status: props.filters?.status || '',
    conversion_kind: props.filters?.conversion_kind || '',
    scope: props.filters?.scope || '',
    outlet_id: props.filters?.outlet_id ? String(props.filters.outlet_id) : '',
    search: props.filters?.search || '',
})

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
        status: filterForm.status || undefined,
        conversion_kind: filterForm.conversion_kind || undefined,
        scope: filterForm.scope || undefined,
        outlet_id: filterForm.outlet_id !== '' ? filterForm.outlet_id : undefined,
        search: filterForm.search || undefined,
        page: 1,
    }

    router.get(route('inventory.conversions.index'), query, {
        preserveState: true,
        preserveScroll: true,
    })
}
</script>
