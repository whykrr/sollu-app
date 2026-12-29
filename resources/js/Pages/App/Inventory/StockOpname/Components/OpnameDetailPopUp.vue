<template>
    <div>
        <div v-if="opname" class="space-y-3">
            <!-- Conditional Stepper (always shown for managed/SoD/rejected/voided) -->
            <DocumentProgressStepper
                v-if="showStepper"
                :steps="[
                    { key: 'in_progress', label: 'Hitung Fisik' },
                    { key: 'pending_approval', label: 'Menunggu' },
                    { key: 'approved', label: 'Selesai' },
                ]"
                :current-step="
                    opname.status === $enums.StockOpnameStatus.Approved
                        ? 'approved'
                        : opname.status === $enums.StockOpnameStatus.PendingApproval
                          ? 'pending_approval'
                          : 'in_progress'
                "
                :is-rejected="opname.status === $enums.StockOpnameStatus.Rejected"
                :is-voided="opname.status === $enums.StockOpnameStatus.Voided"
                :void-info="{
                    voided_at: opname.voided_at,
                    voided_by: opname.voided_by_user,
                    void_reason: opname.void_reason,
                }"
                :reject-info="{
                    rejected_at: opname.rejected_at,
                    rejected_by: opname.rejector,
                    notes: opname.rejection_reason,
                }"
            />

            <!-- Header Ringkasan -->
            <div
                class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-xs bg-slate-50/50 p-3 rounded-lg border border-slate-200"
            >
                <div>
                    <p class="text-slate-500">Nomor Opname</p>
                    <p class="font-bold text-slate-800 text-sm">{{ opname.opname_number }}</p>
                </div>
                <div>
                    <p class="text-slate-500">Status</p>
                    <span
                        class="badge"
                        :class="getColor('StockOpnameStatus', opname.status) || 'badge-gray'"
                    >
                        {{ getLabel('StockOpnameStatus', opname.status) }}
                    </span>
                </div>
                <div>
                    <p class="text-slate-500">Mode</p>
                    <div class="flex flex-wrap items-center gap-1 mt-0.5">
                        <span
                            class="badge text-[10px]"
                            :class="
                                opname.opname_mode === 'quick' ? 'badge-info' : 'badge-purple'
                            "
                        >
                            {{ opname.opname_mode === 'quick' ? 'Cepat' : 'Terkelola' }}
                        </span>
                        <span v-if="opname.is_blind_count" class="badge badge-gray text-[10px]">
                            Blind
                        </span>
                        <span
                            v-if="opname.auto_froze_outlet"
                            class="badge badge-warning text-[10px]"
                        >
                            Auto-Freeze
                        </span>
                    </div>
                </div>
                <div>
                    <p class="text-slate-500">Outlet</p>
                    <p class="font-semibold text-slate-700">{{ opname.outlet?.name || '-' }}</p>
                </div>
                <div>
                    <p class="text-slate-500">Tanggal Sesi</p>
                    <p class="text-slate-700">{{ formatDateTimeSimple(opname.created_at) }}</p>
                </div>
                <div>
                    <p class="text-slate-500">Dibuat Oleh</p>
                    <p class="text-slate-700">{{ opname.creator?.name || '-' }}</p>
                </div>
                <div v-if="opname.status === $enums.StockOpnameStatus.Rejected">
                    <p class="text-slate-500">Ditolak Oleh</p>
                    <p class="text-slate-700">{{ opname.rejector?.name || '-' }}</p>
                </div>
                <div v-else-if="opname.status === $enums.StockOpnameStatus.Voided">
                    <p class="text-slate-500">Dibatalkan Oleh</p>
                    <p class="text-slate-700">{{ opname.voided_by_user?.name || '-' }}</p>
                </div>
                <div v-else>
                    <p class="text-slate-500">Disetujui Oleh</p>
                    <p class="text-slate-700">{{ opname.approver?.name || '-' }}</p>
                </div>
                <div v-if="showHpp">
                    <p class="text-slate-500">Dampak Nilai Bersih</p>
                    <p
                        class="font-bold tabular-nums"
                        :class="
                            Number(opname.net_financial_impact ?? 0) > 0
                                ? 'text-emerald-600'
                                : Number(opname.net_financial_impact ?? 0) < 0
                                  ? 'text-danger'
                                  : 'text-slate-600'
                        "
                    >
                        {{ formatIDR(opname.net_financial_impact ?? 0) }}
                    </p>
                </div>
                <div
                    v-if="opname.notes"
                    class="col-span-2 sm:col-span-3 border-t border-slate-200 pt-2 mt-1"
                >
                    <p class="text-slate-500">Catatan Sesi</p>
                    <p class="whitespace-pre-line text-slate-700 mt-0.5">{{ opname.notes }}</p>
                </div>
            </div>

            <!-- Tabel Rincian Barang (inline or server-paginated for large sessions) -->
            <div class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="font-bold text-xs text-slate-700">
                        Rincian Barang ({{ opname.total_items_count ?? displayItems.length }})
                    </h4>
                    <div class="flex items-center gap-1.5">
                        <input
                            v-if="useServerPagination"
                            v-model="searchQuery"
                            type="text"
                            placeholder="Cari barang / SKU..."
                            class="form sm w-44 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main"
                        />
                        <button
                            v-if="can('inventory.opname.view')"
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            @click="exportPdf(opname.id)"
                        >
                            <FontAwesomeIcon :icon="faFilePdf" class="text-danger" />
                            <span>Ekspor PDF</span>
                        </button>
                    </div>
                </div>

                <div v-if="loadingItems" class="py-6 text-center text-xs text-slate-500">
                    <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-main mr-1.5" />
                    Memuat daftar barang...
                </div>

                <DrawerTableContainer v-else aria-label="Rincian barang stock opname">
                    <table class="w-full text-xs text-left min-w-[680px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[200px]">Barang</th>
                                <th
                                    v-if="!blindMasked"
                                    class="px-2.5 py-2 min-w-[95px] text-right"
                                >
                                    Saat Hitung
                                </th>
                                <th
                                    v-if="hasLiveDrift"
                                    class="px-2.5 py-2 min-w-[100px] text-right"
                                >
                                    Mutasi Berjalan
                                </th>
                                <th
                                    v-if="hasLiveDrift"
                                    class="px-2.5 py-2 min-w-[95px] text-right"
                                >
                                    Sistem Final
                                </th>
                                <th class="px-2.5 py-2 min-w-[90px] text-right">Fisik</th>
                                <th
                                    v-if="!blindMasked"
                                    class="px-2.5 py-2 min-w-[90px] text-right"
                                >
                                    Selisih
                                </th>
                                <th v-if="showHpp" class="px-2.5 py-2 min-w-[115px] text-right">
                                    Dampak Rp
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in displayItems"
                                :key="item.id || index"
                                class="align-top whitespace-nowrap hover:bg-slate-50/60"
                                :class="{
                                    'bg-red-50/30':
                                        !blindMasked &&
                                        item.difference_qty !== null &&
                                        Math.abs(Number(item.difference_qty)) > 0.0001,
                                }"
                            >
                                <td class="px-2.5 py-2 text-center text-slate-400 font-bold">
                                    {{ rowNumber(index) }}
                                </td>
                                <td class="px-2.5 py-2">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[210px] truncate"
                                        :title="item.inventory_item?.name"
                                    >
                                        {{ item.inventory_item?.name || '-' }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        SKU: {{ item.inventory_item?.sku || '-' }} •
                                        <span class="font-medium text-slate-600">
                                            {{ item.inventory_item?.uom?.name || '-' }}
                                        </span>
                                    </div>
                                </td>
                                <td
                                    v-if="!blindMasked"
                                    class="px-2.5 py-2 text-right font-medium text-slate-600 tabular-nums"
                                >
                                    {{ formatQty(item.system_qty) }}
                                </td>
                                <td
                                    v-if="hasLiveDrift"
                                    class="px-2.5 py-2 text-right tabular-nums text-slate-600"
                                >
                                    {{
                                        formatDifference(
                                            Number(item.concurrent_movement_delta ?? 0) +
                                                Number(item.late_pre_count_delta ?? 0)
                                        )
                                    }}
                                </td>
                                <td
                                    v-if="hasLiveDrift"
                                    class="px-2.5 py-2 text-right font-medium text-slate-700 tabular-nums"
                                >
                                    {{ formatQty(item.live_system_qty_at_approval) }}
                                </td>
                                <td class="px-2.5 py-2 text-right font-semibold text-slate-800 tabular-nums">
                                    {{ formatQty(item.actual_qty) }}
                                </td>
                                <td
                                    v-if="!blindMasked"
                                    class="px-2.5 py-2 text-right font-bold tabular-nums"
                                    :class="differenceColor(item.difference_qty)"
                                >
                                    {{ formatDifference(item.difference_qty) }}
                                </td>
                                <td
                                    v-if="showHpp"
                                    class="px-2.5 py-2 text-right font-semibold tabular-nums"
                                    :class="differenceColor(item.financial_impact)"
                                >
                                    {{ formatIDR(item.financial_impact ?? 0) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <div
                    v-if="useServerPagination && meta.last_page > 1"
                    class="flex items-center justify-between text-xs text-slate-600 pt-1"
                >
                    <div>
                        Menampilkan {{ meta.from || 0 }}–{{ meta.to || 0 }} dari
                        {{ meta.total || 0 }} barang
                    </div>
                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            class="btn btn-outline-secondary btn-sm !h-[28px] !px-2.5 cursor-pointer"
                            :disabled="meta.current_page <= 1 || loadingItems"
                            @click="fetchItems(meta.current_page - 1)"
                        >
                            Sebelumnya
                        </button>
                        <span class="px-2 tabular-nums">
                            {{ meta.current_page }} / {{ meta.last_page }}
                        </span>
                        <button
                            type="button"
                            class="btn btn-outline-secondary btn-sm !h-[28px] !px-2.5 cursor-pointer"
                            :disabled="meta.current_page >= meta.last_page || loadingItems"
                            @click="fetchItems(meta.current_page + 1)"
                        >
                            Berikutnya
                        </button>
                    </div>
                </div>
            </div>

            <!-- Ringkasan -->
            <div
                v-if="!blindMasked && !useServerPagination"
                class="grid grid-cols-2 sm:grid-cols-5 gap-2 p-3 bg-slate-50 border border-slate-200 rounded-lg text-xs"
            >
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Total Barang</div>
                    <div class="font-bold text-slate-800 text-sm mt-0.5 tabular-nums">
                        {{ summary.totalItems }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Cocok</div>
                    <div class="font-bold text-slate-700 text-sm mt-0.5 tabular-nums">
                        {{ summary.matched }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Berselisih</div>
                    <div class="font-bold text-slate-800 text-sm mt-0.5 tabular-nums">
                        {{ summary.diff }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Total Surplus</div>
                    <div class="font-bold text-emerald-600 text-sm mt-0.5 tabular-nums">
                        +{{ formatQty(summary.surplus) }}
                    </div>
                </div>
                <div class="text-center col-span-2 sm:col-span-1">
                    <div class="text-slate-500 text-[11px]">Total Defisit</div>
                    <div class="font-bold text-danger text-sm mt-0.5 tabular-nums">
                        -{{ formatQty(summary.shortage) }}
                    </div>
                </div>
            </div>
        </div>

        <!-- Approve Live Reconciliation Preview Modal -->
        <LiveReconciliationModal
            :show="showApprovePreview"
            title="Pratinjau Persetujuan Stock Opname"
            :preview="approvePreview"
            :is-loading="loadingPreview"
            :submitting="isProcessing"
            confirm-label="Ya, Setujui & Sesuaikan Stok"
            @close="showApprovePreview = false"
            @confirm="executeApprove"
        />

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                v-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.PendingApproval &&
                    opname.can_reject
                "
                type="button"
                class="btn btn-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="promptReject"
            >
                <FontAwesomeIcon :icon="faTimes" /> Tolak
            </button>
            <button
                v-else-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.Rejected &&
                    opname.can_delete
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="confirmDeleteRejected"
            >
                <FontAwesomeIcon :icon="faTrash" /> Hapus
            </button>
            <button
                v-else-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.Approved &&
                    opname.can_void
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="promptVoid"
            >
                <FontAwesomeIcon :icon="faBan" /> Void
            </button>

            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                :disabled="isProcessing"
                @click="close"
            >
                Tutup
            </button>

            <button
                v-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.Rejected &&
                    opname.can_edit
                "
                type="button"
                class="btn btn-main cursor-pointer"
                :disabled="isProcessing"
                @click="reopenForRevision"
            >
                <FontAwesomeIcon :icon="faRotateLeft" /> Revisi &amp; Hitung Ulang
            </button>
            <button
                v-else-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.PendingApproval &&
                    opname.can_approve
                "
                type="button"
                class="btn btn-main cursor-pointer"
                :disabled="isProcessing"
                @click="openApprovePreview"
            >
                <FontAwesomeIcon :icon="faCheck" /> Setujui
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { debounce } from 'lodash'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBan,
    faCheck,
    faTimes,
    faFilePdf,
    faTrash,
    faRotateLeft,
    faSpinner,
} from '@fortawesome/free-solid-svg-icons'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import LiveReconciliationModal from './LiveReconciliationModal.vue'
import { formatDateTimeSimple } from '@/Composable/date'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useStockOpname } from '@/Composable/useStockOpname'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'

const props = defineProps({
    opname: { type: Object, default: null },
})

const emit = defineEmits(['close', 'reopened'])
const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { can } = useAuth()
const { getLabel, getColor } = useEnum()
const { formatQty, formatDifference, differenceColor, isBlindMasked, calculateSummary } =
    useStockOpname()

const isMounted = ref(false)
const isProcessing = ref(false)
const loadingItems = ref(false)
const paginatedItems = ref([])
const searchQuery = ref('')
const meta = reactive({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 })

const showApprovePreview = ref(false)
const loadingPreview = ref(false)
const approvePreview = ref(null)

const blindMasked = computed(() => isBlindMasked(props.opname))
const showHpp = computed(() => Boolean(props.opname?.can_view_hpp) && !blindMasked.value)
const useServerPagination = computed(
    () => props.opname && !Array.isArray(props.opname.items)
)
const displayItems = computed(() =>
    useServerPagination.value ? paginatedItems.value : props.opname?.items || []
)

const hasLiveDrift = computed(
    () =>
        !blindMasked.value &&
        displayItems.value.some(
            it =>
                Math.abs(Number(it.concurrent_movement_delta ?? 0)) > 0.0001 ||
                Math.abs(Number(it.late_pre_count_delta ?? 0)) > 0.0001
        )
)

const showStepper = computed(() => {
    if (!props.opname) return false
    return (
        props.opname.opname_mode === 'managed' ||
        Boolean(props.opname.submitted_at) ||
        props.opname.status === 'pending_approval' ||
        props.opname.status === 'rejected' ||
        props.opname.status === 'voided'
    )
})

const summary = computed(() =>
    calculateSummary(displayItems.value, { isBlind: blindMasked.value })
)

const rowNumber = idx => (useServerPagination.value ? (meta.from || 1) + idx : idx + 1)

const fetchItems = async (page = 1) => {
    if (!props.opname?.id) return
    loadingItems.value = true
    try {
        const res = await axios.get(route('inventory.opnames.items.index', props.opname.id), {
            params: { page, per_page: 50, search: searchQuery.value || undefined },
        })
        paginatedItems.value = res.data?.data || []
        Object.assign(meta, res.data?.meta || {})
    } finally {
        loadingItems.value = false
    }
}

watch(
    searchQuery,
    debounce(() => {
        if (useServerPagination.value) fetchItems(1)
    }, 350)
)

onMounted(() => {
    isMounted.value = true
    if (useServerPagination.value) {
        fetchItems(1)
    }
})

const close = () => {
    popUpStore.close()
    emit('close')
}

const exportPdf = id => {
    window.open(route('inventory.opnames.export.pdf', id), '_blank')
}

const openApprovePreview = async () => {
    showApprovePreview.value = true
    loadingPreview.value = true
    approvePreview.value = null
    try {
        const res = await axios.get(
            route('inventory.opnames.reconciliation-preview', props.opname.id)
        )
        approvePreview.value = res.data?.data || null
    } catch {
        showApprovePreview.value = false
    } finally {
        loadingPreview.value = false
    }
}

const executeApprove = () => {
    if (!props.opname) return
    isProcessing.value = true
    router.post(
        route('inventory.opnames.approve', props.opname.id),
        { expected_version: props.opname.version },
        {
            preserveScroll: true,
            onSuccess: page => {
                if (!page.props.app?.flash?.failed) {
                    showApprovePreview.value = false
                    close()
                }
            },
            onFinish: () => {
                isProcessing.value = false
            },
        }
    )
}

const promptReject = () => {
    modalStore.open({
        title: 'Tolak Dokumen Stock Opname',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Dokumen yang ditolak tidak mengubah saldo stok. Jika sesi membekukan stok otomatis, outlet akan langsung dicairkan.',
            label: 'Alasan Penolakan',
            placeholder: 'Tuliskan alasan mengapa dokumen opname ini ditolak...',
            confirmText: 'Tolak Dokumen',
            confirmButtonClass: 'btn-danger',
            onConfirm: async reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.opnames.reject', props.opname.id),
                    { notes: reason },
                    {
                        preserveScroll: true,
                        onSuccess: page => {
                            if (!page.props.app?.flash?.failed) close()
                        },
                        onFinish: () => {
                            isProcessing.value = false
                        },
                    }
                )
            },
        },
    })
}

const reopenForRevision = () => {
    if (!props.opname) return
    modalStore.confirm({
        title: 'Revisi & Hitung Ulang Opname',
        message: `Dokumen ${props.opname.opname_number} akan dibuka kembali ke status Sedang Dihitung agar kamu dapat memperbaiki hasil fisik dan mengajukan ulang.`,
        confirmText: 'Ya, Buka Ulang',
        onConfirm: () => {
            isProcessing.value = true
            router.post(
                route('inventory.opnames.reopen', props.opname.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: page => {
                        if (!page.props.app?.flash?.failed) {
                            const reopened = {
                                ...props.opname,
                                status: 'in_progress',
                            }
                            close()
                            emit('reopened', reopened)
                        }
                    },
                    onFinish: () => {
                        isProcessing.value = false
                    },
                }
            )
        },
    })
}

const confirmDeleteRejected = () => {
    if (!props.opname) return
    modalStore.confirm({
        title: 'Hapus Stock Opname yang Ditolak',
        message: `Dokumen stock opname ${props.opname.opname_number} yang ditolak akan dihapus secara permanen. Lanjutkan?`,
        type: 'danger',
        confirmText: 'Ya, Hapus',
        onConfirm: () => {
            isProcessing.value = true
            router.delete(route('inventory.opnames.destroy', props.opname.id), {
                preserveScroll: true,
                onSuccess: page => {
                    if (!page.props.app?.flash?.failed) close()
                },
                onFinish: () => {
                    isProcessing.value = false
                },
            })
        },
    })
}

const promptVoid = () => {
    modalStore.open({
        title: 'Konfirmasi Pembatalan (Void) Stock Opname',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Membatalkan (Void) stock opname akan mengembalikan saldo stok dan dampak Laba Rugi ke kondisi semula.',
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tulis alasan pembatalan stock opname...',
            confirmText: 'Batalkan Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: async reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.opnames.void', props.opname.id),
                    { reason },
                    {
                        preserveScroll: true,
                        onSuccess: page => {
                            if (!page.props.app?.flash?.failed) close()
                        },
                        onFinish: () => {
                            isProcessing.value = false
                        },
                    }
                )
            },
        },
    })
}
</script>
