<template>
    <div class="space-y-3">
        <DocumentProgressStepper
            v-if="showStepper"
            :steps="[
                { key: $enums.StockConsumptionStatus.Draft, label: 'Draf' },
                { key: $enums.StockConsumptionStatus.PendingApproval, label: 'Pengajuan' },
                { key: $enums.StockConsumptionStatus.Approved, label: 'Selesai' },
            ]"
            :current-step="currentStep"
            :is-voided="document.status === $enums.StockConsumptionStatus.Voided"
            :void-info="{
                voided_at: document.voided_at,
                voided_by: document.voider?.name || document.voided_by,
                void_reason: document.void_reason,
            }"
            :is-rejected="document.status === $enums.StockConsumptionStatus.Rejected"
            :reject-info="{
                rejected_at: document.rejected_at,
                rejected_by: document.rejector?.name || document.rejected_by,
                notes: document.rejection_reason,
            }"
        />

        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-xs bg-slate-50/60 p-3 rounded-lg border border-slate-200">
            <div>
                <p class="text-slate-500">Nomor Dokumen</p>
                <p class="font-bold text-slate-800">{{ document.consumption_number }}</p>
            </div>
            <div>
                <p class="text-slate-500">Kategori</p>
                <span
                    class="badge"
                    :class="getColor('StockConsumptionCategory', document.category) || 'badge-gray'"
                >
                    {{ getLabel('StockConsumptionCategory', document.category) }}
                </span>
            </div>
            <div>
                <p class="text-slate-500">Status</p>
                <span
                    class="badge"
                    :class="getColor('StockConsumptionStatus', document.status) || 'badge-gray'"
                >
                    {{ getLabel('StockConsumptionStatus', document.status) }}
                </span>
            </div>
            <div>
                <p class="text-slate-500">Outlet</p>
                <p class="text-slate-700 font-medium">{{ document.outlet?.name || '-' }}</p>
            </div>
            <div>
                <p class="text-slate-500">Tanggal Pemakaian</p>
                <p class="text-slate-700">{{ formatDateID(document.consumption_date) }}</p>
            </div>
            <div v-if="canViewCost">
                <p class="text-slate-500">Total Beban (OPEX)</p>
                <p class="font-bold text-danger tabular-nums">{{ formatIDR(document.total_cost) }}</p>
            </div>
            <div>
                <p class="text-slate-500">Penerima / PIC</p>
                <p class="text-slate-700 font-medium">{{ document.recipient_name || '-' }}</p>
            </div>
            <div>
                <p class="text-slate-500">Departemen</p>
                <p class="text-slate-700">{{ document.department_name || '-' }}</p>
            </div>
            <div v-if="document.notes" class="col-span-2 sm:col-span-3 border-t border-slate-200 pt-2">
                <p class="text-slate-500">Catatan</p>
                <p class="text-slate-700 whitespace-pre-line">{{ document.notes }}</p>
            </div>
        </div>

        <DrawerTableContainer aria-label="Daftar barang pemakaian internal">
            <table class="w-full text-xs text-left min-w-[640px] border-collapse">
                <thead
                    class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                >
                    <tr>
                        <th class="px-2.5 py-2 min-w-[200px]">Barang</th>
                        <th class="px-2.5 py-2 text-right">Qty</th>
                        <th v-if="canViewCost" class="px-2.5 py-2 text-right">HPP / Unit</th>
                        <th v-if="canViewCost" class="px-2.5 py-2 text-right">Total</th>
                        <th class="px-2.5 py-2 min-w-[140px]">Catatan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    <tr v-for="item in document.items" :key="item.id" class="whitespace-nowrap">
                        <td class="px-2.5 py-2 font-medium text-slate-800">
                            <div
                                class="max-w-[220px] truncate"
                                :title="item.inventory_item?.name"
                            >
                                {{ item.inventory_item?.name || '-' }}
                            </div>
                        </td>
                        <td class="px-2.5 py-2 text-right tabular-nums text-slate-700">
                            {{ item.qty }} {{ item.inventory_item?.uom?.name || '' }}
                        </td>
                        <td
                            v-if="canViewCost"
                            class="px-2.5 py-2 text-right tabular-nums text-slate-600"
                        >
                            {{ formatIDR(item.unit_cost) }}
                        </td>
                        <td
                            v-if="canViewCost"
                            class="px-2.5 py-2 text-right tabular-nums font-semibold text-slate-800"
                        >
                            {{ formatIDR(item.total_cost) }}
                        </td>
                        <td class="px-2.5 py-2 text-slate-600">
                            <div class="max-w-[180px] truncate" :title="item.notes || ''">
                                {{ item.notes || '-' }}
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </DrawerTableContainer>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                v-if="
                    (document.status === $enums.StockConsumptionStatus.Draft ||
                        document.status === $enums.StockConsumptionStatus.Rejected) &&
                    canDeleteDoc
                "
                type="button"
                class="btn btn-flat text-danger mr-auto cursor-pointer"
                :disabled="isProcessing"
                @click="remove"
            >
                <FontAwesomeIcon :icon="faTrash" />
                {{
                    document.status === $enums.StockConsumptionStatus.Rejected
                        ? 'Hapus'
                        : 'Hapus Draf'
                }}
            </button>
            <button
                v-else-if="document.status === $enums.StockConsumptionStatus.Approved && canDelete"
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
                    (document.status === $enums.StockConsumptionStatus.Draft ||
                        document.status === $enums.StockConsumptionStatus.Rejected) &&
                    canEditDoc
                "
                type="button"
                class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                @click="$emit('edit', document)"
            >
                <FontAwesomeIcon :icon="faPencil" />
                <span>{{
                    document.status === $enums.StockConsumptionStatus.Rejected
                        ? 'Revisi'
                        : 'Edit Draf'
                }}</span>
            </button>

            <button
                v-if="
                    document.status === $enums.StockConsumptionStatus.PendingApproval &&
                    canRejectDoc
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
                    document.status === $enums.StockConsumptionStatus.PendingApproval &&
                    canApproveDoc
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
    canViewCost: { type: Boolean, default: true },
})
defineEmits(['edit'])

