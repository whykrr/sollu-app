<template>
    <MainPage v-feature="$enums.FeatureEnum.INVENTORY_MANAGEMENT">
        <template #header>
            <MainPageHeader
                title="Saldo Awal & Migrasi"
                description="Catat inisiasi stok awal, koreksi salah input migrasi, dan revaluasi HPP."
            />
        </template>

        <template #filter>
            <div class="space-y-2">
                <!-- Outlet Opening Balance Lock Banner -->
                <div
                    v-if="lockedOutlets.length > 0"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-lg border border-amber-200 bg-amber-50/70 text-xs text-amber-800"
                >
                    <div class="flex items-center gap-2">
                        <FontAwesomeIcon :icon="faLock" class="text-amber-600 shrink-0" />
                        <span>
                            Saldo awal terkunci pada outlet:
                            <strong>{{ lockedOutlets.map(o => o.name).join(', ') }}</strong
                            >. Koreksi migrasi & reklasifikasi dinonaktifkan sampai kunci dibuka
                            oleh Pemilik.
                        </span>
                    </div>
                </div>

                <Filter
                    :filters="filters"
                    :outlets="outlets"
                    @create="openForm()"
                    @import="openImport()"
                    @manage-lock="openLockModal()"
                    @resume-draft="openDraftForm"
                />
            </div>
        </template>

        <Table
            :headers="headers"
            :data="documents.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            @row-click="openDetail"
        >
            <template #mode="{ row }">
                <span
                    class="badge"
                    :class="getColor('OpeningBalanceMode', row.mode) || 'badge-gray'"
                >
                    {{ getLabel('OpeningBalanceMode', row.mode) }}
                </span>
            </template>
            <template #source="{ row }">
                <span class="text-xs text-slate-600">
                    {{ sourceLabel(row.source) }}
                </span>
            </template>
            <template #effective_date="{ row }">
                <span>{{ formatDateTimeID(row.effective_date) }}</span>
            </template>
            <template #outlet="{ row }">
                <div class="flex items-center gap-1.5">
                    <span>{{ row.outlet?.name || '-' }}</span>
                    <FontAwesomeIcon
                        v-if="row.outlet?.opening_balance_locked_at"
                        :icon="faLock"
                        class="text-[10px] text-amber-600"
                        title="Saldo awal outlet dikunci"
                    />
                </div>
            </template>
            <template #items_count="{ row }">
                <span>{{ row.items_count }} Item</span>
            </template>
            <template #value_delta="{ row }">
                <span
                    v-if="canViewCost"
                    class="text-xs font-semibold tabular-nums whitespace-nowrap"
                    :class="
                        Number(row.items_sum_value_delta || 0) > 0
                            ? 'text-emerald-700'
                            : Number(row.items_sum_value_delta || 0) < 0
                              ? 'text-danger'
                              : 'text-slate-500'
                    "
                >
                    {{ Number(row.items_sum_value_delta || 0) > 0 ? '+' : ''
                    }}{{ formatIDR(Number(row.items_sum_value_delta || 0)) }}
                </span>
                <span v-else class="text-xs text-slate-400">-</span>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="getColor('OpeningBalanceStatus', row.status) || 'badge-gray'"
                >
                    {{ getLabel('OpeningBalanceStatus', row.status) }}
                </span>
            </template>
            <template #creator="{ row }">
                {{ row.creator?.name || '-' }}
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1.5 whitespace-nowrap" @click.stop>
                    <button
                        v-if="
                            (row.status === $enums.OpeningBalanceStatus.Draft &&
                                can($enums.PermissionEnum.INVENTORY_OPENING_BALANCE_UPDATE)) ||
                            (row.status === $enums.OpeningBalanceStatus.Rejected && row.can_edit)
                        "
                        type="button"
                        class="btn btn-highlight-main btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        :title="
                            row.status === $enums.OpeningBalanceStatus.Rejected
                                ? 'Revisi & Ajukan Ulang'
                                : 'Edit atau Ajukan Draf'
                        "
                        @click="openForm(row)"
                    >
                        <FontAwesomeIcon :icon="faPencil" />
                        <span>{{
                            row.status === $enums.OpeningBalanceStatus.Rejected
                                ? 'Revisi'
                                : 'Edit'
                        }}</span>
                    </button>

                    <button
                        v-if="
                            row.status === $enums.OpeningBalanceStatus.PendingApproval &&
                            can($enums.PermissionEnum.INVENTORY_OPENING_BALANCE_VALIDATE)
                        "
                        type="button"
                        class="btn btn-info btn-sm h-[30px] px-2.5 inline-flex items-center gap-1.5 cursor-pointer"
                        title="Review & Otorisasi Dokumen"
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
import { computed } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { faCheck, faLock, faPencil } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import OpeningBalanceFormPopUp from './Components/OpeningBalanceFormPopUp.vue'
import OpeningBalanceDetailPopUp from './Components/OpeningBalanceDetailPopUp.vue'
import OpeningBalanceImportPopUp from './Components/OpeningBalanceImportPopUp.vue'
import { formatDateTimeID } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'
import { useAutoOpenDocument } from '@/Composable/useAutoOpenDocument'
import { useModuleDraftResume } from '@/Composable/useModuleDraftResume'

