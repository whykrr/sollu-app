<template>
    <div>
        <div v-if="opname" class="space-y-3">
            <!-- Stepper Progress & Alert Banner -->
            <DocumentProgressStepper
                :steps="[
                    { key: 'in_progress', label: 'Hitung Fisik' },
                    { key: 'pending_approval', label: 'Menunggu' },
                    { key: 'approved', label: 'Disetujui' },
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
                    voided_by: opname.voided_by,
                    void_reason: opname.void_reason,
                }"
                :reject-info="{
                    rejected_at: opname.rejected_at || opname.approved_at,
                    rejected_by: opname.rejector || opname.approver,
                    notes: opname.rejection_reason || opname.notes,
                }"
            />

            <!-- Header Ringkasan Informasi -->
            <div
                class="grid grid-cols-2 gap-2 text-xs bg-slate-50/50 p-3 rounded-lg border border-slate-200"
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
                <div>
                    <p class="text-slate-500">Disetujui / Ditolak Oleh</p>
                    <p class="text-slate-700">{{ opname.approver?.name || '-' }}</p>
                </div>
                <div v-if="opname.notes" class="col-span-2 border-t border-slate-200 pt-2 mt-1">
                    <p class="text-slate-500">Catatan Sesi</p>
                    <p class="whitespace-pre-line text-slate-700 mt-0.5">{{ opname.notes }}</p>
                </div>
            </div>

            <!-- Tabel Data Fisik Stok -->
            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <h4 class="font-bold text-xs text-slate-700">Rincian Fisik Barang</h4>
                    <button
                        v-if="can('inventory.opname.view') || can('inventory.opname.export')"
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        @click="exportPdf(opname.id)"
                    >
                        <FontAwesomeIcon :icon="faFilePdf" class="text-danger" />
                        <span>Ekspor PDF</span>
                    </button>
                </div>

                <DrawerTableContainer aria-label="Rincian barang stock opname">
                    <table class="w-full text-xs text-left min-w-[640px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[220px]">Barang</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Stok Sistem</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Stok Fisik</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Selisih</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in opname.items"
                                :key="item.id || index"
                                class="align-top whitespace-nowrap hover:bg-slate-50/60"
                                :class="{
                                    'bg-red-50/40': Number(item.difference_qty) !== 0,
                                }"
                            >
                                <td class="px-2.5 py-2 text-center text-slate-400 font-bold">
                                    {{ index + 1 }}
                                </td>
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
                                <td class="px-2.5 py-2 text-right font-medium text-slate-600">
                                    {{ Number(item.system_qty ?? 0) }}
                                </td>
                                <td class="px-2.5 py-2 text-right font-semibold text-slate-800">
                                    {{ Number(item.actual_qty ?? 0) }}
                                </td>
                                <td
                                    class="px-2.5 py-2 text-right font-bold"
                                    :class="differenceColor(item.difference_qty)"
                                >
                                    {{ formatDifference(item.difference_qty) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>
            </div>

            <!-- Ringkasan Footer -->
            <div
                class="grid grid-cols-2 sm:grid-cols-5 gap-2 p-3 bg-slate-50 border border-slate-200 rounded-lg text-xs"
            >
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Total Barang</div>
                    <div class="font-bold text-slate-800 text-sm mt-0.5">
                        {{ summary.totalItems }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Cocok</div>
                    <div class="font-bold text-slate-700 text-sm mt-0.5">
                        {{ summary.matched }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Berselisih</div>
                    <div class="font-bold text-slate-800 text-sm mt-0.5">
                        {{ summary.diff }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Total Surplus</div>
                    <div class="font-bold text-emerald-600 text-sm mt-0.5">
                        +{{ summary.surplus }}
                    </div>
                </div>
                <div class="text-center col-span-2 sm:col-span-1">
                    <div class="text-slate-500 text-[11px]">Total Shortage</div>
                    <div class="font-bold text-danger text-sm mt-0.5">-{{ summary.shortage }}</div>
                </div>
            </div>
        </div>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <!-- Left action: Tolak when PendingApproval or Void when Approved -->
            <button
                v-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.PendingApproval &&
                    canRejectDoc
                "
                type="button"
                class="btn btn-danger mr-auto cursor-pointer"
                title="Tolak pengajuan stock opname ini"
                aria-label="Tolak"
                :disabled="isProcessing"
                @click="promptReject"
            >
                <FontAwesomeIcon :icon="faTimes" /> Tolak
            </button>
            <button
                v-else-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.Rejected &&
                    canDeleteDoc
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                title="Hapus dokumen stock opname yang ditolak ini"
                aria-label="Hapus"
                :disabled="isProcessing"
                @click="confirmDeleteRejected"
            >
                <FontAwesomeIcon :icon="faTrash" /> Hapus
            </button>
            <button
                v-else-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.Approved &&
                    canDelete
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                title="Batalkan (Void) stock opname ini"
                aria-label="Void"
                :disabled="isProcessing"
                @click="promptVoid"
            >
                <FontAwesomeIcon :icon="faBan" /> Void
            </button>

            <!-- Tutup Button -->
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

            <!-- Right action: Revisi & Hitung Ulang when Rejected -->
            <button
                v-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.Rejected &&
                    canEditDoc
                "
                type="button"
                class="btn btn-main cursor-pointer"
                title="Buka kembali opname untuk revisi & hitung ulang"
                aria-label="Revisi & Hitung Ulang"
                :disabled="isProcessing"
                @click="reopenForRevision"
            >
                <FontAwesomeIcon :icon="faRotateLeft" /> Revisi &amp; Hitung Ulang
            </button>

            <!-- Right action: Setujui when PendingApproval -->
            <button
                v-else-if="
                    opname &&
                    opname.status === $enums.StockOpnameStatus.PendingApproval &&
                    canApproveDoc
                "
                type="button"
                class="btn btn-main cursor-pointer"
                title="Setujui dan proses transaksi ini"
                aria-label="Setujui"
                :disabled="isProcessing"
                @click="confirmApprove"
            >
                <FontAwesomeIcon :icon="faCheck" /> Setujui
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBan,
    faCheck,
    faTimes,
    faFilePdf,
    faTrash,
    faRotateLeft,
} from '@fortawesome/free-solid-svg-icons'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { formatDateTimeSimple } from '@/Composable/date'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'

const props = defineProps({
    opname: {
        type: Object,
        default: null,
    },
})

const page = usePage()
const emit = defineEmits(['close', 'reopened'])
const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { enums, getLabel, getColor } = useEnum()

const isMounted = ref(false)
const isProcessing = ref(false)

onMounted(() => {
    isMounted.value = true
})

const can = permission => {
    return (
        page.props.auth?.permissions?.includes(permission) ||
        page.props.auth?.permissions?.includes('inventory.*') ||
        page.props.auth?.permissions?.includes('business.*') ||
        Boolean(page.props.auth?.user?.is_root_user)
    )
}

const canApproveDoc = computed(() => Boolean(props.opname?.can_approve))
const canRejectDoc = computed(() => Boolean(props.opname?.can_reject))
const canDelete = computed(() => can('inventory.opname.delete'))
const canEditDoc = computed(() => {
    if (!props.opname) return false
    if (typeof props.opname.can_edit === 'boolean') return props.opname.can_edit
    return (
        props.opname.status === (enums.value?.StockOpnameStatus?.InProgress || 'in_progress') &&
        can('inventory.opname.update')
    )
})
const canDeleteDoc = computed(() => {
    if (!props.opname) return false
    if (typeof props.opname.can_delete === 'boolean') return props.opname.can_delete
    return (
        props.opname.status === (enums.value?.StockOpnameStatus?.InProgress || 'in_progress') &&
        canDelete.value
    )
})

const summary = computed(() => {
    let totalItems = 0
    let matched = 0
    let diffCount = 0
    let surplus = 0
    let shortage = 0

    if (props.opname && props.opname.items) {
        totalItems = props.opname.items.length
        props.opname.items.forEach(item => {
            const diff = Number(item.difference_qty ?? 0)
            if (diff === 0) {
                matched++
            } else {
                diffCount++
                if (diff > 0) surplus += diff
                if (diff < 0) shortage += Math.abs(diff)
            }
        })
    }

    return {
        totalItems,
        matched,
        diff: diffCount,
        surplus: Number(surplus.toFixed(2)),
        shortage: Number(shortage.toFixed(2)),
    }
})

const differenceColor = diff => {
    const val = Number(diff ?? 0)
    if (val > 0) return 'text-emerald-600'
    if (val < 0) return 'text-danger'
    return 'text-slate-400'
}

const formatDifference = diff => {
    const val = Number(diff ?? 0)
    const formatted = Math.abs(val)
    if (val > 0) return '+' + formatted
    if (val < 0) return '-' + formatted
    return '0'
}

const exportPdf = id => {
    window.open(route('inventory.opnames.export.pdf', id), '_blank')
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
                            const id = props.opname.id
                            const number = props.opname.opname_number
                            close()
                            emit('reopened', { id, opname_number: number })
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

const close = () => {
    popUpStore.close()
    emit('close')
}

const confirmApprove = () => {
    modalStore.open({
        title: 'Konfirmasi Persetujuan Stok Opname',
        message:
            'Saldo stok persediaan di sistem akan disesuaikan dengan hasil penghitungan fisik ini. Apakah kamu yakin ingin menyetujuinya?',
        confirmText: 'Ya, Setujui',
        confirmButtonClass: 'btn btn-main',
        onConfirm: () => executeApprove(),
    })
}

const executeApprove = () => {
    if (!props.opname) return
    isProcessing.value = true

    const payload = {
        notes: props.opname.notes || '',
        items: (props.opname.items || []).map(i => ({
            inventory_item_id: i.inventory_item_id,
            system_qty: Number(i.system_qty ?? 0),
            actual_qty: Number(i.actual_qty ?? i.system_qty ?? 0),
        })),
    }

    router.post(route('inventory.opnames.approve', props.opname.id), payload, {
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
}

const promptReject = () => {
    modalStore.open({
        title: 'Tolak Dokumen Stok Opname',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Dokumen stok opname yang ditolak tidak akan mengubah saldo stok di sistem.',
            label: 'Alasan Penolakan',
            placeholder: 'Tuliskan alasan mengapa dokumen opname ini ditolak...',
            confirmText: 'Tolak Dokumen',
            confirmButtonClass: 'btn-danger',
            onConfirm: async reason => {
                executeReject(reason)
            },
        },
    })
}

const executeReject = reason => {
    if (!props.opname) return
    isProcessing.value = true
    router.post(
        route('inventory.opnames.reject', props.opname.id),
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
        title: 'Konfirmasi Pembatalan (Void) Stock Opname',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Membatalkan (Void) stock opname akan mengembalikan stok dan dampak Laba Rugi ke kondisi semula.',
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
