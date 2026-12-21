<template>
    <MainPage v-feature="$enums.FeatureEnum.STOCK_ADJUSTMENTS">
        <template #header>
            <MainPageHeader
                title="Penyesuaian Stok"
                description="Kelola koreksi selisih, barang rusak, atau barang hilang untuk menjaga akurasi inventaris tokomu"
            />
        </template>

        <template #filter>
            <div class="space-y-2">
                <Filter
                    :filters="filters"
                    @create="openForm()"
                    @freeze="openFreezeModal()"
                    @resume-draft="openDraftForm"
                />

                <!-- Bulk Reclassify Floating Action Bar (Owner / Lock permission only) -->
                <div
                    v-if="canReclassify && selectedIds.length > 0"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-lg border border-sky-200 bg-sky-50/80 text-xs text-sky-900"
                >
                    <div class="flex items-center gap-2">
                        <span>
                            <strong>{{ selectedIds.length }}</strong> dokumen dipilih
                        </span>
                        <span v-if="selectedPnlTotal !== 0" class="text-sky-700">
                            (Dampak Laba Rugi: <strong>{{ formatIDR(selectedPnlTotal) }}</strong>)
                        </span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            class="btn btn-flat btn-sm h-[28px] text-xs cursor-pointer"
                            @click="selectedIds = []"
                        >
                            Batal Pilih
                        </button>
                        <button
                            type="button"
                            class="btn btn-main btn-sm h-[28px] text-xs inline-flex items-center gap-1.5 cursor-pointer"
                            @click="promptBulkReclassify"
                        >
                            <FontAwesomeIcon :icon="faArrowRightArrowLeft" />
                            <span>Reklasifikasi Non-P&amp;L (Migrasi)</span>
                        </button>
                    </div>
                </div>
            </div>
        </template>

        <Table
            :headers="headers"
            :data="adjustments.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="openDetail"
        >
            <template #select="{ row }">
                <div v-if="canReclassify && canRowBeReclassified(row)" @click.stop>
                    <input
                        type="checkbox"
                        class="rounded border-slate-300 text-main focus:ring-main/30 cursor-pointer"
                        :checked="selectedIds.includes(row.id)"
                        @change="toggleSelect(row.id)"
                    />
                </div>
            </template>
            <template #accounting_impact="{ row }">
                <span
                    class="badge"
                    :class="
                        row.accounting_impact === 'opening_equity'
                            ? 'badge-info'
                            : 'badge-gray'
                    "
                >
                    {{
                        row.accounting_impact === 'opening_equity'
                            ? 'Non-P&L (Migrasi)'
                            : 'Operasional (P&L)'
                    }}
                </span>
            </template>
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
                    <!-- Edit Draf / Revisi Ditolak -->
                    <button
                        v-if="
                            (row.status === $enums.AdjustmentStatus.Draft &&
                                can($enums.PermissionEnum.INVENTORY_ADJUST_UPDATE)) ||
                            (row.status === $enums.AdjustmentStatus.Rejected && row.can_edit)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        :title="
                            row.status === $enums.AdjustmentStatus.Rejected
                                ? 'Revisi & Ajukan Ulang Penyesuaian'
                                : 'Edit atau Ajukan Draf Penyesuaian'
                        "
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>{{
                            row.status === $enums.AdjustmentStatus.Rejected ? 'Revisi' : 'Edit'
                        }}</span>
                    </button>

                    <!-- Review Supervisi (Pengajuan) -->
                    <button
                        v-if="
                            row.status === $enums.AdjustmentStatus.PendingApproval &&
                            row.can_approve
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
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { faArrowRightArrowLeft, faCheck, faPencil } from '@fortawesome/free-solid-svg-icons'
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
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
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
    canReclassify: {
        type: Boolean,
        default: false,
    },
    allowNegativeStock: {
        type: Boolean,
        default: false,
    },
})

const selectedIds = ref([])

const headers = computed(() => {
    const cols = []
    if (props.canReclassify) {
        cols.push({ label: '', slot: 'select', sortable: false })
    }
    cols.push(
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
        {
            label: 'Dampak Akuntansi',
            field: 'accounting_impact',
            slot: 'accounting_impact',
            sortable: false,
            show: 'md',
        },
        { label: 'Status', field: 'status', slot: 'status', sortable: true },
        { label: 'Dibuat Oleh', slot: 'creator', sortable: false, show: 'lg' }
    )
    return cols
})

const canRowBeReclassified = row =>
    row.status === 'approved' &&
    row.accounting_impact !== 'opening_equity' &&
    !row.outlet?.opening_balance_locked_at

