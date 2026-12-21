<template>
    <div>
        <div v-if="document" class="space-y-3">
            <DocumentProgressStepper
                v-if="showStepper"
                :steps="[
                    { key: 'draft', label: 'Draf' },
                    { key: 'pending_approval', label: 'Pengajuan' },
                    { key: 'approved', label: 'Selesai' },
                ]"
                :current-step="currentStep"
                :is-voided="document.status === $enums.OpeningBalanceStatus.Voided"
                :void-info="{
                    voided_at: document.voided_at,
                    voided_by: document.voided_by,
                    void_reason: document.void_reason,
                }"
                :is-rejected="document.status === $enums.OpeningBalanceStatus.Rejected"
                :reject-info="{
                    rejected_at: document.rejected_at,
                    rejected_by: document.rejected_by,
                    notes: document.rejection_reason,
                }"
            />

            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-xs bg-slate-50/50 p-3 rounded-lg border border-slate-200">
                <div>
                    <p class="text-slate-500">Nomor Dokumen</p>
                    <p class="font-bold text-slate-800">{{ document.document_number }}</p>
                </div>
                <div>
                    <p class="text-slate-500">Tipe Dokumen</p>
                    <span class="badge" :class="getColor('OpeningBalanceMode', document.mode) || 'badge-gray'">
                        {{ getLabel('OpeningBalanceMode', document.mode) }}
                    </span>
                </div>
                <div>
                    <p class="text-slate-500">Status</p>
                    <span class="badge" :class="getColor('OpeningBalanceStatus', document.status) || 'badge-gray'">
                        {{ getLabel('OpeningBalanceStatus', document.status) }}
                    </span>
                </div>
                <div>
                    <p class="text-slate-500">Outlet</p>
                    <p class="text-slate-700 font-medium">{{ document.outlet?.name || '-' }}</p>
                </div>
                <div>
                    <p class="text-slate-500">Tanggal Efektif</p>
                    <p class="text-slate-700">{{ formatDateTimeID(document.effective_date) }}</p>
                </div>
                <div>
                    <p class="text-slate-500">Dampak Akuntansi</p>
                    <span class="badge badge-info">Non-P&amp;L (Ekuitas Saldo Awal)</span>
                </div>
                <div>
                    <p class="text-slate-500">Dibuat Oleh</p>
                    <p class="text-slate-700">{{ document.creator?.name || '-' }}</p>
                </div>
                <div v-if="document.approver">
                    <p class="text-slate-500">Disetujui Oleh</p>
                    <p class="text-slate-700">{{ document.approver.name }}</p>
                </div>
                <div v-if="document.notes" class="col-span-2 sm:col-span-3 border-t border-slate-200 pt-2">
                    <p class="text-slate-500">Catatan</p>
                    <p class="text-slate-700 whitespace-pre-line">{{ document.notes }}</p>
                </div>
            </div>

            <!-- Info Rekalkulasi COGS Retroaktif -->
            <div
                v-if="document.recalculate_retroactive_cogs && document.retroactive_summary"
                class="rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-xs text-amber-900"
            >
                <strong>Rekalkulasi COGS Retroaktif Dijalankan:</strong>
                {{ document.retroactive_summary.affected_transactions || 0 }} transaksi
                ({{ document.retroactive_summary.affected_items || 0 }} baris item) periode
                {{ document.retroactive_summary.from_date }} s/d {{ document.retroactive_summary.to_date }}.
                <span v-if="canViewCost">
                    Selisih Total HPP:
                    <strong>{{ formatIDR(document.retroactive_summary.total_cogs_delta || 0) }}</strong>.
                </span>
            </div>

            <DrawerTableContainer aria-label="Rincian barang saldo awal">
                <table class="w-full text-xs text-left min-w-[700px] border-collapse">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap">
                        <tr>
                            <th class="px-2.5 py-2 min-w-[180px]">Barang</th>
                            <th class="px-2.5 py-2 text-center">Mode</th>
                            <th class="px-2.5 py-2 text-right">Stok Sebelum</th>
                            <th class="px-2.5 py-2 text-right">Selisih</th>
                            <th class="px-2.5 py-2 text-right">Stok Akhir</th>
                            <th v-if="canViewCost" class="px-2.5 py-2 text-right">HPP Lama</th>
                            <th v-if="canViewCost" class="px-2.5 py-2 text-right">HPP Baru</th>
                            <th v-if="canViewCost" class="px-2.5 py-2 text-right">Δ Nilai Aset</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr v-for="item in document.items" :key="item.id">
                            <td class="px-2.5 py-2">
                                <div class="font-semibold text-slate-800">{{ item.inventory_item?.name || '-' }}</div>
                                <div class="text-[11px] text-slate-400">
                                    {{ item.inventory_item?.product_item?.sku || '-' }} • {{ item.inventory_item?.uom?.name || 'Pcs' }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 text-center">
                                {{ modeShortLabel(item.input_mode) }}
                            </td>
                            <td class="px-2.5 py-2 text-right tabular-nums text-slate-600">
                                {{ item.stock_before_formatted ?? item.system_qty_snapshot }}
                            </td>
                            <td
                                class="px-2.5 py-2 text-right tabular-nums font-bold"
                                :class="
                                    Number(item.qty_delta) > 0
                                        ? 'text-emerald-600'
                                        : Number(item.qty_delta) < 0
                                          ? 'text-danger'
                                          : 'text-slate-400'
                                "
                            >
                                {{ Number(item.qty_delta) > 0 ? '+' : '' }}{{ item.qty_delta_formatted }}
                            </td>
                            <td class="px-2.5 py-2 text-right tabular-nums font-semibold text-slate-800">
                                {{ item.stock_after_formatted ?? item.target_qty ?? item.system_qty_snapshot }}
                            </td>
                            <td v-if="canViewCost" class="px-2.5 py-2 text-right tabular-nums text-slate-500">
                                {{ formatIDR(item.old_average_cost || 0) }}
                            </td>
                            <td v-if="canViewCost" class="px-2.5 py-2 text-right tabular-nums text-slate-800">
                                {{ formatIDR(item.new_average_cost ?? item.effective_unit_cost ?? 0) }}
                            </td>
                            <td
                                v-if="canViewCost"
                                class="px-2.5 py-2 text-right tabular-nums font-semibold"
                                :class="
                                    Number(item.value_delta) > 0
                                        ? 'text-emerald-700'
                                        : Number(item.value_delta) < 0
                                          ? 'text-danger'
                                          : 'text-slate-400'
                                "
                            >
                                {{ Number(item.value_delta) > 0 ? '+' : '' }}{{ formatIDR(item.value_delta || 0) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>
        </div>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                v-if="
                    document &&
                    (document.status === $enums.OpeningBalanceStatus.Draft ||
                        document.status === $enums.OpeningBalanceStatus.Rejected) &&
                    canDeleteDoc
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="confirmDelete"
            >
                <FontAwesomeIcon :icon="faTrash" />
                {{
                    document.status === $enums.OpeningBalanceStatus.Rejected
                        ? 'Hapus'
                        : 'Hapus Draf'
                }}
            </button>
            <button
                v-else-if="document && document.status === $enums.OpeningBalanceStatus.Approved && canDelete"
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="promptVoid"
            >
                <FontAwesomeIcon :icon="faBan" /> Void
            </button>

            <button
                v-if="document"
                type="button"
                class="btn btn-outline-secondary cursor-pointer inline-flex items-center gap-1.5"
                @click="exportPdf"
            >
                <FontAwesomeIcon :icon="faFilePdf" class="text-danger" />
                <span>Cetak Berita Acara</span>
            </button>

            <button type="button" class="btn btn-flat cursor-pointer" @click="close">
                Tutup
            </button>

            <button
                v-if="
                    document &&
                    (document.status === $enums.OpeningBalanceStatus.Draft ||
                        document.status === $enums.OpeningBalanceStatus.Rejected) &&
                    canEditDoc
                "
                type="button"
                class="btn btn-main cursor-pointer"
                @click="emit('edit', document)"
            >
                <FontAwesomeIcon :icon="faPencil" />
                {{
                    document.status === $enums.OpeningBalanceStatus.Rejected
                        ? 'Revisi'
                        : 'Edit Draf'
                }}
            </button>

            <template
                v-if="
                    document &&
                    document.status === $enums.OpeningBalanceStatus.PendingApproval &&
                    (canRejectDoc || canApproveDoc)
                "
            >
                <button
                    v-if="canRejectDoc"
                    type="button"
                    class="btn btn-danger cursor-pointer"
                    :disabled="isProcessing"
                    @click="promptReject"
                >
                    <FontAwesomeIcon :icon="faTimes" /> Tolak
                </button>
                <button
                    v-if="canApproveDoc"
                    type="button"
                    class="btn btn-main cursor-pointer"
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
import { computed, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { faBan, faCheck, faFilePdf, faPencil, faTimes, faTrash } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { formatDateTimeID } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'

const props = defineProps({
    document: { type: Object, default: null },
    canViewCost: { type: Boolean, default: true },
})

const emit = defineEmits(['edit'])

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()

const isMounted = ref(false)
const isProcessing = ref(false)
onMounted(() => {
    isMounted.value = true
})

const canUpdate = computed(() => can(enums.value?.PermissionEnum?.INVENTORY_OPENING_BALANCE_UPDATE || 'inventory.opening_balance.update'))
const canApproveDoc = computed(() => Boolean(props.document?.can_approve))
const canRejectDoc = computed(() => Boolean(props.document?.can_reject))
const canDelete = computed(() => can(enums.value?.PermissionEnum?.INVENTORY_OPENING_BALANCE_DELETE || 'inventory.opening_balance.delete'))
const canEditDoc = computed(() => {
    if (!props.document) return false
    if (typeof props.document.can_edit === 'boolean') return props.document.can_edit
    return props.document.status === 'draft' && canUpdate.value
})
const canDeleteDoc = computed(() => {
    if (!props.document) return false
    if (typeof props.document.can_delete === 'boolean') return props.document.can_delete
    return props.document.status === 'draft' && canDelete.value
})

const showStepper = computed(() => {
    if (!props.document) return false
    return (
        Boolean(props.document.requires_approval) ||
        ['rejected', 'voided'].includes(props.document.status)
    )
})

const currentStep = computed(() => {
    const s = props.document?.status
    if (s === 'approved') return 'approved'
    if (s === 'pending_approval') return 'pending_approval'
    return 'draft'
})

const modeShortLabel = mode =>
    ({ target: 'Target', delta: 'Delta', cost_only: 'Revaluasi HPP' })[mode] || mode

const close = () => popUpStore.close()
const exportPdf = () => {
    if (props.document?.id) {
        window.open(route('inventory.opening-balances.export.pdf', props.document.id), '_blank')
    }
}

const confirmDelete = () => {
    const isRejected = props.document?.status === 'rejected'
    modalStore.confirm({
        title: isRejected ? 'Hapus Saldo Awal yang Ditolak' : 'Hapus Draf Dokumen',
        message: isRejected
            ? 'Dokumen saldo awal yang ditolak ini akan dihapus permanen. Lanjutkan?'
            : 'Draf dokumen saldo awal ini akan dihapus permanen. Lanjutkan?',
        type: 'danger',
        confirmText: isRejected ? 'Ya, Hapus' : 'Ya, Hapus Draf',
        onConfirm: () => {
            isProcessing.value = true
            router.delete(route('inventory.opening-balances.destroy', props.document.id), {
                preserveScroll: true,
                onSuccess: p => {
                    if (!p.props.app?.flash?.failed) close()
                },
                onFinish: () => (isProcessing.value = false),
            })
        },
    })
}

const confirmApprove = () => {
    modalStore.confirm({
        title: 'Setujui Saldo Awal / Koreksi Migrasi',
        message: 'Stok & HPP akan segera diperbarui tanpa memengaruhi Laba Rugi. Lanjutkan?',
        confirmText: 'Ya, Setujui',
        onConfirm: () => {
            isProcessing.value = true
            router.post(
                route('inventory.opening-balances.approve', props.document.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: p => {
                        if (!p.props.app?.flash?.failed) close()
                    },
                    onFinish: () => (isProcessing.value = false),
                }
            )
        },
    })
}

const promptReject = () => {
    modalStore.open({
        title: 'Tolak Dokumen Saldo Awal',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description: 'Dokumen yang ditolak tidak mengubah stok maupun HPP.',
            label: 'Alasan Penolakan',
            confirmText: 'Tolak Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.opening-balances.reject', props.document.id),
                    { reason },
                    {
                        preserveScroll: true,
                        onSuccess: p => {
                            if (!p.props.app?.flash?.failed) close()
                        },
                        onFinish: () => (isProcessing.value = false),
                    }
                )
            },
        },
    })
}

const promptVoid = () => {
    modalStore.open({
        title: 'Void Dokumen Saldo Awal',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description:
                'Membatalkan dokumen ini akan membalik stok (Non-P&L), memulihkan HPP lama, dan membatalkan rekalkulasi COGS retroaktif jika sebelumnya dijalankan.',
            label: 'Alasan Pembatalan (Void)',
            confirmText: 'Batalkan Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.opening-balances.void', props.document.id),
                    { reason },
                    {
                        preserveScroll: true,
                        onSuccess: p => {
                            if (!p.props.app?.flash?.failed) close()
                        },
                        onFinish: () => (isProcessing.value = false),
                    }
                )
            },
        },
    })
}
</script>
