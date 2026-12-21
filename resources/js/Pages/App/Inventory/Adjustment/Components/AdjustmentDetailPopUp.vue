<template>
    <div>
        <div v-if="isLoading" class="space-y-2 animate-pulse">
            <div class="grid grid-cols-2 gap-2">
                <div class="h-12 bg-gray-200 rounded"></div>
                <div class="h-12 bg-gray-200 rounded"></div>
                <div class="h-12 bg-gray-200 rounded"></div>
                <div class="h-12 bg-gray-200 rounded"></div>
                <div class="h-12 bg-gray-200 rounded"></div>
                <div class="h-12 bg-gray-200 rounded"></div>
            </div>
            <div class="mt-2">
                <div class="h-6 bg-gray-200 rounded w-1/4 mb-2"></div>
                <div class="h-32 bg-gray-200 rounded"></div>
            </div>
        </div>
        <div v-else-if="adjustment" class="space-y-3">
            <!-- Stepper Progress & Alert Banner (hanya tampil jika butuh persetujuan atau ditolak/dibatalkan) -->
            <DocumentProgressStepper
                v-if="showProgressStepper"
                :steps="[
                    { key: 'draft', label: 'Draf' },
                    { key: 'pending_approval', label: 'Pengajuan' },
                    { key: 'approved', label: 'Selesai' },
                ]"
                :current-step="currentStepperStep"
                :is-voided="adjustment.status === $enums.AdjustmentStatus.Voided"
                :void-info="{
                    voided_at: adjustment.voided_at,
                    voided_by: adjustment.voidedBy || adjustment.voided_by,
                    void_reason: adjustment.void_reason,
                }"
                :is-rejected="adjustment.status === $enums.AdjustmentStatus.Rejected"
                :reject-info="{
                    rejected_at: adjustment.rejected_at || adjustment.approved_at,
                    rejected_by: adjustment.rejector || adjustment.approver,
                    notes: adjustment.rejection_reason || adjustment.notes,
                }"
            />

            <div
                class="grid grid-cols-2 gap-2 text-sm bg-slate-50/50 p-3 rounded-lg border border-slate-200"
            >
                <div>
                    <p class="text-xs text-slate-500">Nomor Dokumen</p>
                    <p class="font-bold text-slate-800">{{ adjustment.adjustment_number }}</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Status</p>
                    <span
                        class="badge"
                        :class="getColor('AdjustmentStatus', adjustment.status) || 'badge-gray'"
                    >
                        {{ getLabel('AdjustmentStatus', adjustment.status) }}
                    </span>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Tanggal Dibuat</p>
                    <p class="text-slate-700">{{ formatDateTimeSimple(adjustment.created_at) }}</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Dibuat Oleh</p>
                    <p class="text-slate-700">{{ adjustment.creator?.name || '-' }}</p>
                </div>
                <div class="col-span-2 sm:col-span-1">
                    <p class="text-xs text-slate-500">Outlet</p>
                    <p class="text-slate-700">{{ adjustment.outlet?.name || '-' }}</p>
                </div>
                <div class="col-span-2 sm:col-span-1">
                    <p class="text-xs text-slate-500">Dampak Akuntansi</p>
                    <span
                        class="badge"
                        :class="
                            adjustment.accounting_impact === 'opening_equity'
                                ? 'badge-info'
                                : 'badge-gray'
                        "
                    >
                        {{
                            adjustment.accounting_impact === 'opening_equity'
                                ? 'Non-P&L (Migrasi)'
                                : 'Operasional (P&L)'
                        }}
                    </span>
                </div>
                <div
                    v-if="adjustment.reclassified_at"
                    class="col-span-2 border-t border-sky-200 bg-sky-50/70 rounded p-2 text-xs text-sky-900"
                >
                    Direklasifikasi ke <strong>Non-P&amp;L (Migrasi)</strong> pada
                    {{ formatDateTimeSimple(adjustment.reclassified_at) }}
                    <span v-if="adjustment.reclassified_by?.name">
                        oleh {{ adjustment.reclassified_by.name }}
                    </span>
                    <div v-if="adjustment.reclassification_reason" class="text-[11px] text-sky-700 mt-0.5">
                        Alasan: {{ adjustment.reclassification_reason }}
                    </div>
                </div>
                <div
                    v-if="adjustment.approver"
                    class="col-span-2 border-t border-slate-200 pt-2 mt-1"
                >
                    <p class="text-xs text-slate-500">Diproses Oleh</p>
                    <p class="text-slate-700">
                        {{ adjustment.approver.name }}
                        <span v-if="adjustment.approved_at" class="text-xs text-slate-400">
                            ({{ formatDateTimeSimple(adjustment.approved_at) }})
                        </span>
                    </p>
                </div>
                <div v-if="adjustment.notes" class="col-span-2 border-t border-slate-200 pt-2 mt-1">
                    <p class="text-xs text-slate-500">Catatan</p>
                    <p class="whitespace-pre-line text-slate-700 text-xs">{{ adjustment.notes }}</p>
                </div>
            </div>

            <div>
                <h4 class="font-bold text-xs text-slate-700 mb-1.5">Daftar Barang Penyesuaian</h4>
                <DrawerTableContainer aria-label="Rincian barang penyesuaian stok">
                    <table class="w-full text-xs text-left min-w-[640px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 min-w-[210px]">Barang</th>
                                <th class="px-2.5 py-2 min-w-[130px]">Alasan</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Perubahan Qty</th>
                                <th
                                    v-if="
                                        adjustment.status === $enums.AdjustmentStatus.Approved ||
                                        adjustment.status === $enums.AdjustmentStatus.Voided
                                    "
                                    class="px-2.5 py-2 min-w-[105px] text-right"
                                >
                                    Stok Sebelum
                                </th>
                                <th
                                    v-if="
                                        adjustment.status === $enums.AdjustmentStatus.Approved ||
                                        adjustment.status === $enums.AdjustmentStatus.Voided
                                    "
                                    class="px-2.5 py-2 min-w-[105px] text-right"
                                >
                                    Stok Sesudah
                                </th>
                                <th class="px-2.5 py-2 min-w-[180px]">Catatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="item in adjustment.items"
                                :key="item.id"
                                class="align-top whitespace-nowrap hover:bg-slate-50/60"
                            >
                                <td class="px-2.5 py-2">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[220px] truncate"
                                        :title="item.inventory_item?.name"
                                    >
                                        {{ item.inventory_item?.name }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        SKU: {{ item.inventory_item?.sku || '-' }} •
                                        <span class="font-medium text-slate-600">
                                            {{ item.inventory_item?.uom?.name || '-' }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-2.5 py-2 text-slate-700">
                                    {{ getLabel('AdjustmentReason', item.reason) || '-' }}
                                </td>
                                <td
                                    class="px-2.5 py-2 text-right font-bold"
                                    :class="
                                        item.qty_change > 0 ? 'text-emerald-600' : 'text-danger'
                                    "
                                >
                                    {{ item.qty_change > 0 ? '+' : ''
                                    }}{{ item.qty_change_formatted }}
                                </td>
                                <td
                                    v-if="
                                        adjustment.status === $enums.AdjustmentStatus.Approved ||
                                        adjustment.status === $enums.AdjustmentStatus.Voided
                                    "
                                    class="px-2.5 py-2 text-right text-slate-600"
                                >
                                    {{ item.stock_before_formatted }}
                                </td>
                                <td
                                    v-if="
                                        adjustment.status === $enums.AdjustmentStatus.Approved ||
                                        adjustment.status === $enums.AdjustmentStatus.Voided
                                    "
                                    class="px-2.5 py-2 text-right font-semibold text-slate-800"
                                >
                                    {{ item.stock_after_formatted }}
                                </td>
                                <td class="px-2.5 py-2 text-slate-600">
                                    <div
                                        class="max-w-[200px] truncate"
                                        :title="item.description || '-'"
                                    >
                                        {{ item.description || '-' }}
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>
            </div>
        </div>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <!-- Left action: Delete button when Draft or Rejected -->
            <button
                v-if="
                    adjustment &&
                    (adjustment.status === $enums.AdjustmentStatus.Draft ||
                        adjustment.status === $enums.AdjustmentStatus.Rejected) &&
                    canDeleteDoc
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :title="
                    adjustment.status === $enums.AdjustmentStatus.Rejected
                        ? 'Hapus dokumen penyesuaian stok yang ditolak ini'
                        : 'Hapus draf penyesuaian stok ini'
                "
                :aria-label="
                    adjustment.status === $enums.AdjustmentStatus.Rejected
                        ? 'Hapus'
                        : 'Hapus Draf'
                "
                :disabled="isProcessing"
                @click="confirmDelete"
            >
                <FontAwesomeIcon :icon="faTrash" />
                {{
                    adjustment.status === $enums.AdjustmentStatus.Rejected
                        ? 'Hapus'
                        : 'Hapus Draf'
                }}
            </button>

            <!-- Left action: Void button when Approved (Selesai) -->
            <button
                v-else-if="
                    adjustment && adjustment.status === $enums.AdjustmentStatus.Approved && canVoid
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                title="Batalkan (Void) penyesuaian stok ini"
                aria-label="Void"
                :disabled="isProcessing"
                @click="promptVoid"
            >
                <FontAwesomeIcon :icon="faBan" /> Void
            </button>

            <!-- Reclassify / Undo Non-P&L (Owner / Lock permission only) -->
            <button
                v-if="
                    adjustment &&
                    adjustment.status === $enums.AdjustmentStatus.Approved &&
                    canReclassify &&
                    !adjustment.outlet?.opening_balance_locked_at &&
                    adjustment.accounting_impact !== 'opening_equity'
                "
                type="button"
                class="btn btn-outline-secondary cursor-pointer inline-flex items-center gap-1.5"
                :disabled="isProcessing"
                @click="promptReclassify"
            >
                <span>Reklasifikasi Non-P&amp;L</span>
            </button>
            <button
                v-else-if="
                    adjustment &&
                    adjustment.status === $enums.AdjustmentStatus.Approved &&
                    canReclassify &&
                    !adjustment.outlet?.opening_balance_locked_at &&
                    adjustment.accounting_impact === 'opening_equity' &&
                    adjustment.reclassified_at
                "
                type="button"
                class="btn btn-outline-secondary cursor-pointer inline-flex items-center gap-1.5"
                :disabled="isProcessing"
                @click="promptRevertReclassification"
            >
                <span>Kembalikan ke P&amp;L</span>
            </button>

            <!-- Cetak Berita Acara -->
            <button
                v-if="adjustment && canExport"
                type="button"
                class="btn btn-outline-secondary cursor-pointer inline-flex items-center gap-1.5"
                title="Cetak Berita Acara (PDF)"
                aria-label="Cetak Berita Acara"
                @click="exportPdf"
            >
                <FontAwesomeIcon :icon="faFilePdf" class="text-danger" />
                <span>Cetak Berita Acara</span>
            </button>

            <!-- Close action -->
            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                title="Tutup rincian dokumen"
                aria-label="Tutup"
                :disabled="isProcessing"
                @click="close"
            >
                Tutup
            </button>

            <!-- Right action: Edit Draft / Revise Rejected -->
            <button
                v-if="
                    adjustment &&
                    (adjustment.status === $enums.AdjustmentStatus.Draft ||
                        adjustment.status === $enums.AdjustmentStatus.Rejected) &&
                    canEditDoc
                "
                type="button"
                class="btn btn-main cursor-pointer"
                :title="
                    adjustment.status === $enums.AdjustmentStatus.Rejected
                        ? 'Revisi dan ajukan ulang penyesuaian stok ini'
                        : 'Edit atau ajukan draf penyesuaian stok ini'
                "
                :aria-label="
                    adjustment.status === $enums.AdjustmentStatus.Rejected
                        ? 'Revisi'
                        : 'Edit Draf'
                "
                :disabled="isProcessing"
                @click="openEdit"
            >
                <FontAwesomeIcon :icon="faPencil" />
                {{
                    adjustment.status === $enums.AdjustmentStatus.Rejected
                        ? 'Revisi'
                        : 'Edit Draf'
                }}
            </button>

            <!-- Right actions: Reject & Approve when PendingApproval (Pengajuan) -->
            <template
                v-if="
                    adjustment &&
                    adjustment.status === $enums.AdjustmentStatus.PendingApproval &&
                    (canRejectDoc || canApproveDoc)
                "
            >
                <button
                    v-if="canRejectDoc"
                    type="button"
                    class="btn btn-danger cursor-pointer"
                    title="Tolak pengajuan penyesuaian stok ini"
                    aria-label="Tolak"
                    :disabled="isProcessing"
                    @click="promptReject"
                >
                    <FontAwesomeIcon :icon="faTimes" /> Tolak
                </button>
                <button
                    v-if="canApproveDoc"
                    type="button"
                    class="btn btn-main cursor-pointer"
                    title="Setujui dan proses transaksi ini"
                    aria-label="Setujui"
                    :disabled="isProcessing"
                    @click="confirmApprove"
                >
                    <FontAwesomeIcon :icon="faCheck" /> Setujui
                </button>
            </template>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { router } from '@inertiajs/vue3'
import {
    faCheck,
    faTimes,
    faBan,
    faFilePdf,
    faPencil,
    faTrash,
} from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()

const emit = defineEmits(['edit'])

const isMounted = ref(false)
onMounted(() => {
    isMounted.value = true
})

const props = defineProps({
    adjustment: {
        type: Object,
        default: null,
    },
    isLoading: {
        type: Boolean,
        default: false,
    },
})

const isProcessing = ref(false)

const canEdit = computed(() =>
    can(enums.value?.PermissionEnum?.INVENTORY_ADJUST_UPDATE || 'inventory.adjust.update')
)
const canApproveDoc = computed(() => Boolean(props.adjustment?.can_approve))
const canRejectDoc = computed(() => Boolean(props.adjustment?.can_reject))
const canDelete = computed(() =>
    can(enums.value?.PermissionEnum?.INVENTORY_ADJUST_DELETE || 'inventory.adjust.delete')
)
const canEditDoc = computed(() => {
    if (!props.adjustment) return false
    if (typeof props.adjustment.can_edit === 'boolean') return props.adjustment.can_edit
    return (
        props.adjustment.status === (enums.value?.AdjustmentStatus?.Draft || 'draft') &&
        canEdit.value
    )
})
const canDeleteDoc = computed(() => {
    if (!props.adjustment) return false
    if (typeof props.adjustment.can_delete === 'boolean') return props.adjustment.can_delete
    return (
        props.adjustment.status === (enums.value?.AdjustmentStatus?.Draft || 'draft') &&
        canDelete.value
    )
})
const canVoid = computed(() =>
    can(enums.value?.PermissionEnum?.INVENTORY_ADJUST_DELETE || 'inventory.adjust.delete')
)
const canExport = computed(() =>
    can(enums.value?.PermissionEnum?.INVENTORY_ADJUST_VIEW || 'inventory.adjust.view')
)
const canReclassify = computed(() =>
    can(
        enums.value?.PermissionEnum?.INVENTORY_OPENING_BALANCE_LOCK ||
            'inventory.opening_balance.lock'
    )
)

const showProgressStepper = computed(() => {
    if (!props.adjustment) return false
    const status = props.adjustment.status
    const rejected = enums.value?.AdjustmentStatus?.Rejected || 'rejected'
    const voided = enums.value?.AdjustmentStatus?.Voided || 'voided'
    return Boolean(props.adjustment.requires_approval) || status === rejected || status === voided
})

const currentStepperStep = computed(() => {
    const status = props.adjustment?.status
    if (status === (enums.value?.AdjustmentStatus?.Approved || 'approved')) {
        return 'approved'
    }
    if (status === (enums.value?.AdjustmentStatus?.PendingApproval || 'pending_approval')) {
        return 'pending_approval'
    }
    return 'draft'
})

const openEdit = () => {
    if (!props.adjustment) return
    emit('edit', props.adjustment)
}

const confirmDelete = () => {
    const isRejected =
        props.adjustment?.status === (enums.value?.AdjustmentStatus?.Rejected || 'rejected')
    modalStore.confirm({
        title: isRejected
            ? 'Hapus Penyesuaian Stok yang Ditolak'
            : 'Hapus Draf Penyesuaian Stok',
        message: isRejected
            ? 'Dokumen penyesuaian stok yang ditolak ini akan dihapus secara permanen. Lanjutkan?'
            : 'Draf penyesuaian stok ini akan dihapus secara permanen. Lanjutkan?',
        type: 'danger',
        confirmText: isRejected ? 'Ya, Hapus' : 'Ya, Hapus Draf',
        onConfirm: () => {
            isProcessing.value = true
            router.delete(route('inventory.adjustments.destroy', props.adjustment.id), {
                preserveScroll: true,
                onSuccess: page => {
                    const flash = page.props.app?.flash || {}
                    if (!flash.failed) {
                        close()
                    }
                },
                onFinish: () => {
                    isProcessing.value = false
                },
            })
        },
    })
}

const exportPdf = () => {
    if (!props.adjustment?.id) return
    window.open(route('inventory.adjustments.export.pdf', props.adjustment.id), '_blank')
}

const close = () => {
    popUpStore.close()
}

const confirmApprove = () => {
    modalStore.open({
        title: 'Konfirmasi Persetujuan',
        message:
            'Apakah kamu yakin ingin menyetujui penyesuaian ini? Stok barang akan segera diperbarui.',
        confirmText: 'Ya, Setujui',
        confirmButtonClass: 'btn btn-main',
        onConfirm: () => {
            executeApprove()
        },
    })
}

const executeApprove = () => {
    isProcessing.value = true
    router.post(
        route('inventory.adjustments.approve', props.adjustment.id),
        {},
        {
            preserveScroll: true,
            onSuccess: page => {
                const flash = page.props.app?.flash || {}
                if (!flash.failed) {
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
        title: 'Tolak Penyesuaian Stok',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Penyesuaian stok yang ditolak tidak akan memotong atau menambah stok gudang.',
            label: 'Alasan Penolakan',
            placeholder: 'Tuliskan alasan mengapa penyesuaian ini ditolak...',
            confirmText: 'Tolak Penyesuaian',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: async reason => {
                executeReject(reason)
            },
        },
    })
}

const executeReject = reason => {
    isProcessing.value = true
    router.post(
        route('inventory.adjustments.reject', props.adjustment.id),
        { notes: reason },
        {
            preserveScroll: true,
            onSuccess: page => {
                const flash = page.props.app?.flash || {}
                if (!flash.failed) {
                    close()
                }
            },
            onFinish: () => {
                isProcessing.value = false
            },
        }
    )
}

const promptVoid = () => {
    modalStore.open({
        title: 'Konfirmasi Pembatalan (Void)',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Membatalkan (Void) penyesuaian stok akan mengembalikan pergerakan stok ke kondisi awal.',
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tulis alasan pembatalan dokumen...',
            confirmText: 'Batalkan Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: async reason => {
                executeVoid(reason)
            },
        },
    })
}

const executeVoid = reason => {
    isProcessing.value = true
    router.post(
        route('inventory.adjustments.void', props.adjustment.id),
        { reason },
        {
            preserveScroll: true,
            onSuccess: page => {
                const flash = page.props.app?.flash || {}
                if (!flash.failed) {
                    close()
                }
            },
            onFinish: () => {
                isProcessing.value = false
            },
        }
    )
}

const promptReclassify = () => {
    modalStore.open({
        title: 'Reklasifikasi ke Saldo Awal (Non-P&L)',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Dokumen ini akan dipindahkan ke Ekuitas Saldo Awal (Non-P&L) tanpa mengubah stok fisik maupun HPP. Dampak pada Laba Rugi langsung dibersihkan.',
            label: 'Alasan Reklasifikasi (min. 5 karakter)',
            placeholder: 'Contoh: Koreksi salah input stok awal saat migrasi...',
            confirmText: 'Reklasifikasi Non-P&L',
            confirmButtonClass: 'btn btn-main',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.adjustments.reclassify'),
                    { adjustment_ids: [props.adjustment.id], reason },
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

const promptRevertReclassification = () => {
    modalStore.open({
        title: 'Kembalikan ke Operasional (P&L)',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Dampak finansial dokumen ini akan dikembalikan ke beban/pemulihan operasional di Laporan Laba Rugi tanpa mengubah stok fisik.',
            label: 'Alasan Pembatalan Reklasifikasi (min. 5 karakter)',
            confirmText: 'Kembalikan ke P&L',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.adjustments.revert-reclassification', props.adjustment.id),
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
