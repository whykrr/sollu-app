<template>
    <MainPage v-feature="$enums.FeatureEnum.STOCK_TRANSFERS">
        <template #header>
            <MainPageHeader
                title="Mutasi Stok"
                description="Kelola perpindahan stok barang antar cabang dan outlet"
            />
        </template>

        <template #filter>
            <Filter :filters="filters" @create="openForm()" @resume-draft="openDraftForm" />
        </template>

        <!-- Stock Freeze Banner -->
        <div
            v-if="isSelectedOutletFrozen"
            class="mb-3 p-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-xs flex items-center gap-2"
        >
            <FontAwesomeIcon :icon="faSnowflake" class="text-amber-600 shrink-0" />
            <span>
                <strong>Stok Outlet Sedang Dibekukan:</strong> Transaksi mutasi keluar/masuk untuk
                outlet ini sementara terkunci hingga pembekuan stok dibuka.
            </span>
        </div>

        <!-- Quick Filter Tabs (Konteks Outlet Terpilih) -->
        <div
            v-if="currentOutletId || incomingRequestsCount > 0 || transferSettings?.allow_stock_request"
            class="flex items-center gap-1 border-b border-slate-200 mb-3 px-1 text-xs overflow-x-auto"
        >
            <button
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px cursor-pointer whitespace-nowrap"
                :class="
                    !filters?.transfer_type || filters.transfer_type === 'all'
                        ? 'border-main text-main font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('all')"
            >
                Semua
            </button>
            <button
                v-if="transferSettings?.allow_stock_request || incomingRequestsCount > 0"
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px flex items-center gap-1.5 cursor-pointer whitespace-nowrap"
                :class="
                    filters?.transfer_type === 'incoming_requests'
                        ? 'border-sky-600 text-sky-700 font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('incoming_requests')"
            >
                <span>Permintaan Masuk</span>
                <span
                    v-if="incomingRequestsCount > 0"
                    class="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-rose-600 text-white text-[10px] font-bold"
                >
                    {{ incomingRequestsCount }}
                </span>
            </button>
            <button
                v-if="currentOutletId"
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px flex items-center gap-1.5 cursor-pointer whitespace-nowrap"
                :class="
                    filters?.transfer_type === 'outgoing'
                        ? 'border-amber-600 text-amber-700 font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('outgoing')"
            >
                <span class="w-2 h-2 rounded-full bg-amber-500 inline-block"></span>
                Mutasi Keluar
            </button>
            <button
                v-if="currentOutletId"
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px flex items-center gap-1.5 cursor-pointer whitespace-nowrap"
                :class="
                    filters?.transfer_type === 'incoming'
                        ? 'border-emerald-600 text-emerald-700 font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('incoming')"
            >
                <span class="w-2 h-2 rounded-full bg-emerald-500 inline-block"></span>
                Mutasi Masuk
            </button>
        </div>

        <Table
            :headers="headers"
            :data="transfers.data"
            :action="true"
            :sort="filters?.sort || 'created_at'"
            :sort-direction="filters?.direction || 'desc'"
            @row-click="openDetail"
        >
            <template #created_at="{ row }">
                {{ formatDateTimeSimple(row.created_at) }}
            </template>
            <template #direction="{ row }">
                <div class="flex flex-wrap items-center gap-1">
                    <span
                        v-if="row.to_outlet_id === currentOutletId"
                        class="badge badge-success text-[11px] inline-flex items-center gap-1"
                    >
                        <FontAwesomeIcon :icon="faArrowDown" class="text-[10px]" />
                        Mutasi Masuk
                    </span>
                    <span
                        v-else-if="row.from_outlet_id === currentOutletId"
                        class="badge badge-warning text-[11px] inline-flex items-center gap-1"
                    >
                        <FontAwesomeIcon :icon="faArrowUp" class="text-[10px]" />
                        Mutasi Keluar
                    </span>
                    <span v-else class="badge badge-gray text-[11px]">-</span>
                    <span
                        v-if="row.initiation_type === 'pull'"
                        class="badge badge-info text-[10px]"
                    >
                        Request
                    </span>
                </div>
            </template>
            <template #counterparty="{ row }">
                <div v-if="row.to_outlet_id === currentOutletId" class="text-xs">
                    <span class="text-slate-400">Asal:</span>
                    <span class="font-medium text-slate-700 ml-1">{{
                        row.from_outlet?.name || row.fromOutlet?.name || '-'
                    }}</span>
                </div>
                <div v-else-if="row.from_outlet_id === currentOutletId" class="text-xs">
                    <span class="text-slate-400">Tujuan:</span>
                    <span class="font-medium text-slate-700 ml-1">{{
                        row.to_outlet?.name || row.toOutlet?.name || '-'
                    }}</span>
                </div>
                <div v-else class="text-xs text-slate-600">
                    {{ row.from_outlet?.name || '-' }} ➔ {{ row.to_outlet?.name || '-' }}
                </div>
            </template>
            <template #route="{ row }">
                <div class="text-xs text-slate-700 font-medium flex items-center gap-1.5">
                    <span>{{ row.from_outlet?.name || row.fromOutlet?.name || '-' }}</span>
                    <FontAwesomeIcon :icon="faArrowRight" class="text-[10px] text-slate-400" />
                    <span>{{ row.to_outlet?.name || row.toOutlet?.name || '-' }}</span>
                    <span
                        v-if="row.initiation_type === 'pull'"
                        class="badge badge-info text-[10px]"
                    >
                        Request
                    </span>
                </div>
            </template>
            <template #items_count="{ row }">
                {{ row.items_count ?? row.items?.length ?? 0 }} Item
            </template>
            <template #transfer_mode="{ row }">
                <span
                    class="badge text-[11px]"
                    :class="row.transfer_mode === 'two_step' ? 'badge-purple' : 'badge-info'"
                >
                    {{ row.transfer_mode === 'two_step' ? '2-Langkah' : '1-Langkah' }}
                </span>
            </template>
            <template #status="{ row }">
                <span class="badge" :class="getColor('StockTransferStatus', row.status)">
                    {{ getLabel('StockTransferStatus', row.status) }}
                </span>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <!-- Edit Draf / Revisi Ditolak -->
                    <button
                        v-if="
                            (row.status === $enums.StockTransferStatus.Draft && row.can_edit) ||
                            (row.status === $enums.StockTransferStatus.Rejected && row.can_edit)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        :title="
                            row.status === $enums.StockTransferStatus.Rejected
                                ? 'Revisi & Ajukan Ulang Mutasi'
                                : 'Edit atau Terapkan Draf Mutasi'
                        "
                        @click="openEditFromRow(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>{{
                            row.status === $enums.StockTransferStatus.Rejected ? 'Revisi' : 'Edit'
                        }}</span>
                    </button>

                    <!-- Proses Permintaan Masuk (Gudang) -->
                    <button
                        v-if="
                            row.status === $enums.StockTransferStatus.Requested &&
                            row.can_approve
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Cetak Picking List & Validasi Permintaan"
                        @click="openDetail(row)"
                    >
                        <span>Proses</span>
                    </button>

                    <!-- Review Pengajuan Mutasi (Pending) -->
                    <button
                        v-if="
                            row.status === $enums.StockTransferStatus.Pending &&
                            row.can_approve
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Review & Otorisasi Mutasi"
                        @click="openDetail(row)"
                    >
                        <span>Review</span>
                    </button>

                    <!-- Terima Barang Mutasi -->
                    <button
                        v-if="
                            row.status === $enums.StockTransferStatus.InTransit &&
                            row.can_receive
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Terima Barang Mutasi Masuk"
                        @click="openDetail(row)"
                    >
                        <FontAwesomeIcon :icon="faBoxOpen" />
                        <span>Terima</span>
                    </button>

                    <!-- Cetak Bukti Mutasi PDF -->
                    <button
                        v-if="
                            row.status !== $enums.StockTransferStatus.Draft &&
                            row.status !== $enums.StockTransferStatus.Void &&
                            row.status !== $enums.StockTransferStatus.Rejected
                        "
                        type="button"
                        class="btn btn-flat btn-sm text-slate-600 hover:text-red-600 h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Cetak Bukti Mutasi Stok"
                        @click="exportPdf(row.id)"
                    >
                        <FontAwesomeIcon :icon="faFilePdf" />
                        <span>Cetak</span>
                    </button>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="transfers.links"
                :from="transfers.from"
                :to="transfers.to"
                :total="transfers.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed } from 'vue'