const props = defineProps({
    documents: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    outlets: {
        type: Array,
        default: () => [],
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
    requiresSupervision: {
        type: Boolean,
        default: false,
    },
    canRetroactiveCogs: {
        type: Boolean,
        default: false,
    },
    canViewCost: {
        type: Boolean,
        default: true,
    },
})

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { can, selectedOutlet } = useAuth()
const { getLabel, getColor } = useEnum()

const lockedOutlets = computed(() => {
    const all = props.outlets || []
    const scoped = selectedOutlet.value
        ? all.filter(o => String(o.id) === String(selectedOutlet.value.id))
        : all
    return scoped.filter(o => Boolean(o.opening_balance_locked_at))
})

const headers = computed(() => {
    const cols = [
        { label: 'Nomor', field: 'document_number', sortable: true },
        { label: 'Tipe Dokumen', field: 'mode', slot: 'mode', sortable: true },
        { label: 'Sumber', field: 'source', slot: 'source', sortable: false, show: 'md' },
        { label: 'Tgl. Efektif', field: 'effective_date', slot: 'effective_date', sortable: true },
        { label: 'Outlet', slot: 'outlet', sortable: false },
        { label: 'Item', field: 'items_count', slot: 'items_count', sortable: false },
    ]
    if (props.canViewCost) {
        cols.push({
            label: 'Perubahan Aset (Non-P&L)',
            slot: 'value_delta',
            sortable: false,
            show: 'lg',
        })
    }
    cols.push(
        { label: 'Status', field: 'status', slot: 'status', sortable: true },
        { label: 'Dibuat Oleh', slot: 'creator', sortable: false, show: 'xl' }
    )
    return cols
})

const sourceLabel = source => {
    const map = {
        manual: 'Manual',
        product_wizard: 'Wizard Produk',
        product_import: 'Impor Produk',
        excel_import: 'Impor Excel',
    }
    return map[source] || source || '-'
}

const openDraftForm = draft => {
    popUpStore.open({
        title: 'Lanjutkan Draf Saldo Awal & Koreksi Migrasi',
        subTitle: draft?.title || undefined,
        size: '2xl',
        component: OpeningBalanceFormPopUp,
        props: {
            document: null,
            initialDraft: draft,
            outlets: props.outlets,
            requiresSupervision: props.requiresSupervision,
            canRetroactiveCogs: props.canRetroactiveCogs,
            canViewCost: props.canViewCost,
        },
    })
}

useModuleDraftResume({
    documentType: 'opening_balance',
    onOpenDraft: openDraftForm,
})

const openForm = (item = null) => {
    if (item?.id) {
        const isRejected = item.status === 'rejected'
        const hasFullData = Array.isArray(item.items)
        popUpStore.open({
            title: isRejected
                ? 'Revisi Saldo Awal & Koreksi Migrasi'
                : 'Edit Draf Saldo Awal & Koreksi Migrasi',
            subTitle: item.document_number ? `#${item.document_number}` : undefined,
            size: '2xl',
            component: OpeningBalanceFormPopUp,
            requestKey: `opening-balance:edit:${item.id}`,
            skeleton: 'form',
            errorTitle: 'Gagal Memuat Draf Saldo Awal',
            props: {
                document: hasFullData ? item : null,
                outlets: props.outlets,
                requiresSupervision: props.requiresSupervision,
                canRetroactiveCogs: props.canRetroactiveCogs,
                canViewCost: props.canViewCost,
            },
            loader: hasFullData
                ? undefined
                : async ({ signal }) => {
                      const response = await axios.get(
                          route('inventory.opening-balances.show', item.id),
                          { signal }
                      )
                      const docData = response.data?.data ?? response.data
                      return {
                          props: { document: docData },
                          subTitle: docData?.document_number
                              ? `#${docData.document_number}`
                              : undefined,
                      }
                  },
        })
        return
    }

    popUpStore.open({
        title: 'Buat Saldo Awal & Koreksi Migrasi',
        size: '2xl',
        component: OpeningBalanceFormPopUp,
        props: {
            document: null,
            outlets: props.outlets,
            requiresSupervision: props.requiresSupervision,
            canRetroactiveCogs: props.canRetroactiveCogs,
            canViewCost: props.canViewCost,
        },
    })
}

const openDetail = item => {
    if (!item?.id) return
    popUpStore.open({
        title: 'Detail Saldo Awal & Koreksi Migrasi',
        subTitle: item.document_number ? `#${item.document_number}` : undefined,
        size: 'xl',
        component: OpeningBalanceDetailPopUp,
        requestKey: `opening-balance:detail:${item.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Detail Saldo Awal',
        props: {
            canViewCost: props.canViewCost,
        },
        events: {
            edit: doc => openForm(doc),
        },
        loader: async ({ signal }) => {
            const response = await axios.get(route('inventory.opening-balances.show', item.id), {
                signal,
            })
            const docData = response.data?.data ?? response.data
            return {
                props: { document: docData },
                subTitle: docData?.document_number ? `#${docData.document_number}` : undefined,
            }
        },
    })
}

