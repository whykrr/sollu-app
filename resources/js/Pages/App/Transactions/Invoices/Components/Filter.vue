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
                    v-model="filterForm.status"
                    label="Status Dokumen"
                    :options="statusOptions"
                    all-option-label="Semua Status"
                    @change="updateQuery"
                />

                <FilterDropdown
                    v-model="filterForm.payment_status"
                    label="Pembayaran"
                    :options="paymentStatusOptions"
                    all-option-label="Semua Pembayaran"
                    @change="updateQuery"
                />

                <FilterDropdown
                    v-model="filterForm.aging"
                    label="Jatuh Tempo"
                    :options="agingOptions"
                    all-option-label="Semua Umur Piutang"
                    @change="updateQuery"
                />
            </template>

            <template #search>
                <FilterSearch
                    v-model="filterForm.search"
                    placeholder="Cari no. faktur, PO, atau pelanggan..."
                    @clear="updateQuery"
                />
            </template>

            <template #tools>
                <ExportDropdown
                    v-can="$enums.PermissionEnum?.SALES_INVOICE_VIEW"
                    label="Ekspor"
                    :items="exportItems"
                />
            </template>

            <template #create>
                <div class="flex items-center gap-1.5">
                    <ModuleDraftsButton
                        v-can="$enums.PermissionEnum?.SALES_INVOICE_CREATE"
                        document-type="sales_invoice"
                        label="Faktur Penjualan"
                        :on-resume="draft => $emit('resume-draft', draft)"
                    />
                    <button
                        v-can="$enums.PermissionEnum?.SALES_INVOICE_CREATE"
                        type="button"
                        class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer"
                        @click="$emit('create')"
                    >
                        <FontAwesomeIcon :icon="faPlus" class="text-xs" />
                        <span>Buat Faktur</span>
                    </button>
                </div>
            </template>
        </ActionBar>
    </div>
</template>

<script setup>
import { reactive, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import debounce from 'lodash/debounce'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFileExcel, faPlus } from '@fortawesome/free-solid-svg-icons'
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
})

defineEmits(['create', 'resume-draft'])

const statusOptions = [
    { value: 'pending_approval', label: 'Menunggu Persetujuan' },
    { value: 'completed', label: 'Terbit' },
    { value: 'void', label: 'Dibatalkan (Void)' },
    { value: 'cancelled', label: 'Ditolak' },
]

const paymentStatusOptions = [
    { value: 'unpaid', label: 'Belum Dibayar' },
    { value: 'partial', label: 'Dibayar Sebagian' },
    { value: 'paid', label: 'Lunas' },
]

const agingOptions = [
    { value: 'overdue', label: 'Lewat Jatuh Tempo' },
    { value: 'due_soon', label: 'Jatuh Tempo <= 7 Hari' },
]

const filterForm = reactive({
    search: props.filters.search || '',
    preset: props.filters.preset || 'this_month',
    status: props.filters.status || '',
    payment_status: props.filters.payment_status || '',
    aging: props.filters.aging || '',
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
            router.get(route('transactions.invoices.export'), buildCleanQuery(), {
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