import axios from 'axios'
import { router, usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faArrowDown,
    faArrowUp,
    faArrowRight,
    faBoxOpen,
    faFilePdf,
    faPencil,
    faSnowflake,
} from '@fortawesome/free-solid-svg-icons'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import TransferForm from './Components/TransferForm.vue'
import TransferDetail from './Components/TransferDetail.vue'
import TransferReceiveForm from './Components/TransferReceiveForm.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { usePopUpStore } from '@/store/popup'
import { useEnum } from '@/Composable/useEnum'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'

const page = usePage()
const popUpStore = usePopUpStore()
const { getLabel, getColor } = useEnum()

const props = defineProps({
    transfers: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
    businessOutlets: {
        type: Array,
        default: () => [],
    },
    accessibleOutletIds: {
        type: Array,
        default: () => [],
    },
    transferSettings: {
        type: Object,
        default: () => ({
            transfer_mode: 'direct',
            show_hpp: true,
            allow_stock_request: false,
            allow_partial_fulfillment: false,
        }),
    },
    incomingRequestsCount: {
        type: Number,
        default: 0,
    },
    canViewHpp: {
        type: Boolean,
        default: false,
    },
    isSupervisionEnabled: {
        type: Boolean,
        default: false,
    },
    allowNegativeStock: {
        type: Boolean,
        default: false,
    },
})

