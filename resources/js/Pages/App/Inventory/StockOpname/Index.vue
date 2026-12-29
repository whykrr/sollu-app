<template>
    <MainPage v-feature="$enums.FeatureEnum.STOCK_OPNAME">
        <template #header>
            <MainPageHeader
                title="Stok Opname"
                description="Kelola penghitungan fisik persediaan secara cepat (UMKM) atau terkelola bertahap dengan rekonsiliasi live (Enterprise)."
            />
        </template>

        <template #filter>
            <div class="space-y-2">
                <Filter
                    :filters="filters"
                    :opname-mode="opnameSettings.mode"
                    @create="openCreate()"
                    @freeze="openFreezeModal()"
                    @resume-draft="openQuickDraftForm"
                />

                <!-- Active Session Banner (1-click resume, explains 1-active-session rule clearly) -->
                <div
                    v-if="activeSessions.length > 0"
                    class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-3 py-2 rounded-lg border border-amber-200 bg-amber-50/90 text-xs text-amber-900"
                >
                    <div class="space-y-0.5">
                        <div class="font-bold">
                            Sesi Opname Aktif:
                            {{ activeSessions[0].opname_number }} ({{
                                activeSessions[0].outlet_name
                            }})
                        </div>
                        <p class="text-[11px] text-amber-800">
                            Progres {{ activeSessions[0].counted_items_count }} /
                            {{ activeSessions[0].total_items_count }} barang •
                            {{
                                getLabel('StockOpnameStatus', activeSessions[0].status)
                            }}.
                            <span v-if="activeSessions.length > 1">
                                (+{{ activeSessions.length - 1 }} outlet lain)
                            </span>
                        </p>
                    </div>
                    <button
                        type="button"
                        class="btn btn-main btn-sm !h-[28px] text-xs cursor-pointer shrink-0"
                        @click="handleRowClick(activeSessions[0])"
                    >
                        {{
                            activeSessions[0].status === $enums.StockOpnameStatus.InProgress
                                ? 'Lanjutkan Hitung'
                                : 'Lihat Pengajuan'
                        }}
                    </button>
                </div>
            </div>
        </template>

        <Table
            :headers="headers"
            :data="opnames.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="handleRowClick"
        >
            <template #outlet="{ row }">
                {{ row.outlet?.name || '-' }}
            </template>
            <template #created_at="{ row }">
                {{ formatDateTimeSimple(row.created_at) }}
            </template>
            <template #mode="{ row }">
                <div class="flex flex-wrap items-center gap-1">
                    <span
                        class="badge text-[10px]"
                        :class="row.opname_mode === 'quick' ? 'badge-info' : 'badge-purple'"
                    >
                        {{ row.opname_mode === 'quick' ? 'Cepat' : 'Terkelola' }}
                    </span>
                    <span v-if="row.is_blind_count" class="badge badge-gray text-[10px]">
                        Blind
                    </span>
                    <span v-if="row.auto_froze_outlet" class="badge badge-warning text-[10px]">
                        Freeze
                    </span>
                </div>
            </template>
            <template #progress="{ row }">
                <span class="tabular-nums">
                    {{
                        row.status === $enums.StockOpnameStatus.InProgress &&
                        row.opname_mode === 'managed'
                            ? `${row.counted_items_count ?? 0}/${row.total_items_count ?? 0}`
                            : `${row.total_items_count ?? 0} Item`
                    }}
                </span>
            </template>
            <template #variance="{ row }">
                <span v-if="row.is_blind_masked" class="text-slate-400 text-[11px]">
                    Tersembunyi
                </span>
                <span
                    v-else-if="(row.variance_items_count ?? 0) > 0"
                    class="font-semibold text-amber-700 tabular-nums"
                >
                    {{ row.variance_items_count }} selisih
                </span>
                <span v-else class="text-slate-400">Cocok</span>
            </template>
            <template #financial_impact="{ row }">
                <span v-if="row.is_blind_masked" class="text-slate-400 text-[11px]">-</span>
                <span
                    v-else
                    class="font-semibold tabular-nums"
                    :class="
                        Number(row.net_financial_impact ?? 0) > 0
                            ? 'text-emerald-600'
                            : Number(row.net_financial_impact ?? 0) < 0
                              ? 'text-danger'
                              : 'text-slate-500'
                    "
                >
                    {{ formatIDR(row.net_financial_impact ?? 0) }}
                </span>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="getColor('StockOpnameStatus', row.status) || 'badge-gray'"
                >
                    {{ getLabel('StockOpnameStatus', row.status) }}
                </span>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            row.status === $enums.StockOpnameStatus.InProgress &&
                            row.can_edit
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Lanjutkan Penginputan Opname"
                        @click="openWorksheet(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>Hitung</span>
                    </button>

                    <button
                        v-if="
                            row.status === $enums.StockOpnameStatus.PendingApproval &&
                            row.can_approve
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Review Hasil Opname"
                        @click="openDetail(row)"
                    >
                        <FontAwesomeIcon :icon="faCheck" />
                        <span>Review</span>
                    </button>

                    <button
                        v-if="
                            row.status === $enums.StockOpnameStatus.InProgress &&
                            row.can_delete
                        "
                        type="button"
                        class="btn btn-flat btn-sm text-danger h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Batalkan Sesi Opname"
                        @click="confirmDelete(row)"
                    >
                        <FontAwesomeIcon :icon="faTrash" />
                        <span>Batalkan</span>
                    </button>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="opnames.links"
                :from="opnames.from"
                :to="opnames.to"
                :total="opnames.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed } from 'vue'
