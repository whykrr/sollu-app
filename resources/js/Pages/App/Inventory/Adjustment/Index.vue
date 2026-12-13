<template>
    <MainPage v-feature="$enums.FeatureEnum.STOCK_ADJUSTMENTS">
        <template #header>
            <MainPageHeader
                title="Penyesuaian Stok"
                description="Kelola koreksi selisih, barang rusak, atau barang hilang untuk menjaga akurasi inventaris tokomu"
            />
        </template>

        <template #filter>
            <Filter :filters="filters" @create="openForm()" @freeze="openFreezeModal()" />
        </template>

        <Table
            :headers="headers"
            :data="adjustments.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="openDetail"
        >
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="getColor('AdjustmentStatus', row.status) || 'badge-gray'"
                >
                    {{ getLabel('AdjustmentStatus', row.status) }}
                </span>
            </template>
            <template #outlet="{ row }">
                {{ row.outlet?.name || '-' }}
            </template>
            <template #items_count="{ row }">
                <span>{{ row.items_count }} Item</span>
            </template>
            <template #created_at="{ row }">
                <span>{{ formatDateTimeSimple(row.created_at) }}</span>
            </template>
            <template #creator="{ row }">
                {{ row.creator?.name || '-' }}
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <!-- Edit Draf -->
                    <button
                        v-if="
                            row.status === $enums.AdjustmentStatus.Draft &&
                            can($enums.PermissionEnum.INVENTORY_ADJUST_UPDATE)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Edit atau Ajukan Draf Penyesuaian"
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Edit</span>
                    </button>

                    <!-- Review Supervisi (Pengajuan) -->
                    <button
                        v-if="
                            row.status === $enums.AdjustmentStatus.PendingApproval &&
                            can($enums.PermissionEnum.INVENTORY_ADJUST_VALIDATE)
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Review & Otorisasi Penyesuaian"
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
                :links="adjustments.links"
                :from="adjustments.from"
                :to="adjustments.to"
                :total="adjustments.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { ref } from 'vue'
import { faCheck, faPencil } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import axios from 'axios'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import AdjustmentFormPopUp from './Components/AdjustmentFormPopUp.vue'
import AdjustmentDetailPopUp from './Components/AdjustmentDetailPopUp.vue'
import FreezeStockPopUp from '@/Components/Inventory/FreezeStockPopUp.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'

const popUpStore = usePopUpStore()
const { can } = useAuth()
const { getLabel, getColor } = useEnum()

const props = defineProps({
    adjustments: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
    requiresSupervision: {
        type: Boolean,
        default: false,
    },
})

const headers = [
    { label: 'Nomor', field: 'adjustment_number', sortable: true },
    {
        label: 'Tanggal',
        field: 'created_at',
        slot: 'created_at',
        sortable: true,
    },
    { label: 'Outlet', slot: 'outlet', sortable: false },
    {
        label: 'Item',
        field: 'items_count',
        slot: 'items_count',
        sortable: false,
    },
    { label: 'Status', field: 'status', slot: 'status', sortable: true },
    { label: 'Dibuat Oleh', slot: 'creator', sortable: false },
]

const isLoadingDetail = ref(false)

const openForm = async (item = null) => {
    if (item?.id) {
        isLoadingDetail.value = true
        try {
            let detail = item
            if (!Array.isArray(item.items)) {
                const response = await axios.get(route('inventory.adjustments.show', item.id))
                detail = response.data
            }
            popUpStore.open({
                title: 'Edit Draf Penyesuaian Stok',
                size: '2xl',
                component: AdjustmentFormPopUp,
                props: {
                    adjustment: detail,
                    requiresSupervision: props.requiresSupervision,
                },
            })
        } catch (error) {
            console.error('Failed to load draft:', error)
        } finally {
            isLoadingDetail.value = false
        }
    } else {
        popUpStore.open({
            title: 'Buat Penyesuaian Stok',
            size: '2xl',
            component: AdjustmentFormPopUp,
            props: {
                adjustment: null,
                requiresSupervision: props.requiresSupervision,
            },
        })
    }
}

const openDetail = async item => {
    if (!item?.id) return
    isLoadingDetail.value = true
    try {
        const response = await axios.get(route('inventory.adjustments.show', item.id))
        popUpStore.open({
            title: 'Detail Penyesuaian Stok',
            size: 'lg',
            component: AdjustmentDetailPopUp,
            props: { adjustment: response.data },
            events: {
                edit: adjustment => openForm(adjustment),
            },
        })
    } catch (error) {
        console.error('Failed to load detail:', error)
    } finally {
        isLoadingDetail.value = false
    }
}

const openFreezeModal = () => {
    popUpStore.open({
        title: 'Kelola Pembekuan Stok',
        size: 'lg',
        component: FreezeStockPopUp,
    })
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