const currentOutletId = computed(() => {
    return (
        props.filters?.outlet_id ||
        page.props.selectedOutlet?.id ||
        page.props.auth?.selected_outlet?.id ||
        null
    )
})

const isSelectedOutletFrozen = computed(() => {
    if (!currentOutletId.value) return false
    const match = (props.businessOutlets || []).find(
        o => String(o.id) === String(currentOutletId.value)
    )
    return Boolean(match?.is_stock_frozen)
})

const setTab = type => {
    router.get(
        route('inventory.transfers.index'),
        {
            ...props.filters,
            transfer_type: type === 'all' ? undefined : type,
            page: 1,
        },
        { preserveState: true, preserveScroll: true }
    )
}

const headers = computed(() => {
    if (currentOutletId.value) {
        return [
            { label: 'Nomor Transfer', field: 'transfer_number', sortable: true },
            { label: 'Tanggal', field: 'created_at', slot: 'created_at', sortable: true },
            { label: 'Arah', field: 'direction', slot: 'direction', sortable: false },
            {
                label: 'Asal / Tujuan',
                field: 'counterparty',
                slot: 'counterparty',
                sortable: false,
            },
            { label: 'Jumlah Item', field: 'items_count', slot: 'items_count', sortable: false },
            { label: 'Metode', field: 'transfer_mode', slot: 'transfer_mode', sortable: true },
            { label: 'Status', field: 'status', slot: 'status', sortable: true },
        ]
    }

    return [
        { label: 'Nomor Transfer', field: 'transfer_number', sortable: true },
        { label: 'Tanggal', field: 'created_at', slot: 'created_at', sortable: true },
        { label: 'Rute', field: 'route', slot: 'route', sortable: false },
        { label: 'Jumlah Item', field: 'items_count', slot: 'items_count', sortable: false },
        { label: 'Metode', field: 'transfer_mode', slot: 'transfer_mode', sortable: true },
        { label: 'Status', field: 'status', slot: 'status', sortable: true },
    ]
})