const toggleSelect = id => {
    if (selectedIds.value.includes(id)) {
        selectedIds.value = selectedIds.value.filter(x => x !== id)
    } else {
        selectedIds.value = [...selectedIds.value, id]
    }
}

const selectedPnlTotal = computed(() =>
    (props.adjustments.data || [])
        .filter(row => selectedIds.value.includes(row.id))
        .reduce((sum, row) => sum + Number(row.pnl_impact_sum || 0), 0)
)

const promptBulkReclassify = () => {
    if (selectedIds.value.length === 0) return
    modalStore.open({
        title: 'Reklasifikasi ke Saldo Awal / Migrasi (Non-P&L)',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description: `${selectedIds.value.length} dokumen akan direklasifikasi ke Non-P&L tanpa mengubah jumlah stok fisik maupun HPP. Dampak Laba Rugi yang dibersihkan: ${formatIDR(selectedPnlTotal.value)}.`,
            label: 'Alasan Reklasifikasi (wajib, min. 5 karakter)',
            placeholder: 'Contoh: Koreksi salah input stok awal saat migrasi data...',
            confirmText: 'Reklasifikasi Non-P&L',
            confirmButtonClass: 'btn btn-main',
            onConfirm: reason => {
                router.post(
                    route('inventory.adjustments.reclassify'),
                    {
                        adjustment_ids: selectedIds.value,
                        reason,
                    },
                    {
                        preserveScroll: true,
                        onSuccess: page => {
                            if (!page.props.app?.flash?.failed) {
                                selectedIds.value = []
                            }
                        },
                    }
                )
            },
        },
    })
}

const openForm = (item = null) => {
    if (item?.id) {
        const isRejected = item.status === 'rejected'
        const hasFullData = Array.isArray(item.items)
        popUpStore.open({
            title: isRejected
                ? 'Revisi Penyesuaian Stok'
                : 'Edit Draf Penyesuaian Stok',
            subTitle: item.adjustment_number ? `#${item.adjustment_number}` : undefined,
            size: '2xl',
            component: AdjustmentFormPopUp,
            requestKey: `adjustment:edit:${item.id}`,
            skeleton: 'form',
            errorTitle: isRejected
                ? 'Gagal Memuat Penyesuaian Stok'
                : 'Gagal Memuat Draf Penyesuaian Stok',
            props: {
                adjustment: hasFullData ? item : null,
                requiresSupervision: props.requiresSupervision,
                allowNegativeStock: props.allowNegativeStock,
            },
            loader: hasFullData
                ? undefined
                : async ({ signal }) => {
                      const response = await axios.get(
                          route('inventory.adjustments.show', item.id),
                          { signal }
                      )
                      const detail = response.data?.data ?? response.data
                      return {
                          props: { adjustment: detail },
                          subTitle: detail?.adjustment_number
                              ? `#${detail.adjustment_number}`
                              : undefined,
                      }
                  },
        })
        return
    }

    popUpStore.open({
        title: 'Buat Penyesuaian Stok',
        size: '2xl',
        component: AdjustmentFormPopUp,
        props: {
            adjustment: null,
            requiresSupervision: props.requiresSupervision,
            allowNegativeStock: props.allowNegativeStock,
        },
    })
}

const openDetail = item => {
    if (!item?.id) return
    popUpStore.open({
        title: 'Detail Penyesuaian Stok',
        subTitle: item.adjustment_number ? `#${item.adjustment_number}` : undefined,
        size: 'lg',
        component: AdjustmentDetailPopUp,
        requestKey: `adjustment:detail:${item.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Penyesuaian Stok',
        events: {
            edit: adjustment => openForm(adjustment),
        },
        loader: async ({ signal }) => {
            const response = await axios.get(route('inventory.adjustments.show', item.id), {
                signal,
            })
            const detail = response.data?.data ?? response.data
            return {
                props: { adjustment: detail },
                subTitle: detail?.adjustment_number ? `#${detail.adjustment_number}` : undefined,
            }
        },
    })
}

const openFreezeModal = () => {
    popUpStore.open({
        title: 'Kelola Pembekuan Stok',
        size: 'lg',
        component: FreezeStockPopUp,
    })
}

const openDraftForm = draft => {
    popUpStore.open({
        title: 'Lanjutkan Draf Penyesuaian Stok',
        subTitle: draft?.title || undefined,
        size: '2xl',
        component: AdjustmentFormPopUp,
        props: {
            adjustment: null,
            initialDraft: draft,
            requiresSupervision: props.requiresSupervision,
            allowNegativeStock: props.allowNegativeStock,
        },
    })
}

useModuleDraftResume({
    documentType: 'stock_adjustment',
    onOpenDraft: openDraftForm,
})

useAutoOpenDocument(id => openDetail({ id }))
</script>
