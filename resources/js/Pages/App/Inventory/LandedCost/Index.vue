<template>
    <MainPage v-feature="$enums.FeatureEnum.LANDED_COST">
        <template #header>
            <MainPageHeader
                title="Biaya Tambahan Pembelian"
                description="Alokasikan ongkos kirim, bea cukai, asuransi, dan bongkar muat lintas Surat Jalan (GR) ke HPP sisa stok dan varians HPP stok terjual."
            />
        </template>

        <template #filter>
            <Filter
                :filters="filters"
                :outlets="outlets"
                @create="openForm()"
                @resume-draft="openDraftForm"
            />
        </template>

        <Table
            :headers="headers"
            :data="documents.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="openDetail"
        >
            <template #effective_date="{ row }">
                <span>{{ formatDateID(row.effective_date) }}</span>
            </template>
            <template #allocation_method="{ row }">
                <span class="text-xs text-slate-600">
                    {{ getLabel('LandedCostAllocationMethod', row.allocation_method) }}
                </span>
            </template>
            <template #outlet="{ row }">
                <span>{{ row.outlet?.name || '-' }}</span>
            </template>
            <template #total_charge_amount="{ row }">
                <span class="text-xs font-semibold tabular-nums">
                    {{ formatIDR(Number(row.total_charge_amount || 0)) }}
                </span>
            </template>
            <template #split="{ row }">
                <div class="text-[11px] tabular-nums">
                    <div class="text-emerald-700">
                        Kapitalisasi: {{ formatIDR(Number(row.total_capitalized_amount || 0)) }}
                    </div>
                    <div
                        v-if="Number(row.total_expensed_variance_amount || 0) > 0"
                        class="text-amber-700"
                    >
                        Varians HPP: {{ formatIDR(Number(row.total_expensed_variance_amount)) }}
                    </div>
                </div>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="getColor('LandedCostStatus', row.status) || 'badge-gray'"
                >
                    {{ getLabel('LandedCostStatus', row.status) }}
                </span>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            (row.status === $enums.LandedCostStatus.Draft &&
                                can($enums.PermissionEnum.PURCHASE_LANDED_COST_UPDATE)) ||
                            (row.status === $enums.LandedCostStatus.Rejected && row.can_edit)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>{{
                            row.status === $enums.LandedCostStatus.Rejected ? 'Revisi' : 'Edit'
                        }}</span>
                    </button>
                    <button
                        v-if="
                            row.status === $enums.LandedCostStatus.PendingApproval &&
                            can($enums.PermissionEnum.PURCHASE_LANDED_COST_VALIDATE)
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
                :links="documents.links"
                :from="documents.from"
                :to="documents.to"
                :total="documents.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { onMounted } from 'vue'
import axios from 'axios'
import { faCheck, faPencil } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import LandedCostFormPopUp from './Components/LandedCostFormPopUp.vue'
import LandedCostDetailPopUp from './Components/LandedCostDetailPopUp.vue'
import { formatDateID } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'

const props = defineProps({
    documents: { type: Object, default: () => ({ data: [], links: [] }) },
    outlets: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    requiresSupervision: { type: Boolean, default: false },
    preselectedReceiptId: { type: String, default: null },
    preselectedReceipt: { type: Object, default: null },
})

const popUpStore = usePopUpStore()
const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()

const headers = [
    { label: 'No. Dokumen', field: 'landed_cost_number', sortable: true },
    {
        label: 'Tgl. Efektif',
        field: 'effective_date',
        slot: 'effective_date',
        sortable: true,
        show: 'lg',
    },
    {
        label: 'Metode',
        field: 'allocation_method',
        slot: 'allocation_method',
        sortable: false,
        show: 'md',
    },
    { label: 'Outlet', slot: 'outlet', sortable: false, show: 'xl' },
    {
        label: 'Total Biaya',
        field: 'total_charge_amount',
        slot: 'total_charge_amount',
        sortable: true,
    },
    { label: 'Kapitalisasi vs Varians', slot: 'split', sortable: false, show: 'lg' },
    { label: 'Status', field: 'status', slot: 'status', sortable: true },
]

const openDraftForm = draft => {
    popUpStore.open({
        title: 'Lanjutkan Draf Biaya Tambahan (Landed Cost)',
        subTitle: draft?.title || undefined,
        size: '2xl',
        component: LandedCostFormPopUp,
        props: {
            document: null,
            initialDraft: draft,
            outlets: props.outlets,
            requiresSupervision: props.requiresSupervision,
        },
    })
}

useModuleDraftResume({
    documentType: 'landed_cost',
    onOpenDraft: openDraftForm,
})

const openForm = (item = null, initialReceiptId = null, initialReceipt = null) => {
    if (item?.id) {
        const isRejected = item.status === 'rejected'
        const hasFullData = Array.isArray(item.charges) || Array.isArray(item.allocations)
        popUpStore.open({
            title: isRejected
                ? 'Revisi Biaya Tambahan'
                : 'Edit Draf Biaya Tambahan',
            subTitle: item.landed_cost_number ? `#${item.landed_cost_number}` : undefined,
            size: '2xl',
            component: LandedCostFormPopUp,
            requestKey: `landed-cost:edit:${item.id}`,
            skeleton: 'form',
            errorTitle: 'Gagal Memuat Draf Biaya Tambahan',
            props: {
                document: hasFullData ? item : null,
                outlets: props.outlets,
                requiresSupervision: props.requiresSupervision,
                initialReceiptId,
                initialReceipt,
            },
            loader: hasFullData
                ? undefined
                : async ({ signal }) => {
                      const res = await axios.get(route('inventory.landed-costs.show', item.id), {
                          signal,
                      })
                      const docData = res.data?.data || res.data
                      return {
                          props: { document: docData },
                          subTitle: docData?.landed_cost_number
                              ? `#${docData.landed_cost_number}`
                              : undefined,
                      }
                  },
        })
        return
    }

    popUpStore.open({
        title: 'Buat Alokasi Biaya Tambahan (Landed Cost)',
        size: '2xl',
        component: LandedCostFormPopUp,
        props: {
            document: null,
            outlets: props.outlets,
            requiresSupervision: props.requiresSupervision,
            initialReceiptId,
            initialReceipt,
        },
    })
}

const openDetail = item => {
    if (!item?.id) return
    popUpStore.open({
        title: 'Detail Alokasi Biaya Tambahan Pembelian',
        subTitle: item.landed_cost_number ? `#${item.landed_cost_number}` : undefined,
        size: '2xl',
        component: LandedCostDetailPopUp,
        requestKey: `landed-cost:detail:${item.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Biaya Tambahan',
        events: {
            edit: doc => openForm(doc),
        },
        loader: async ({ signal }) => {
            const res = await axios.get(route('inventory.landed-costs.show', item.id), { signal })
            const docData = res.data?.data || res.data
            return {
                props: { document: docData },
                subTitle: docData?.landed_cost_number
                    ? `#${docData.landed_cost_number}`
                    : undefined,
            }
        },
    })
}

onMounted(() => {
    if (
        props.preselectedReceiptId &&
        can(enums.value?.PermissionEnum?.PURCHASE_LANDED_COST_CREATE)
    ) {
        openForm(null, props.preselectedReceiptId, props.preselectedReceipt)
    }
})

useAutoOpenDocument(id => openDetail({ id }))
</script>