const { can } = useAuth()
const { getLabel, getColor, enums } = useEnum()
const modalStore = useModalStore()
const popUpStore = usePopUpStore()
const isMounted = ref(false)
const isProcessing = ref(false)

const statusEnum = computed(() => enums.value?.StockConsumptionStatus || {})
const permEnum = computed(() => enums.value?.PermissionEnum || {})

const canUpdate = computed(() => can(permEnum.value.INVENTORY_CONSUMPTION_UPDATE))
const canDelete = computed(() => can(permEnum.value.INVENTORY_CONSUMPTION_DELETE))
const canApproveDoc = computed(() => Boolean(props.document?.can_approve))
const canRejectDoc = computed(() => Boolean(props.document?.can_reject))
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
        window.open(route('inventory.consumptions.export.pdf', props.document.id), '_blank')
    }
}

const approve = () => {
    modalStore.confirm({
        title: 'Setujui Pemakaian Internal',
        message: `Stok akan berkurang dan dicatat sebagai beban pemakaian internal untuk ${props.document.consumption_number}. Lanjutkan?`,
        confirmText: 'Ya, Setujui',
        onConfirm: () => {
            isProcessing.value = true
            router.post(
                route('inventory.consumptions.approve', props.document.id),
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
        title: 'Tolak Pemakaian Internal',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description: 'Dokumen yang ditolak tidak mengubah stok maupun beban operasional.',
            label: 'Alasan Penolakan',
            placeholder: 'Tuliskan alasan penolakan...',
            confirmText: 'Tolak Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.consumptions.reject', props.document.id),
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
        title: 'Void Pemakaian Internal',
        component: markRaw(ReasonPromptModal),
        showFooter: false,
        props: {
            description:
                'Membatalkan dokumen ini akan mengembalikan stok ke saldo dan membalik beban operasional secara simetris.',
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tuliskan alasan pembatalan dokumen...',
            confirmText: 'Void Dokumen',
            confirmButtonClass: 'btn btn-danger',
            onConfirm: reason => {
                isProcessing.value = true
                router.post(
                    route('inventory.consumptions.void', props.document.id),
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
            ? 'Hapus Pemakaian Internal yang Ditolak'
            : 'Hapus Draf Pemakaian Internal',
        message: isRejected
            ? `Hapus dokumen ${props.document.consumption_number} yang ditolak secara permanen?`
            : `Hapus draf ${props.document.consumption_number}?`,
        type: 'danger',
        confirmText: isRejected ? 'Ya, Hapus' : 'Ya, Hapus Draf',
        onConfirm: () => {
            isProcessing.value = true
            router.delete(route('inventory.consumptions.destroy', props.document.id), {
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
