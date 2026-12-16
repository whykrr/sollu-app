<template>
    <ActionBar>
        <template #filters>
            <FilterDropdown
                v-model="filterForm.mode"
                label="Tipe"
                :options="modeOptions"
                all-option-label="Semua Tipe"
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
                placeholder="Cari no. dokumen, SKU, barang..."
                @clear="updateQuery"
            />
        </template>

        <template #tools>
            <ActionsDropdown v-if="toolItems.length > 0" label="Opsi" :items="toolItems" />
        </template>

        <template #create>
            <div class="flex items-center gap-1.5">
                <ModuleDraftsButton
                    v-if="can($enums.PermissionEnum.INVENTORY_OPENING_BALANCE_CREATE)"
                    document-type="opening_balance"
                    label="Saldo Awal Stok"
                    :on-resume="draft => $emit('resume-draft', draft)"
                />
                <button
                    v-if="can($enums.PermissionEnum.INVENTORY_OPENING_BALANCE_CREATE)"
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    @click="$emit('create')"
                >
                    <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                    <span>Dokumen Baru</span>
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
import { faFileExcel, faLock, faPlus, faStore } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import ActionBar from '@/Components/UI/ActionBar/ActionBar.vue'
import FilterDropdown from '@/Components/UI/Filter/FilterDropdown.vue'
import FilterSearch from '@/Components/UI/Filter/FilterSearch.vue'
import ActionsDropdown from '@/Components/UI/ActionsDropdown.vue'
import ModuleDraftsButton from '@/Components/UI/ModuleDraftsButton.vue'

const props = defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
    outlets: {
        type: Array,
        default: () => [],
    },
})

const emit = defineEmits(['create', 'import', 'manage-lock', 'resume-draft'])

const { selectedOutlet, can } = useAuth()
const { getOptions, enums } = useEnum()

const outletOptions = computed(() =>
    (props.outlets || []).map(store => ({
        value: String(store.id),
        label: store.name,
    }))
)

const modeOptions = computed(() => getOptions('OpeningBalanceMode'))
const statusOptions = computed(() => getOptions('OpeningBalanceStatus').filter(opt => opt.value !== 'draft'))

const toolItems = computed(() => {
    const items = []
    if (
        can(
            enums.value?.PermissionEnum?.INVENTORY_OPENING_BALANCE_CREATE ||
                'inventory.opening_balance.create'
        )
    ) {
        items.push({
            label: 'Impor Excel Massal',
            description: 'Unggah saldo awal / koreksi migrasi per outlet dari Excel',
            icon: faFileExcel,
            action: () => emit('import'),
        })
    }
    if (
        can(
            enums.value?.PermissionEnum?.INVENTORY_OPENING_BALANCE_LOCK ||
                'inventory.opening_balance.lock'
        )
    ) {
        items.push({
            label: 'Kunci / Buka Kunci Saldo Awal',
            description: 'Lindungi saldo awal outlet pasca-migrasi dari koreksi lanjutan',
            icon: faLock,
            action: () => emit('manage-lock'),
        })
    }
    return items
})

const filterForm = reactive({
    mode: props.filters?.mode || '',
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
        route('inventory.opening-balances.index'),
        {
            ...route().params,
            mode: filterForm.mode || undefined,
            status: filterForm.status || undefined,
            outlet_id: filterForm.outlet_id || undefined,
            search: filterForm.search || undefined,
            page: 1,
        },
        {
            preserveState: true,
            preserveScroll: true,
        }
    )
}
</script>