const openForm = (transferData = null) => {
    const isRejected = transferData?.status === 'rejected'
    popUpStore.open({
        title: transferData
            ? `${isRejected ? 'Revisi' : 'Edit'} Mutasi (${transferData.transfer_number})`
            : 'Buat Mutasi Stok',
        size: 'xl',
        component: TransferForm,
        props: {
            transferData,
            businessOutlets: props.businessOutlets,
            transferSettings: props.transferSettings,
            canViewHpp: props.canViewHpp,
            isSupervisionEnabled: props.isSupervisionEnabled,
            allowNegativeStock: props.allowNegativeStock,
        },
        events: {
            refresh: refreshData,
        },
    })
}

const openDraftForm = draft => {
    popUpStore.open({
        title: 'Lanjutkan Draf Mutasi Stok',
        subTitle: draft?.title || undefined,
        size: 'xl',
        component: TransferForm,
        props: {
            transferData: null,
            initialDraft: draft,
            businessOutlets: props.businessOutlets,
            transferSettings: props.transferSettings,
            canViewHpp: props.canViewHpp,
            isSupervisionEnabled: props.isSupervisionEnabled,
            allowNegativeStock: props.allowNegativeStock,
        },
        events: {
            refresh: refreshData,
        },
    })
}

useModuleDraftResume({
    documentType: 'stock_transfer',
    onOpenDraft: openDraftForm,
})

const openEditFromRow = row => {
    if (!row?.id) return
    const isRejected = row.status === 'rejected'
    popUpStore.open({
        title: row.transfer_number
            ? `${isRejected ? 'Revisi' : 'Edit'} Mutasi (${row.transfer_number})`
            : isRejected
              ? 'Revisi Mutasi Stok'
              : 'Edit Mutasi Stok',
        size: 'xl',
        component: TransferForm,
        requestKey: `transfer:edit:${row.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Draf Mutasi Stok',
        props: {
            transferData: null,
            businessOutlets: props.businessOutlets,
            transferSettings: props.transferSettings,
            canViewHpp: props.canViewHpp,
            isSupervisionEnabled: props.isSupervisionEnabled,
            allowNegativeStock: props.allowNegativeStock,
        },
        events: {
            refresh: refreshData,
        },
        loader: async ({ signal }) => {
            const response = await axios.get(route('inventory.transfers.show', row.id), { signal })
            const transferData = response.data?.data ?? response.data
            const rejected = transferData?.status === 'rejected'
            return {
                props: { transferData },
                title: transferData?.transfer_number
                    ? `${rejected ? 'Revisi' : 'Edit'} Mutasi (${transferData.transfer_number})`
                    : rejected
                      ? 'Revisi Mutasi Stok'
                      : 'Edit Mutasi Stok',
            }
        },
    })
}

const openDetail = row => {
    if (!row?.id) return
    popUpStore.open({
        title: 'Detail Mutasi Stok',
        subTitle: row.transfer_number ? `#${row.transfer_number}` : undefined,
        size: 'xl',
        component: TransferDetail,
        requestKey: `transfer:detail:${row.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Mutasi Stok',
        props: {
            transferId: row.id,
            canViewHpp: props.canViewHpp,
        },
        events: {
            refresh: refreshData,
            openEdit: data => openForm(data),
            openReceive: data => openReceive(data),
        },
        loader: async ({ signal }) => {
            const response = await axios.get(route('inventory.transfers.show', row.id), { signal })
            const transferData = response.data?.data ?? response.data
            return {
                props: { initialData: transferData },
                subTitle: transferData?.transfer_number
                    ? `#${transferData.transfer_number}`
                    : undefined,
            }
        },
    })
}

const openReceive = data => {
    popUpStore.open({
        title: 'Terima Barang Mutasi',
        size: 'xl',
        component: TransferReceiveForm,
        props: { transferData: data },
        events: {
            refresh: refreshData,
        },
    })
}

const exportPdf = id => {
    window.open(route('inventory.transfers.export.pdf', id), '_blank')
}

const refreshData = () => {
    router.reload({ only: ['transfers', 'incomingRequestsCount'] })
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
