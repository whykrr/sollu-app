<template>
    <MainPage v-feature="$enums.FeatureEnum.STOCK_CONVERSIONS">
        <template #header>
            <MainPageHeader
                title="Konversi Stok"
                description="Pecah atau gabung stok antar kemasan dan barang dengan perhitungan HPP otomatis di tokomu"
            />
        </template>

        <template #filter>
            <Filter
                :filters="filters"
                :allow-cross-outlet="allowCrossOutletConversion"
                @create="openForm()"
                @templates="openTemplates()"
                @freeze="openFreezeModal()"
                @resume-draft="openDraftForm"
            />
        </template>

        <!-- Quick Filter Tabs Kondisional (khusus saat lintas outlet aktif & outlet terpilih) -->
        <div
            v-if="
                allowCrossOutletConversion &&
                (currentOutletId || incomingRequestsCount > 0 || conversionSettings?.allow_stock_request)
            "
            class="flex items-center gap-1 border-b border-slate-200 mb-2 px-1 text-xs overflow-x-auto"
        >
            <button
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px cursor-pointer whitespace-nowrap"
                :class="
                    !filters?.conversion_type || filters.conversion_type === 'all'
                        ? 'border-main text-main font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('all')"
            >
                Semua
            </button>
            <button
                v-if="conversionSettings?.allow_stock_request || incomingRequestsCount > 0"
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px flex items-center gap-1.5 cursor-pointer whitespace-nowrap"
                :class="
                    filters?.conversion_type === 'incoming_requests'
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
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px cursor-pointer whitespace-nowrap"
                :class="
                    filters?.conversion_type === 'intra'
                        ? 'border-sky-600 text-sky-700 font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('intra')"
            >
                Dalam Outlet
            </button>
            <button
                v-if="currentOutletId"
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px flex items-center gap-1.5 cursor-pointer whitespace-nowrap"
                :class="
                    filters?.conversion_type === 'incoming'
                        ? 'border-emerald-600 text-emerald-700 font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('incoming')"
            >
                <span class="w-2 h-2 rounded-full bg-emerald-500 inline-block"></span>
                Konversi Masuk
            </button>
            <button
                v-if="currentOutletId"
                type="button"
                class="px-3 py-2 font-medium border-b-2 transition-colors -mb-px flex items-center gap-1.5 cursor-pointer whitespace-nowrap"
                :class="
                    filters?.conversion_type === 'outgoing'
                        ? 'border-amber-600 text-amber-700 font-semibold'
                        : 'border-transparent text-slate-500 hover:text-slate-700'
                "
                @click="setTab('outgoing')"
            >
                <span class="w-2 h-2 rounded-full bg-amber-500 inline-block"></span>
                Konversi Keluar
            </button>
        </div>

        <Table
            :headers="headers"
            :data="conversions.data"
            :action="true"
            :sort="filters?.sort || 'created_at'"
            :sort-direction="filters?.direction || 'desc'"
            @row-click="openDetail"
        >
            <template #created_at="{ row }">
                <span>{{ formatDateTimeSimple(row.created_at) }}</span>
            </template>
            <template #route="{ row }">
                <div
                    v-if="row.is_cross_outlet"
                    class="text-xs text-slate-700 font-medium flex items-center gap-1.5"
                >
                    <span>{{ row.from_outlet?.name || '-' }}</span>
                    <FontAwesomeIcon :icon="faArrowRight" class="text-[10px] text-slate-400" />
                    <span>{{ row.to_outlet?.name || '-' }}</span>
                </div>
                <span v-else class="text-xs text-slate-700">
                    {{ row.from_outlet?.name || '-' }}
                </span>
            </template>
            <template #scope="{ row }">
                <div class="flex flex-wrap items-center gap-1">
                    <span
                        class="badge text-[11px]"
                        :class="
                            getColor(
                                'StockConversionType',
                                row.conversion_type || 'one_to_one'
                            ) || 'badge-gray'
                        "
                    >
                        {{ formatTypeBadge(row.conversion_type) }}
                    </span>
                    <span
                        v-if="allowCrossOutletConversion"
                        class="badge text-[11px]"
                        :class="row.is_cross_outlet ? 'badge-purple' : 'badge-gray'"
                    >
                        {{ row.is_cross_outlet ? 'Lintas Outlet' : 'Dalam Outlet' }}
                    </span>
                    <span
                        v-if="row.initiation_type === 'pull'"
                        class="badge badge-info text-[10px]"
                    >
                        Request
                    </span>
                    <span
                        v-if="row.yield_percentage !== null && Number(row.yield_percentage) > 100.5"
                        class="badge badge-warning text-[10px]"
                        :title="`Hasil melebihi estimasi (${row.yield_percentage}%)`"
                    >
                        +{{ (Number(row.yield_percentage) - 100).toFixed(1) }}%
                    </span>
                </div>
            </template>
            <template #items_count="{ row }">
                <span>
                    {{
                        (row.conversion_type && row.conversion_type !== 'one_to_one'
                            ? row.lines_count
                            : row.items_count) ?? 0
                    }}
                    Item
                </span>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="getColor('StockConversionStatus', row.status) || 'badge-gray'"
                >
                    {{ getLabel('StockConversionStatus', row.status) }}
                </span>
            </template>
            <template #creator="{ row }">
                {{ row.creator?.name || '-' }}
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            (row.status === $enums.StockConversionStatus.Draft &&
                                can($enums.PermissionEnum.INVENTORY_CONVERSION_UPDATE)) ||
                            (row.status === $enums.StockConversionStatus.Rejected && row.can_edit)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        :title="
                            row.status === $enums.StockConversionStatus.Rejected
                                ? 'Revisi & Ajukan Ulang Konversi'
                                : 'Edit atau Terapkan Draf Konversi'
                        "
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>{{
                            row.status === $enums.StockConversionStatus.Rejected ? 'Revisi' : 'Edit'
                        }}</span>
                    </button>

                    <button
                        v-if="
                            row.status === $enums.StockConversionStatus.Requested &&
                            hasOutletAccess(row.from_outlet_id) &&
                            (!currentOutletId || row.from_outlet_id === currentOutletId) &&
                            (can($enums.PermissionEnum.INVENTORY_CONVERSION_VALIDATE) ||
                                can($enums.PermissionEnum.INVENTORY_CONVERSION_UPDATE))
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Cetak Picking List & Validasi Permintaan"
                        @click="openDetail(row)"
                    >
                        <FontAwesomeIcon :icon="faCheck" />
                        <span>Proses</span>
                    </button>

                    <button
                        v-if="
                            row.status === $enums.StockConversionStatus.PendingApproval &&
                            can($enums.PermissionEnum.INVENTORY_CONVERSION_VALIDATE)
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Review & Otorisasi Konversi"
                        @click="openDetail(row)"
                    >
                        <FontAwesomeIcon :icon="faCheck" />
                        <span>Review</span>
                    </button>

                    <button
                        v-if="
                            row.status === $enums.StockConversionStatus.WaitingReceipt &&
                            can($enums.PermissionEnum.INVENTORY_CONVERSION_RECEIVE) &&
                            hasOutletAccess(row.to_outlet_id) &&
                            (!currentOutletId || row.to_outlet_id === currentOutletId)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Konfirmasi Penerimaan Barang"
                        @click="openReceive(row)"
                    >
                        <FontAwesomeIcon :icon="faBoxOpen" />
                        <span>Terima</span>
                    </button>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="conversions.links"
                :from="conversions.from"
                :to="conversions.to"
                :total="conversions.total"
            />
        </template>
    </MainPage>
