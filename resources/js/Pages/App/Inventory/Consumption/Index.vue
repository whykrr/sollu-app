<template>
    <MainPage v-feature="$enums.FeatureEnum.INTERNAL_CONSUMPTION">
        <template #header>
            <MainPageHeader
                title="Pemakaian Internal"
                description="Catat pengeluaran stok non-penjualan (sampel, promosi, konsumsi staf, dan operasional) dengan pos OPEX terpisah dari beban kerusakan/waste."
            />
        </template>

        <template #filter>
            <Filter :filters="filters" :outlets="outlets" @create="openForm()" />
        </template>

        <Table
            :headers="headers"
            :data="consumptions.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="openDetail"
        >
            <template #consumption_date="{ row }">
                <span>{{ formatDateID(row.consumption_date) }}</span>
            </template>
            <template #category="{ row }">
                <span
                    class="badge"
                    :class="getColor('StockConsumptionCategory', row.category) || 'badge-gray'"
                >
                    {{ getLabel('StockConsumptionCategory', row.category) }}
                </span>
            </template>
            <template #outlet="{ row }">
                <span>{{ row.outlet?.name || '-' }}</span>
            </template>
            <template #recipient="{ row }">
                <span class="text-xs text-slate-600">
                    {{ row.recipient_name || '-' }}
                    <span v-if="row.department_name" class="text-slate-400">
                        ({{ row.department_name }})
                    </span>
                </span>
            </template>
            <template #total_cost="{ row }">
                <span v-if="canViewCost" class="text-xs font-semibold tabular-nums">
                    {{ formatIDR(Number(row.total_cost || 0)) }}
                </span>
                <span v-else class="text-xs text-slate-400">-</span>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="getColor('StockConsumptionStatus', row.status) || 'badge-gray'"
                >
                    {{ getLabel('StockConsumptionStatus', row.status) }}
                </span>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            row.status === $enums.StockConsumptionStatus.Draft &&
                            can($enums.PermissionEnum.INVENTORY_CONSUMPTION_UPDATE)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Edit</span>
                    </button>
                    <button
                        v-if="
                            row.status === $enums.StockConsumptionStatus.PendingApproval &&
                            can($enums.PermissionEnum.INVENTORY_CONSUMPTION_VALIDATE)
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        @click="openDetail(row)"
                    >
                        <FontAwesomeIcon :icon="faCheck" />
                        <span>Review</span>
                    </button>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="consumptions.links"
                :from="consumptions.from"
                :to="consumptions.to"
                :total="consumptions.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed } from 'vue'
import axios from 'axios'
import { faCheck, faPencil } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import ConsumptionFormPopUp from './Components/ConsumptionFormPopUp.vue'
import ConsumptionDetailPopUp from './Components/ConsumptionDetailPopUp.vue'
import { formatDateID } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'

const props = defineProps({
    consumptions: { type: Object, default: () => ({ data: [], links: [] }) },
    outlets: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    requiresSupervision: { type: Boolean, default: false },
    canViewCost: { type: Boolean, default: true },
})

const popUpStore = usePopUpStore()
const { can } = useAuth()
const { getLabel, getColor } = useEnum()

const headers = computed(() => {
    const cols = [
        { label: 'No. Dokumen', field: 'consumption_number', sortable: true },
        { label: 'Tanggal', field: 'consumption_date', slot: 'consumption_date', sortable: true, show: 'lg' },
        { label: 'Kategori', field: 'category', slot: 'category', sortable: true },
        { label: 'Penerima / Dept', slot: 'recipient', sortable: false, show: 'md' },
        { label: 'Outlet', slot: 'outlet', sortable: false, show: 'xl' },
    ]
    if (props.canViewCost) {
        cols.push({ label: 'Total Beban (HPP)', field: 'total_cost', slot: 'total_cost', sortable: true })
    }
    cols.push({ label: 'Status', field: 'status', slot: 'status', sortable: true })
    return cols
})

const openForm = async (item = null) => {
    let docData = null
    if (item?.id) {
        const res = await axios.get(route('inventory.consumptions.show', item.id))
        docData = res.data?.data || res.data
    }

    popUpStore.open({
        title: docData ? 'Edit Draf Pemakaian Internal' : 'Catat Pemakaian Internal Baru',
        size: 'xl',
        component: ConsumptionFormPopUp,
        props: {
            document: docData,
            outlets: props.outlets,
            requiresSupervision: props.requiresSupervision,
            canViewCost: props.canViewCost,
        },
    })
}

const openDetail = async item => {
    if (!item?.id) return
    const res = await axios.get(route('inventory.consumptions.show', item.id))
    popUpStore.open({
        title: 'Detail Pemakaian Internal',
        size: 'xl',
        component: ConsumptionDetailPopUp,
        props: {
            document: res.data?.data || res.data,
            canViewCost: props.canViewCost,
        },
        events: {
            edit: doc => openForm(doc),
        },
    })
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