import { faPencil, faTrash, faCheck } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import axios from 'axios'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import QuickOpnameFormPopUp from './Components/QuickOpnameFormPopUp.vue'
import ManagedOpnameInitPopUp from './Components/ManagedOpnameInitPopUp.vue'
import ManagedOpnameWorksheetPopUp from './Components/ManagedOpnameWorksheetPopUp.vue'
import OpnameDetailPopUp from './Components/OpnameDetailPopUp.vue'
import FreezeStockPopUp from '@/Components/Inventory/FreezeStockPopUp.vue'
import { useAuth } from '@/Composable/useAuth'
import { useModalStore } from '@/store/notification'
import { usePopUpStore } from '@/store/popup'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'
import { useEnum } from '@/Composable/useEnum'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'

const props = defineProps({
    opnames: { type: Object, default: () => ({ data: [], links: [] }) },
    filters: { type: Object, default: () => ({}) },
    opnameSettings: {
        type: Object,
        default: () => ({
            mode: 'quick',
            default_blind_count: false,
            default_auto_freeze: false,
            show_hpp: true,
        }),
    },
    requiresSupervision: { type: Boolean, default: false },
    canViewHpp: { type: Boolean, default: false },
    activeSessions: { type: Array, default: () => [] },
})

const modalStore = useModalStore()
const popUpStore = usePopUpStore()
const { can } = useAuth()
const { getLabel, getColor } = useEnum()

const headers = computed(() => {
    const cols = [
        { label: 'Nomor Opname', field: 'opname_number', sortable: true },
        { label: 'Tanggal', field: 'created_at', slot: 'created_at', sortable: true },
        { label: 'Outlet', slot: 'outlet', sortable: false },
        { label: 'Mode', field: 'opname_mode', slot: 'mode', sortable: true, show: 'md' },
        { label: 'Item', field: 'total_items_count', slot: 'progress', sortable: true },
        { label: 'Selisih', field: 'variance_items_count', slot: 'variance', sortable: true, show: 'lg' },
    ]
    if (props.canViewHpp) {
        cols.push({
            label: 'Dampak Nilai',
            field: 'net_financial_impact',
            slot: 'financial_impact',
            sortable: true,
            show: 'lg',
        })
    }
    cols.push({ label: 'Status', field: 'status', slot: 'status', sortable: true })
    return cols
})

const confirmDelete = item => {
    modalStore.openModalDelete(route('inventory.opnames.destroy', item.id))
}

const openFreezeModal = () => {
    popUpStore.open({
        title: 'Kelola Pembekuan Stok',
        description:
            'Pembekuan stok akan memblokir seluruh transaksi persediaan pada outlet yang dipilih selama proses Stock Opname berlangsung.',
        size: 'lg',
        component: FreezeStockPopUp,
    })
}

const openQuickDraftForm = (draft = null) => {
    popUpStore.open({
        title: draft ? 'Lanjutkan Draf Opname Cepat' : 'Buat Opname Cepat',
        subTitle: draft?.title || undefined,
        size: 'xl',
        component: QuickOpnameFormPopUp,
        props: {
            initialDraft: draft,
            opnameSettings: props.opnameSettings,
            requiresSupervision: props.requiresSupervision,
            activeSessions: props.activeSessions,
        },
    })
}

const openManagedInit = () => {
    popUpStore.open({
        title: 'Mulai Sesi Opname Terkelola',
        size: 'lg',
        component: ManagedOpnameInitPopUp,
        props: {
            opnameSettings: props.opnameSettings,
            activeSessions: props.activeSessions,
            onCreated: created => openWorksheet(created),
        },
    })
}

const openCreate = () => {
    if (props.opnameSettings?.mode === 'managed') {
        openManagedInit()
    } else {
        openQuickDraftForm(null)
    }
}

const openWorksheet = item => {
    if (!item?.id) return
    popUpStore.open({
        title: 'Lembar Hitung Stok Opname',
        subTitle: item.opname_number ? `#${item.opname_number}` : undefined,
        size: 'xl',
        component: ManagedOpnameWorksheetPopUp,
        requestKey: `opname:worksheet:${item.id}`,
        skeleton: 'table',
        errorTitle: 'Gagal Memuat Lembar Hitung',
        loader: async ({ signal }) => {
            const response = await axios.get(route('inventory.opnames.show', item.id), {
                params: { include_items: '0' },
                signal,
            })
            const data = response.data?.data ?? response.data
            return {
                props: { opname: data },
                subTitle: data?.opname_number ? `#${data.opname_number}` : undefined,
            }
        },
    })
}

const openDetail = item => {
    if (!item?.id) return
    popUpStore.open({
        title: 'Detail Stok Opname',
        subTitle: item.opname_number ? `#${item.opname_number}` : undefined,
        size: 'xl',
        component: OpnameDetailPopUp,
        requestKey: `opname:detail:${item.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Stok Opname',
        events: {
            reopened: doc => openWorksheet(doc),
        },
        loader: async ({ signal }) => {
            const response = await axios.get(route('inventory.opnames.show', item.id), { signal })
            const data = response.data?.data ?? response.data
            return {
                props: { opname: data },
                subTitle: data?.opname_number ? `#${data.opname_number}` : undefined,
            }
        },
    })
}

const handleRowClick = row => {
    if (row.status === 'in_progress' && can('inventory.opname.update')) {
        openWorksheet(row)
    } else {
        openDetail(row)
    }
}

useAutoOpenDocument(id => openDetail({ id }))
useModuleDraftResume(draft => {
    if (draft?.document_type === 'stock_opname') {
        openQuickDraftForm(draft)
    }
})
</script>