</template>

<script setup>
import { computed, markRaw } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faArrowRight, faBoxOpen, faCheck, faPencil } from '@fortawesome/free-solid-svg-icons'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import ConversionFormPopUp from './Components/ConversionFormPopUp.vue'
import ConversionDetailPopUp from './Components/ConversionDetailPopUp.vue'
import ConversionReceivePopUp from './Components/ConversionReceivePopUp.vue'
import ConversionTemplateManagerPopUp from './Components/ConversionTemplateManagerPopUp.vue'
import FreezeStockPopUp from '@/Components/Inventory/FreezeStockPopUp.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'

const page = usePage()
const popUpStore = usePopUpStore()
const { can, outlets: userOutlets, isRoot } = useAuth()
const { getLabel, getColor } = useEnum()

const hasOutletAccess = outletId => {
    if (isRoot.value) return true
    if (!outletId) return false
    return (userOutlets.value || []).some(o => String(o.id) === String(outletId))
}

const props = defineProps({
    conversions: {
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
    conversionSettings: {
        type: Object,
        default: () => ({
            workflow_mode: 'direct',
            allow_cross_outlet: false,
            show_hpp: true,
            allow_stock_request: false,
            allow_partial_fulfillment: false,
        }),
    },
    allowCrossOutletConversion: {
        type: Boolean,
        default: false,
    },
    incomingRequestsCount: {
        type: Number,
        default: 0,
    },
    businessOutlets: {
        type: Array,
        default: () => [],
    },
    canViewHpp: {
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

const headers = computed(() => [
    { label: 'No. Konversi', field: 'conversion_number', sortable: true },
    { label: 'Tanggal', field: 'created_at', slot: 'created_at', sortable: true },
    { label: 'Outlet / Rute', field: 'route', slot: 'route', sortable: false },
    { label: 'Tipe', field: 'scope', slot: 'scope', sortable: false, show: 'md' },
    { label: 'Jumlah Baris', field: 'items_count', slot: 'items_count', sortable: false },
    { label: 'Status', field: 'status', slot: 'status', sortable: true },
    { label: 'Pembuat', field: 'creator', slot: 'creator', sortable: false, show: 'lg' },
])

const formatTypeBadge = type => {
    if (type === 'many_to_one') return 'Banyak → 1'
    if (type === 'one_to_many') return '1 → Banyak'
    return '1 : 1'
}

const setTab = type => {
    router.get(
        route('inventory.conversions.index'),
        {
            ...props.filters,
            conversion_type: type === 'all' ? null : type,
            page: 1,
        },
        { preserveState: true, preserveScroll: true }
    )
}

const openDraftForm = draft => {
    popUpStore.open({
        title: 'Lanjutkan Draf Konversi Stok',
        subTitle: draft?.title || undefined,
        size: '2xl',
        component: ConversionFormPopUp,
        props: {
            conversionId: null,
            initialDraft: draft,
            requiresSupervision: props.requiresSupervision,
            conversionSettings: props.conversionSettings,
            allowCrossOutletConversion: props.allowCrossOutletConversion,
            businessOutlets: props.businessOutlets,
            canViewHpp: props.canViewHpp,
        },
        events: {
            refresh: () => router.reload({ preserveState: true, preserveScroll: true }),
        },
    })
}

useModuleDraftResume({
    documentType: 'stock_conversion',
    onOpenDraft: openDraftForm,
})

const openForm = (row = null) => {
    if (row?.id) {
        const isRejected = row.status === 'rejected'
        popUpStore.open({
            title: row.conversion_number
                ? `${isRejected ? 'Revisi' : 'Edit Draf'} ${row.conversion_number}`
                : isRejected
                  ? 'Revisi Konversi Stok'
                  : 'Edit Draf Konversi Stok',
            size: '2xl',
            component: markRaw(ConversionFormPopUp),
            requestKey: `conversion:edit:${row.id}`,
            skeleton: 'form',
            errorTitle: isRejected
                ? 'Gagal Memuat Konversi Stok'
                : 'Gagal Memuat Draf Konversi Stok',
            props: {
                conversionId: row.id,
                requiresSupervision: props.requiresSupervision,
                conversionSettings: props.conversionSettings,
                allowCrossOutletConversion: props.allowCrossOutletConversion,
                businessOutlets: props.businessOutlets,
                canViewHpp: props.canViewHpp,
            },
            events: {
                refresh: refreshData,
            },
            loader: async ({ signal }) => {
                const res = await axios.get(route('inventory.conversions.show', row.id), { signal })
                const data = res.data?.data ?? null
                const rejected = data?.status === 'rejected'
                return {
                    props: { initialData: data },
                    title: data?.conversion_number
                        ? `${rejected ? 'Revisi' : 'Edit Draf'} ${data.conversion_number}`
                        : rejected
                          ? 'Revisi Konversi Stok'
                          : 'Edit Draf Konversi Stok',
                }
            },
        })
        return
    }

    popUpStore.open({
        title: 'Buat Konversi Stok',
        size: '2xl',
        component: markRaw(ConversionFormPopUp),
        props: {
            conversionId: null,
            requiresSupervision: props.requiresSupervision,
            conversionSettings: props.conversionSettings,
            allowCrossOutletConversion: props.allowCrossOutletConversion,
            businessOutlets: props.businessOutlets,
            canViewHpp: props.canViewHpp,
        },
        events: {
            refresh: refreshData,
        },
    })
}

const openDetail = row => {
    if (!row?.id) return
    popUpStore.open({
        title: 'Detail Konversi Stok',
        subTitle: row.conversion_number ? `#${row.conversion_number}` : undefined,
        size: 'xl',
        component: markRaw(ConversionDetailPopUp),
        requestKey: `conversion:detail:${row.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Konversi Stok',
        props: {
            conversionId: row.id,
            canViewHpp: props.canViewHpp,
        },
        events: {
            refresh: refreshData,
            openEdit: data => openForm(data),
            openReceive: data => openReceive(data),
        },
        loader: async ({ signal }) => {
            const res = await axios.get(route('inventory.conversions.show', row.id), { signal })
            const data = res.data?.data ?? null
            return {
                props: { initialPayload: res.data },
                subTitle: data?.conversion_number ? `#${data.conversion_number}` : undefined,
            }
        },
    })
}

const openReceive = row => {
    if (!row?.id) return
    popUpStore.open({
        title: 'Konfirmasi Penerimaan Konversi',
        subTitle: row.conversion_number ? `#${row.conversion_number}` : undefined,
        size: 'xl',
        component: markRaw(ConversionReceivePopUp),
        requestKey: `conversion:receive:${row.id}`,
        skeleton: 'form',
        errorTitle: 'Gagal Memuat Data Penerimaan',
        props: {
            conversionId: row.id,
            canViewHpp: props.canViewHpp,
        },
        events: {
            refresh: refreshData,
        },
        loader: async ({ signal }) => {
            const res = await axios.get(route('inventory.conversions.show', row.id), { signal })
            const data = res.data?.data ?? null
            return {
                props: { initialData: data },
                subTitle: data?.conversion_number ? `#${data.conversion_number}` : undefined,
            }
        },
    })
}

const openTemplates = () => {
    popUpStore.open({
        title: 'Template Rasio Konversi',
        size: 'xl',
        component: markRaw(ConversionTemplateManagerPopUp),
        requestKey: 'conversion:templates',
        skeleton: 'table',
        errorTitle: 'Gagal Memuat Template Konversi',
        loader: async ({ signal }) => {
            const res = await axios.get(route('inventory.conversions.templates.index'), {
                params: { limit: 50 },
                signal,
            })
            return {
                props: { initialTemplates: res.data?.data || [] },
            }
        },
    })
}

const openFreezeModal = () => {
    popUpStore.open({
        title: 'Kelola Pembekuan Stok',
        size: 'md',
        component: markRaw(FreezeStockPopUp),
    })
}

const refreshData = () => {
    router.reload({ only: ['conversions', 'incomingRequestsCount'] })
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
