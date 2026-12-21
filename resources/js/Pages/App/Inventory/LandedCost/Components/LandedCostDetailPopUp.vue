<template>
    <div class="space-y-3">
        <DocumentProgressStepper
            v-if="showStepper"
            :steps="[
                { key: $enums.LandedCostStatus.Draft, label: 'Draf' },
                { key: $enums.LandedCostStatus.PendingApproval, label: 'Pengajuan' },
                { key: $enums.LandedCostStatus.Approved, label: 'Selesai' },
            ]"
            :current-step="currentStep"
            :is-voided="document.status === $enums.LandedCostStatus.Voided"
            :void-info="{
                voided_at: document.voided_at,
                voided_by: document.voider?.name || document.voided_by,
                void_reason: document.void_reason,
            }"
            :is-rejected="document.status === $enums.LandedCostStatus.Rejected"
            :reject-info="{
                rejected_at: document.rejected_at,
                rejected_by: document.rejector?.name || document.rejected_by,
                notes: document.rejection_reason,
            }"
        />

        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-xs bg-slate-50/60 p-3 rounded-lg border border-slate-200">
            <div>
                <p class="text-slate-500">Nomor Dokumen</p>
                <p class="font-bold text-slate-800">{{ document.landed_cost_number }}</p>
            </div>
            <div>
                <p class="text-slate-500">Metode Alokasi</p>
                <p class="text-slate-700 font-medium">
                    {{ getLabel('LandedCostAllocationMethod', document.allocation_method) }}
                </p>
            </div>
            <div>
                <p class="text-slate-500">Status</p>
                <span
                    class="badge"
                    :class="getColor('LandedCostStatus', document.status) || 'badge-gray'"
                >
                    {{ getLabel('LandedCostStatus', document.status) }}
                </span>
            </div>
            <div>
                <p class="text-slate-500">Outlet</p>
                <p class="text-slate-700 font-medium">{{ document.outlet?.name || '-' }}</p>
            </div>
            <div>
                <p class="text-slate-500">Tanggal Efektif</p>
                <p class="text-slate-700">{{ formatDateID(document.effective_date) }}</p>
            </div>
            <div>
                <p class="text-slate-500">Vendor / Ekspedisi</p>
                <p class="text-slate-700">{{ document.vendor_name || '-' }}</p>
            </div>
            <div v-if="document.reference_number">
                <p class="text-slate-500">Ref. Tagihan</p>
                <p class="text-slate-700">{{ document.reference_number }}</p>
            </div>
            <div v-if="linkedReceiptLabels.length > 0" class="col-span-2 sm:col-span-3 border-t border-slate-200 pt-2">
                <p class="text-slate-500 mb-1">Surat Jalan (GR) Tertaut</p>
                <div class="flex flex-wrap gap-1.5">
                    <span
                        v-for="label in linkedReceiptLabels"
                        :key="label"
                        class="badge badge-gray"
                    >
                        {{ label }}
                    </span>
                </div>
            </div>
            <div v-if="document.notes" class="col-span-2 sm:col-span-3 border-t border-slate-200 pt-2">
                <p class="text-slate-500">Catatan</p>
                <p class="text-slate-700 whitespace-pre-line">{{ document.notes }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 text-xs">
            <div class="rounded-lg border border-slate-200 bg-white p-2.5">
                <div class="text-slate-500">Total Biaya Tambahan</div>
                <div class="font-bold text-slate-800 tabular-nums">
                    {{ formatIDR(document.total_charge_amount) }}
                </div>
            </div>
            <div class="rounded-lg border border-emerald-200 bg-emerald-50/60 p-2.5">
                <div class="text-emerald-700">Kapitalisasi ke HPP (Non-P&amp;L)</div>
                <div class="font-bold text-emerald-800 tabular-nums">
                    {{ formatIDR(document.total_capitalized_amount) }}
                </div>
            </div>
            <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-2.5">
                <div class="text-amber-700">Varians HPP (Stok Terjual)</div>
                <div class="font-bold text-amber-800 tabular-nums">
                    {{ formatIDR(document.total_expensed_variance_amount) }}
                </div>
            </div>
        </div>

        <!-- Tabel Rincian Biaya Tambahan -->
        <div v-if="document.charges?.length" class="space-y-1.5">
            <h4 class="text-xs font-bold text-slate-700 uppercase tracking-wide">
                Rincian Biaya Tambahan
            </h4>
            <DrawerTableContainer aria-label="Rincian komponen biaya tambahan">
                <table class="w-full text-xs text-left min-w-[540px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                    >
                        <tr>
                            <th class="px-2.5 py-2">Jenis Biaya</th>
                            <th class="px-2.5 py-2 min-w-[220px]">Deskripsi</th>
                            <th class="px-2.5 py-2 text-right">Nominal</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr v-for="c in document.charges" :key="c.id" class="whitespace-nowrap">
                            <td class="px-2.5 py-2">
                                <span
                                    class="badge"
                                    :class="getColor('LandedCostChargeType', c.charge_type) || 'badge-gray'"
                                >
                                    {{ getLabel('LandedCostChargeType', c.charge_type) }}
                                </span>
                            </td>
                            <td class="px-2.5 py-2 text-slate-700">
                                <div class="max-w-[260px] truncate" :title="c.description">
                                    {{ c.description || '-' }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 text-right tabular-nums font-semibold text-slate-800">
                                {{ formatIDR(c.amount) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>
        </div>

        <!-- Tabel Hasil Alokasi per Item -->
        <div class="space-y-1.5">
            <h4 class="text-xs font-bold text-slate-700 uppercase tracking-wide">
                Hasil Alokasi per Item
            </h4>
            <DrawerTableContainer aria-label="Hasil alokasi biaya tambahan per item">
                <table class="w-full text-xs text-left min-w-[700px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                    >
                        <tr>
                            <th class="px-2.5 py-2 min-w-[200px]">GR / Item</th>
                            <th class="px-2.5 py-2 text-right">Alokasi</th>
                            <th class="px-2.5 py-2 text-right">Kapitalisasi</th>
                            <th class="px-2.5 py-2 text-right">Varians HPP</th>
                            <th class="px-2.5 py-2 text-right">HPP Lama → Baru</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr v-for="a in document.allocations" :key="a.id" class="whitespace-nowrap">
                            <td class="px-2.5 py-2">
                                <div
                                    class="font-medium text-slate-800 max-w-[220px] truncate"
                                    :title="a.inventory_item?.name"
                                >
                                    {{ a.inventory_item?.name || '-' }}
                                </div>
                                <div class="text-[11px] text-slate-400">
                                    {{ a.goods_receipt?.receipt_number || '-' }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 text-right tabular-nums text-slate-800">
                                {{ formatIDR(a.allocated_amount) }}
                            </td>
                            <td class="px-2.5 py-2 text-right tabular-nums text-emerald-700 font-medium">
                                {{ formatIDR(a.capitalized_amount) }}
                            </td>
                            <td class="px-2.5 py-2 text-right tabular-nums text-amber-700 font-medium">
                                {{ formatIDR(a.expensed_variance_amount) }}
                            </td>
                            <td class="px-2.5 py-2 text-right tabular-nums text-slate-700">
                                {{ formatIDR(a.old_average_cost) }} → {{ formatIDR(a.new_average_cost) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>
        </div>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                v-if="
                    (document.status === $enums.LandedCostStatus.Draft ||
                        document.status === $enums.LandedCostStatus.Rejected) &&
                    canDeleteDoc
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="remove"
            >
                <FontAwesomeIcon :icon="faTrash" />
                {{
                    document.status === $enums.LandedCostStatus.Rejected ? 'Hapus' : 'Hapus Draf'
                }}
            </button>
            <button
                v-else-if="document.status === $enums.LandedCostStatus.Approved && canDelete"
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="voidDoc"
            >
                <FontAwesomeIcon :icon="faBan" /> Void
            </button>

            <button
                type="button"
                class="btn btn-outline-secondary cursor-pointer inline-flex items-center gap-1.5"
                @click="exportPdf"
            >
                <FontAwesomeIcon :icon="faFilePdf" class="text-danger" />
                <span>Cetak PDF</span>
            </button>

            <button type="button" class="btn btn-flat cursor-pointer" @click="close">
                Tutup
            </button>

            <button
                v-if="
                    (document.status === $enums.LandedCostStatus.Draft ||
                        document.status === $enums.LandedCostStatus.Rejected) &&
                    canEditDoc
                "
                type="button"
                class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                @click="$emit('edit', document)"
            >
                <FontAwesomeIcon :icon="faPencil" />
                <span>{{
                    document.status === $enums.LandedCostStatus.Rejected ? 'Revisi' : 'Edit Draf'
                }}</span>
            </button>

            <button
                v-if="
                    document.status === $enums.LandedCostStatus.PendingApproval && canRejectDoc
                "
                type="button"
                class="btn btn-danger cursor-pointer inline-flex items-center gap-1.5"
                :disabled="isProcessing"
                @click="reject"
            >
                <FontAwesomeIcon :icon="faTimes" />
                <span>Tolak</span>
            </button>

            <button
                v-if="
                    document.status === $enums.LandedCostStatus.PendingApproval && canApproveDoc
                "
                type="button"
                class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                :disabled="isProcessing"
                @click="approve"
            >
                <FontAwesomeIcon :icon="faCheck" />
                <span>Setujui</span>
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, markRaw, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBan,
    faCheck,
    faFilePdf,
    faPencil,
    faTimes,
    faTrash,
} from '@fortawesome/free-solid-svg-icons'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { formatDateID } from '@/Composable/date.js'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useModalStore } from '@/store/notification'
import { usePopUpStore } from '@/store/popup'

const props = defineProps({
    document: { type: Object, required: true },
})
defineEmits(['edit'])

const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()
const modalStore = useModalStore()
const popUpStore = usePopUpStore()
const isMounted = ref(false)
const isProcessing = ref(false)

const statusEnum = computed(() => enums.value?.LandedCostStatus || {})
const permEnum = computed(() => enums.value?.PermissionEnum || {})

const canUpdate = computed(() => can(permEnum.value.PURCHASE_LANDED_COST_UPDATE))
const canApproveDoc = computed(() => Boolean(props.document?.can_approve))
const canRejectDoc = computed(() => Boolean(props.document?.can_reject))
const canDelete = computed(() => can(permEnum.value.PURCHASE_LANDED_COST_DELETE))
const canEditDoc = computed(() => {
    if (!props.document) return false
    if (typeof props.document.can_edit === 'boolean') return props.document.can_edit
    return props.document.status === statusEnum.value.Draft && canUpdate.value
})
const canDeleteDoc = computed(() => {
    if (!props.document) return false
    if (typeof props.document.can_delete === 'boolean') return props.document.can_delete
    return props.document.status === statusEnum.value.Draft && canDelete.value
})

const linkedReceiptLabels = computed(() =>
    (props.document?.receipts || [])
        .map(r => r.goods_receipt?.receipt_number)
        .filter(Boolean)
)

const showStepper = computed(() => {
    const s = props.document?.status
    return (
        Boolean(props.document?.requires_approval) ||
        s === statusEnum.value.Rejected ||
        s === statusEnum.value.Voided
    )
})

const currentStep = computed(() => {
    const s = props.document?.status
    if (s === statusEnum.value.Approved) return statusEnum.value.Approved
    if (s === statusEnum.value.PendingApproval) return statusEnum.value.PendingApproval
    return statusEnum.value.Draft
})

const close = () => popUpStore.close()

const exportPdf = () => {
    if (props.document?.id) {
        window.open(route('inventory.landed-costs.export.pdf', props.document.id), '_blank')
    }
}

const approve = () => {
    modalStore.confirm({
        title: 'Setujui Biaya Tambahan Pembelian',
        message: `Kapitalisasi HPP sisa stok dan varians HPP stok terjual akan diterapkan untuk ${props.document.landed_cost_number}. Lanjutkan?`,
        confirmText: 'Ya, Setujui',
        onConfirm: () => {
            isProcessing.value = true
            router.post(
                route('inventory.landed-costs.approve', props.document.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: p => {
                        if (!p.props.app?.flash?.failed) close()
                    },
                    onFinish: () => {
                        isProcessing.value = false
                    },
                }
            )
        },
    })
}

const reject = () => {
    modalStore.open({
        title: 'Tolak Biaya Tambahan Pembelian',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description: 'Dokumen yang ditolak tidak mengubah HPP maupun laporan Laba Rugi.',
            label: 'Alasan Penolakan',
            placeholder: 'Tuliskan alasan penolakan...',
            confirmText: 'Tolak Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.landed-costs.reject', props.document.id),
                    { reason },
                    {
                        preserveScroll: true,
                        onSuccess: p => {
                            if (!p.props.app?.flash?.failed) close()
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

const voidDoc = () => {
    modalStore.open({
        title: 'Void Biaya Tambahan Pembelian',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description:
                'Membatalkan dokumen ini akan membalik kapitalisasi HPP stok tersisa dan varians HPP stok terjual secara simetris.',
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tuliskan alasan pembatalan dokumen...',
            confirmText: 'Void Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.landed-costs.void', props.document.id),
                    { reason },
                    {
                        preserveScroll: true,
                        onSuccess: p => {
                            if (!p.props.app?.flash?.failed) close()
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

const remove = () => {
    const isRejected = props.document?.status === statusEnum.value.Rejected
    modalStore.confirm({
        title: isRejected
            ? 'Hapus Biaya Tambahan yang Ditolak'
            : 'Hapus Draf Biaya Tambahan',
        message: isRejected
            ? `Hapus dokumen ${props.document.landed_cost_number} yang ditolak secara permanen?`
            : `Hapus draf ${props.document.landed_cost_number}?`,
        type: 'danger',
        confirmText: isRejected ? 'Ya, Hapus' : 'Ya, Hapus Draf',
        onConfirm: () => {
            isProcessing.value = true
            router.delete(route('inventory.landed-costs.destroy', props.document.id), {
                preserveScroll: true,
                onSuccess: p => {
                    if (!p.props.app?.flash?.failed) close()
                },
                onFinish: () => {
                    isProcessing.value = false
                },
            })
        },
    })
}

onMounted(() => {
    isMounted.value = true
})
</script>