const openImport = () => {
    popUpStore.open({
        title: 'Impor Excel Saldo Awal & Koreksi Migrasi',
        size: 'lg',
        component: OpeningBalanceImportPopUp,
        props: {
            outlets: props.outlets,
            requiresSupervision: props.requiresSupervision,
        },
    })
}

const openLockModal = () => {
    const targetOutlet =
        (selectedOutlet.value
            ? props.outlets.find(o => String(o.id) === String(selectedOutlet.value.id))
            : null) ||
        props.outlets.find(o => String(o.id) === String(props.filters.outlet_id)) ||
        props.outlets[0]
    if (!targetOutlet) return

    const isLocked = Boolean(targetOutlet.opening_balance_locked_at)
    modalStore.confirm({
        title: isLocked ? 'Buka Kunci Saldo Awal Outlet' : 'Kunci Saldo Awal Outlet',
        message: isLocked
            ? `Buka kembali kunci saldo awal untuk outlet "${targetOutlet.name}"? Koreksi migrasi dan reklasifikasi Non-P&L akan kembali diizinkan.`
            : `Kunci saldo awal untuk outlet "${targetOutlet.name}" setelah migrasi selesai? Setelah dikunci, koreksi migrasi, revaluasi HPP, dan reklasifikasi Non-P&L akan ditolak untuk mencegah penyalahgunaan.`,
        type: isLocked ? 'warning' : 'danger',
        confirmText: isLocked ? 'Buka Kunci' : 'Ya, Kunci Saldo Awal',
        onConfirm: () => {
            const targetRoute = isLocked
                ? route('inventory.opening-balances.outlets.unlock', targetOutlet.id)
                : route('inventory.opening-balances.outlets.lock', targetOutlet.id)
            router.post(
                targetRoute,
                {
                    reason: isLocked
                        ? 'Dibuka kembali dari halaman Saldo Awal & Migrasi'
                        : 'Dikunci pasca-migrasi dari halaman Saldo Awal & Migrasi',
                },
                { preserveScroll: true }
            )
        },
    })
}

useAutoOpenDocument(id => openDetail({ id }))
</script>
