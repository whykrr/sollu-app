<template>
    <div class="space-y-3">
        <div v-if="transferData" class="space-y-3">
            <!-- Conditional DocumentProgressStepper (1:1 Konversi & Penyesuaian Stok) -->
            <DocumentProgressStepper
                v-if="showProgressStepper"
                :steps="stepperSteps"
                :current-step="currentStepperStep"
                :is-voided="transferData.status === 'void'"
                :void-info="{
                    voided_at: transferData.voided_at,
                    voided_by: transferData.voided_by_user,
                    void_reason: transferData.void_reason,
                }"
                :is-rejected="transferData.status === 'rejected'"
                :reject-info="{
                    rejected_at: transferData.rejected_at,
                    rejected_by: transferData.rejecter,
                    notes: transferData.rejection_reason || transferData.notes,
                }"
            />

            <!-- Header Info Card -->
            <div
                class="grid grid-cols-1 sm:grid-cols-3 gap-2 bg-slate-50 p-3 rounded-lg border border-slate-200 text-xs"
            >
                <div>
                    <span class="text-slate-500 font-medium">No. Dokumen Mutasi</span>
                    <p class="font-bold text-sm text-slate-900 mt-0.5">
                        {{ transferData.transfer_number }}
                    </p>
                </div>
                <div>
                    <span class="text-slate-500 font-medium">Metode Mutasi</span>
                    <div class="mt-0.5">
                        <span
                            class="badge text-xs"
                            :class="
                                transferData.transfer_mode === 'two_step'
                                    ? 'badge-purple'
                                    : 'badge-info'
                            "
                        >
                            {{
                                transferData.transfer_mode === 'two_step'
                                    ? 'Kirim & Terima (2-Langkah)'
                                    : 'Transfer Langsung (1-Langkah)'
                            }}
                        </span>
                    </div>
                </div>
                <div>
                    <span class="text-slate-500 font-medium">Status Dokumen</span>
                    <div class="mt-0.5 flex flex-wrap items-center gap-1">
                        <span
                            class="badge text-xs"
                            :class="getColor('StockTransferStatus', transferData.status)"
                        >
                            {{ getLabel('StockTransferStatus', transferData.status) }}
                        </span>
                        <span v-if="isPullRequest" class="badge badge-info text-[10px]">
                            Request
                        </span>
                    </div>
                </div>
                <div>
                    <span class="text-slate-500 font-medium">Outlet Asal (Pengirim)</span>
                    <p class="font-semibold text-slate-800 mt-0.5">
                        {{ transferData.from_outlet?.name || '-' }}
                    </p>
                </div>
                <div class="sm:col-span-2">
                    <span class="text-slate-500 font-medium">Outlet Tujuan (Penerima)</span>
                    <p class="font-semibold text-slate-800 mt-0.5">
                        {{ transferData.to_outlet?.name || '-' }}
                    </p>
                </div>
                <div v-if="transferData.notes" class="col-span-full pt-1 border-t border-slate-200">
                    <span class="text-slate-500 font-medium">Catatan Mutasi</span>
                    <p class="text-slate-700 mt-0.5 whitespace-pre-line">
                        {{ transferData.notes }}
                    </p>
                </div>
            </div>

            <!-- Audit Trail -->
            <div
                class="grid grid-cols-2 sm:grid-cols-4 gap-2 bg-white p-3 rounded-lg border border-slate-200 text-xs text-slate-600"
            >
                <div>
                    <span class="text-slate-400 block mb-0.5 font-medium">Dibuat Oleh</span>
                    <p class="font-semibold text-slate-800">
                        {{ transferData.requester?.name || '-' }}
                    </p>
                    <p class="text-[11px] text-slate-500">
                        {{ formatDate(transferData.created_at) }}
                    </p>
                </div>
                <div>
                    <span class="text-slate-400 block mb-0.5 font-medium">Disetujui Oleh</span>
                    <p class="font-semibold text-slate-800">
                        {{ transferData.approver?.name || '-' }}
                    </p>
                </div>
                <div>
                    <span class="text-slate-400 block mb-0.5 font-medium">Dikirim Oleh</span>
                    <p class="font-semibold text-slate-800">
                        {{ transferData.shipper?.name || '-' }}
                    </p>
                    <p v-if="transferData.shipped_at" class="text-[11px] text-slate-500">
                        {{ formatDate(transferData.shipped_at) }}
                    </p>
                </div>
                <div>
                    <span class="text-slate-400 block mb-0.5 font-medium">Diterima Oleh</span>
                    <p class="font-semibold text-slate-800">
                        {{ transferData.receiver?.name || '-' }}
                    </p>
                    <p v-if="transferData.received_at" class="text-[11px] text-slate-500">
                        {{ formatDate(transferData.received_at) }}
                    </p>
                </div>
            </div>

            <!-- Summary KPI Widgets -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                <div class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                    <span class="text-[11px] text-slate-500 font-medium block">Total Item</span>
                    <span class="text-base font-bold text-slate-800">{{
                        transferData.items?.length || 0
                    }}</span>
                </div>
                <div class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                    <span class="text-[11px] text-slate-500 font-medium block">Qty Dikirim</span>
                    <span class="text-base font-bold text-slate-800">{{ totalQtySent }}</span>
                </div>
                <div class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                    <span class="text-[11px] text-slate-500 font-medium block">Qty Diterima</span>
                    <span
                        class="text-base font-bold"
                        :class="isReceived ? 'text-emerald-600' : 'text-slate-400'"
                    >
                        {{ isReceived ? totalQtyReceived : '-' }}
                    </span>
                </div>
                <div
                    v-if="canViewHpp"
                    class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center"
                >
                    <span class="text-[11px] text-slate-500 font-medium block"
                        >Total Nilai HPP</span
                    >
                    <span class="text-base font-bold text-slate-800">
                        {{
                            transferData.total_cost !== null
                                ? formatCurrency(transferData.total_cost)
                                : '-'
                        }}
                    </span>
                </div>
                <div v-else class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                    <span class="text-[11px] text-slate-500 font-medium block">Total Selisih</span>
                    <span
                        class="text-base font-bold"
                        :class="totalDiscrepancy > 0 ? 'text-rose-600' : 'text-slate-400'"
                    >
                        {{ isReceived ? totalDiscrepancy : '-' }}
                    </span>
                </div>
            </div>

            <!-- Items List Table -->
            <div class="space-y-1.5">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-bold text-slate-800 uppercase tracking-wider">
                        Rincian Item Mutasi ({{ transferData.items?.length || 0 }})
                    </h3>
                </div>

                <DrawerTableContainer aria-label="Rincian item mutasi stok">
                    <table class="w-full text-xs text-left min-w-[640px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[200px]">Item / Bahan</th>
                                <th class="px-2.5 py-2 min-w-[85px] text-center">Satuan</th>
                                <th
                                    v-if="hasQtyAdjustment"
                                    class="px-2.5 py-2 min-w-[100px] text-right"
                                >
                                    Qty Diminta
                                </th>
                                <th class="px-2.5 py-2 min-w-[100px] text-right">
                                    {{ transferData.status === 'requested' ? 'Qty Diminta' : 'Qty Dikirim' }}
                                </th>
                                <th v-if="isReceived" class="px-2.5 py-2 min-w-[100px] text-right">
                                    Qty Diterima
                                </th>
                                <th v-if="isReceived" class="px-2.5 py-2 min-w-[95px] text-right">
                                    Selisih
                                </th>
                                <th v-if="canViewHpp" class="px-2.5 py-2 min-w-[115px] text-right">
                                    HPP / Unit
                                </th>
                                <th v-if="canViewHpp" class="px-2.5 py-2 min-w-[125px] text-right">
                                    Total Nilai
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, idx) in transferData.items"
                                :key="item.id"
                                class="align-top whitespace-nowrap hover:bg-slate-50/60"
                            >
                                <td class="px-2.5 py-2 text-center font-semibold text-slate-400">
                                    {{ idx + 1 }}
                                </td>
                                <td class="px-2.5 py-2">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[220px] truncate"
                                        :title="item.inventory_item?.name || '-'"
                                    >
                                        {{ item.inventory_item?.name || '-' }}
                                    </div>
                                    <div
                                        v-if="item.inventory_item?.sku"
                                        class="text-[11px] text-slate-400"
                                    >
                                        SKU: {{ item.inventory_item.sku }}
                                    </div>
                                </td>
                                <td class="px-2.5 py-2 text-center text-slate-600">
                                    {{ item.inventory_item?.uom?.name || '-' }}
                                </td>
                                <td
                                    v-if="hasQtyAdjustment"
                                    class="px-2.5 py-2 text-right text-slate-500"
                                >
                                    {{ item.qty_requested_formatted || item.qty_formatted }}
                                </td>
                                <td class="px-2.5 py-2 text-right font-medium text-slate-800">
                                    {{ item.qty_formatted }}
                                    <div
                                        v-if="item.fulfillment_note"
                                        class="text-[10px] text-amber-700 italic mt-0.5 max-w-[160px] truncate ml-auto"
                                        :title="item.fulfillment_note"
                                    >
                                        {{ item.fulfillment_note }}
                                    </div>
                                </td>
                                <td
                                    v-if="isReceived"
                                    class="px-2.5 py-2 text-right font-medium text-emerald-700"
                                >
                                    {{ item.qty_received_formatted || '0' }}
                                </td>
                                <td v-if="isReceived" class="px-2.5 py-2 text-right">
                                    <span
                                        class="font-semibold"
                                        :class="
                                            (item.qty_difference ?? item.qty - item.qty_received) >
                                            0
                                                ? 'text-rose-600'
                                                : 'text-slate-500'
                                        "
                                    >
                                        {{
                                            formatNumber(
                                                item.qty_difference ?? item.qty - item.qty_received
                                            )
                                        }}
                                    </span>
                                    <div
                                        v-if="item.difference_reason"
                                        class="text-[10px] text-rose-500 italic mt-0.5 max-w-[160px] truncate ml-auto"
                                        :title="item.difference_reason"
                                    >
                                        {{ item.difference_reason }}
                                    </div>
                                </td>
                                <td
                                    v-if="canViewHpp"
                                    class="px-2.5 py-2 text-right text-slate-700"
                                >
                                    {{
                                        item.unit_cost !== null
                                            ? formatCurrency(item.unit_cost)
                                            : '-'
                                    }}
                                </td>
                                <td
                                    v-if="canViewHpp"
                                    class="px-2.5 py-2 text-right font-semibold text-slate-800"
                                >
                                    {{
                                        item.total_cost !== null
                                            ? formatCurrency(item.total_cost)
                                            : '-'
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>
            </div>

            <!-- In-place Fulfillment Adjustment Form (Warehouse Partial Fulfillment) -->
            <div
                v-if="showFulfillForm"
                class="bg-sky-50/70 p-3 rounded-lg border border-sky-200 space-y-2.5"
            >
                <div class="flex items-center justify-between">
                    <h4 class="text-xs font-bold text-sky-900 uppercase tracking-wider">
                        Penyesuaian Kuantitas Pengiriman (Gudang)
                    </h4>
                    <span class="text-[11px] text-sky-700">
                        Isi kuantitas aktual (maksimal sesuai permintaan)
                    </span>
                </div>
                <div class="space-y-2">
                    <div
                        v-for="row in fulfillRows"
                        :key="row.id"
                        class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-center bg-white border border-sky-100 rounded-lg p-2 text-xs"
                    >
                        <div class="sm:col-span-5">
                            <div class="font-semibold text-slate-800 truncate">{{ row.name }}</div>
                            <div class="text-[11px] text-slate-500">
                                Diminta: <strong>{{ formatNumber(row.qty_requested) }}</strong>
                                {{ row.uom }}
                            </div>
                        </div>
                        <div class="sm:col-span-3">
                            <input
                                v-model.number="row.qty"
                                type="number"
                                step="any"
                                min="0.01"
                                :max="row.qty_requested"
                                class="form-control form-control-sm text-right"
                            />
                        </div>
                        <div class="sm:col-span-4">
                            <input
                                v-model="row.fulfillment_note"
                                type="text"
                                placeholder="Catatan pemenuhan (opsional)"
                                class="form-control form-control-sm"
                            />
                        </div>
                    </div>
                </div>
                <div class="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        class="btn btn-flat btn-sm"
                        :disabled="actionForm.processing"
                        @click="showFulfillForm = false"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        class="btn btn-main btn-sm"
                        :disabled="actionForm.processing || !isFulfillValid"
                        @click="submitFulfillApprove"
                    >
                        Validasi &amp; Kirim Barang
                    </button>
                </div>
            </div>

            <!-- In-place Reject Form -->
            <div
                v-if="showRejectForm"
                class="bg-rose-50 p-3 rounded-lg border border-rose-200 space-y-2"
            >
                <h4 class="text-xs font-bold text-rose-800 uppercase tracking-wider">
                    Form Penolakan Mutasi Stok
                </h4>
                <TextareaField
                    id="reject_notes"
                    v-model="rejectForm.notes"
                    label="Alasan Penolakan"
                    placeholder="Tuliskan alasan penolakan mutasi stok ini..."
                    rows="2"
                    required
                />
                <div class="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        class="btn btn-flat btn-sm"
                        :disabled="rejectForm.processing"
                        @click="showRejectForm = false"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        class="btn btn-danger btn-sm"
                        :disabled="rejectForm.processing || !rejectForm.notes?.trim()"
                        @click="submitReject"
                    >
                        Konfirmasi Tolak Mutasi
                    </button>
                </div>
            </div>

            <!-- In-place Void Form -->
            <div
                v-if="showVoidForm"
                class="bg-rose-50 p-3 rounded-lg border border-rose-200 space-y-2"
            >
                <h4 class="text-xs font-bold text-rose-800 uppercase tracking-wider">
                    Form Pembatalan (Void) Mutasi Stok
                </h4>
                <p class="text-xs text-rose-600">
                    Membatalkan mutasi stok ini akan menerbitkan entri pembalik simetris (storno)
                    yang aman untuk audit.
                </p>
                <TextareaField
                    id="void_reason"
                    v-model="voidForm.void_reason"
                    label="Alasan Pembatalan"
                    placeholder="Misal: Salah memilih outlet tujuan atau pengiriman dibatalkan."
                    rows="2"
                    required
                />
                <div class="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        class="btn btn-flat btn-sm"
                        :disabled="voidForm.processing"
                        @click="showVoidForm = false"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        class="btn btn-danger btn-sm"
                        :disabled="voidForm.processing || !voidForm.void_reason?.trim()"
                        @click="submitVoid"
                    >
                        Konfirmasi Void Mutasi
                    </button>
                </div>
            </div>
        </div>

        <!-- Teleport Drawer Footer -->
        <Teleport v-if="isMounted && transferData" to="#popUpFooter">
            <div class="flex justify-between w-full gap-2">
                <div class="flex items-center gap-2">
                    <button type="button" class="btn btn-flat btn-sm" @click="close">Tutup</button>
                    <a
                        v-if="canDownloadPdf"
                        :href="route('inventory.transfers.export.pdf', transferId)"
                        target="_blank"
                        class="btn btn-flat text-rose-600 btn-sm hover:bg-rose-50"
                    >
                        <FontAwesomeIcon :icon="faFilePdf" />
                        {{
                            transferData.status === 'requested'
                                ? 'Cetak Picking List'
                                : 'Cetak PDF'
                        }}
                    </a>
                </div>

                <div class="flex items-center gap-2">
                    <!-- Actions for DRAFT or REJECTED -->
                    <template
                        v-if="transferData.status === 'draft' || transferData.status === 'rejected'"
                    >
                        <button
                            v-if="capabilities?.can_delete"
                            type="button"
                            class="btn btn-outline-danger btn-sm"
                            :disabled="actionForm.processing"
                            @click="confirmDeleteDraft"
                        >
                            {{ transferData.status === 'rejected' ? 'Hapus' : 'Hapus Draf' }}
                        </button>
                        <button
                            v-if="capabilities?.can_edit"
                            type="button"
                            class="btn btn-main btn-sm"
                            :disabled="actionForm.processing"
                            @click="emitEdit"
                        >
                            {{ transferData.status === 'rejected' ? 'Revisi' : 'Edit Draf' }}
                        </button>
                    </template>

                    <!-- Actions for PENDING or REQUESTED (Locked: no Edit allowed until Rejected) -->
                    <template
                        v-else-if="
                            transferData.status === 'pending' || transferData.status === 'requested'
                        "
                    >
                        <button
                            v-if="
                                capabilities?.can_reject &&
                                !showRejectForm &&
                                !showVoidForm &&
                                !showFulfillForm
                            "
                            type="button"
                            class="btn btn-danger btn-sm"
                            :disabled="actionForm.processing"
                            @click="showRejectForm = true"
                        >
                            Tolak
                        </button>
                        <button
                            v-if="
                                capabilities?.can_approve &&
                                !showRejectForm &&
                                !showVoidForm &&
                                !showFulfillForm
                            "
                            type="button"
                            class="btn btn-main btn-sm"
                            :disabled="actionForm.processing"
                            @click="onApproveClick"
                        >
                            {{
                                transferData.status === 'requested'
                                    ? capabilities?.can_adjust_fulfillment
                                        ? 'Validasi & Sesuaikan Qty'
                                        : 'Validasi & Kirim'
                                    : transferData.transfer_mode === 'two_step'
                                      ? 'Setujui & Kirim'
                                      : 'Setujui & Selesaikan'
                            }}
                        </button>
                    </template>

                    <!-- Legacy Actions for APPROVED -->
                    <template v-else-if="transferData.status === 'approved'">
                        <button
                            v-if="capabilities?.can_ship && !showVoidForm"
                            type="button"
                            class="btn btn-main btn-sm"
                            :disabled="actionForm.processing"
                            @click="confirmShip"
                        >
                            Kirim Barang
                        </button>
                    </template>

                    <!-- Actions for IN_TRANSIT -->
                    <template v-else-if="transferData.status === 'in_transit'">
                        <button
                            v-if="capabilities?.can_receive && !showVoidForm"
                            type="button"
                            class="btn btn-main btn-sm"
                            @click="emit('openReceive', transferData)"
                        >
                            Terima Barang
                        </button>
                    </template>

                    <!-- Void Action -->
                    <button
                        v-if="capabilities?.can_void && !showVoidForm && !showRejectForm"
                        type="button"
                        class="btn btn-outline-danger btn-sm"
                        :disabled="actionForm.processing"
                        @click="showVoidForm = true"
                    >
                        Void / Batalkan
                    </button>
                </div>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, onMounted, computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFilePdf } from '@fortawesome/free-solid-svg-icons'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'
import { useEnum } from '@/Composable/useEnum'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'

const props = defineProps({
    transferId: String,
    canViewHpp: {
        type: Boolean,
        default: false,
    },
    initialData: {
        type: Object,
        default: null,
    },
})

const emit = defineEmits(['openReceive', 'openEdit', 'refresh'])

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { getLabel, getColor } = useEnum()

const isMounted = ref(false)
const loading = ref(false)
const transferData = ref(props.initialData || null)
const showRejectForm = ref(false)
const showVoidForm = ref(false)
const showFulfillForm = ref(false)
const fulfillRows = ref([])

const actionForm = useForm({})
const rejectForm = useForm({ notes: '' })
const voidForm = useForm({ void_reason: '' })

const capabilities = computed(() => transferData.value?.capabilities || {})
const isPullRequest = computed(() => transferData.value?.initiation_type === 'pull')
const hasQtyAdjustment = computed(() =>
    Boolean(
        isPullRequest.value &&
            (transferData.value?.items || []).some(
                i =>
                    i.qty_requested !== null &&
                    i.qty_requested !== undefined &&
                    Math.abs(Number(i.qty_requested) - Number(i.qty)) > 0.0001
            )
    )
)

const isFulfillValid = computed(
    () =>
        fulfillRows.value.length > 0 &&
        fulfillRows.value.every(
            r => Number(r.qty) > 0 && Number(r.qty) <= Number(r.qty_requested) + 0.0001
        )
)

const showProgressStepper = computed(() => {
    if (!transferData.value) return false
    const status = transferData.value.status
    return (
        isPullRequest.value ||
        transferData.value.requires_approval ||
        transferData.value.transfer_mode === 'two_step' ||
        status === 'draft' ||
        status === 'requested' ||
        status === 'rejected' ||
        status === 'void'
    )
})

const stepperSteps = computed(() => {
    if (!transferData.value) return []
    if (isPullRequest.value) {
        const steps = [{ key: 'requested', label: 'Diminta' }]
        if (transferData.value.transfer_mode === 'two_step') {
            steps.push({ key: 'in_transit', label: 'Dalam Perjalanan' })
        }
        steps.push({ key: 'completed', label: 'Selesai' })
        return steps
    }
    const steps = [{ key: 'draft', label: 'Draf' }]
    if (transferData.value.requires_approval) {
        steps.push({ key: 'pending', label: 'Pengajuan' })
    }
    if (transferData.value.transfer_mode === 'two_step') {
        steps.push({ key: 'in_transit', label: 'Dalam Perjalanan' })
    }
    steps.push({ key: 'completed', label: 'Selesai' })
    return steps
})

const currentStepperStep = computed(() => {
    const status = transferData.value?.status
    if (!status) return 'draft'
    if (status === 'rejected' || status === 'void') return 'completed'
    if (status === 'approved') return 'pending'
    return status
})

const canDownloadPdf = computed(() => {
    if (!transferData.value) return false
    return !['draft', 'rejected', 'void'].includes(transferData.value.status)
})

const isReceived = computed(() => {
    const status = transferData.value?.status
    return status === 'completed' || (status === 'void' && !!transferData.value?.received_at)
})

const totalQtySent = computed(() => {
    if (!transferData.value?.items) return '0'
    const sum = transferData.value.items.reduce((acc, item) => acc + Number(item.qty || 0), 0)
    return formatNumber(sum)
})

const totalQtyReceived = computed(() => {
    if (!transferData.value?.items) return '0'
    const sum = transferData.value.items.reduce(
        (acc, item) => acc + Number(item.qty_received || 0),
        0
    )
    return formatNumber(sum)
})

const totalDiscrepancy = computed(() => {
    if (!transferData.value?.items) return '0'
    const sum = transferData.value.items.reduce((acc, item) => {
        const diff = Number(item.qty || 0) - Number(item.qty_received || 0)
        return acc + Math.max(0, diff)
    }, 0)
    return formatNumber(sum)
})

const fetchDetail = async () => {
    if (!props.transferId) return
    loading.value = true
    try {
        const response = await axios.get(route('inventory.transfers.show', props.transferId))
        transferData.value = response.data.data
    } catch (error) {
        console.error('Gagal mengambil detail mutasi stok', error)
    } finally {
        loading.value = false
    }
}

onMounted(() => {
    isMounted.value = true
    showRejectForm.value = false
    showVoidForm.value = false
    rejectForm.reset()
    voidForm.reset()
    if (!transferData.value) {
        fetchDetail()
    }
})

const close = () => {
    popUpStore.close()
}

const emitEdit = () => {
    emit('openEdit', transferData.value)
}

const confirmDeleteDraft = () => {
    const isRejected = transferData.value?.status === 'rejected'
    modalStore.open({
        title: isRejected ? 'Hapus Mutasi Stok yang Ditolak?' : 'Hapus Draf Mutasi Stok?',
        message: isRejected
            ? 'Dokumen mutasi stok yang ditolak ini akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.'
            : 'Draf ini akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.',
        confirmText: isRejected ? 'Ya, Hapus' : 'Ya, Hapus Draf',
        confirmButtonClass: 'btn btn-danger',
        onConfirm: () => {
            actionForm.delete(route('inventory.transfers.destroy', props.transferId), {
                preserveScroll: true,
                onSuccess: () => {
                    close()
                    emit('refresh')
                },
            })
        },
    })
}

const onApproveClick = () => {
    if (capabilities.value?.can_adjust_fulfillment) {
        fulfillRows.value = (transferData.value?.items || []).map(item => ({
            id: item.id,
            name: item.inventory_item?.name || '-',
            uom: item.inventory_item?.uom?.name || '',
            qty_requested: Number(item.qty_requested ?? item.qty ?? 0),
            qty: Number(item.qty ?? item.qty_requested ?? 0),
            fulfillment_note: item.fulfillment_note || '',
        }))
        showFulfillForm.value = true
        return
    }
    confirmApprove()
}

const submitFulfillApprove = () => {
    actionForm
        .transform(() => ({
            items: fulfillRows.value.map(r => ({
                id: r.id,
                qty: Number(r.qty),
                fulfillment_note: r.fulfillment_note || null,
            })),
        }))
        .post(route('inventory.transfers.approve', props.transferId), {
            preserveScroll: true,
            onSuccess: () => {
                showFulfillForm.value = false
                fetchDetail()
                emit('refresh')
            },
        })
}

const confirmApprove = () => {
    const isDirect = transferData.value?.transfer_mode === 'direct'
    modalStore.open({
        title: isDirect
            ? 'Setujui & Selesaikan Mutasi Langsung?'
            : 'Setujui & Kirim Barang Mutasi?',
        message: isDirect
            ? 'Mutasi 1-langkah akan langsung memotong stok dari outlet pengirim dan menambah stok di outlet tujuan seketika.'
            : 'Menyetujui dokumen 2-langkah ini akan langsung memotong stok di outlet asal dan menandai barang Dalam Perjalanan.',
        confirmText: isDirect ? 'Ya, Setujui & Selesaikan' : 'Ya, Setujui & Kirim',
        confirmButtonClass: 'btn btn-main',
        onConfirm: () => {
            actionForm.post(route('inventory.transfers.approve', props.transferId), {
                preserveScroll: true,
                onSuccess: () => {
                    fetchDetail()
                    emit('refresh')
                },
            })
        },
    })
}

const confirmShip = () => {
    modalStore.open({
        title: 'Kirim Barang Mutasi?',
        message:
            'Stok pada outlet asal akan langsung dipotong dan status berubah menjadi Dalam Perjalanan.',
        confirmText: 'Ya, Kirim Sekarang',
        confirmButtonClass: 'btn btn-main',
        onConfirm: () => {
            actionForm.post(route('inventory.transfers.ship', props.transferId), {
                preserveScroll: true,
                onSuccess: () => {
                    fetchDetail()
                    emit('refresh')
                },
            })
        },
    })
}

const submitReject = () => {
    modalStore.open({
        title: 'Konfirmasi Tolak Mutasi?',
        message:
            'Mutasi stok yang ditolak tidak dapat diproses lebih lanjut dan tidak akan memotong saldo stok.',
        confirmText: 'Ya, Tolak Mutasi',
        confirmButtonClass: 'btn btn-danger',
        onConfirm: () => {
            rejectForm.post(route('inventory.transfers.reject', props.transferId), {
                preserveScroll: true,
                onSuccess: () => {
                    showRejectForm.value = false
                    fetchDetail()
                    emit('refresh')
                },
            })
        },
    })
}

const submitVoid = () => {
    modalStore.open({
        title: 'Konfirmasi Pembatalan (Void) Mutasi?',
        message:
            'Mutasi pembalik (storno) akan otomatis diterbitkan untuk mengembalikan saldo stok ke kondisi semula. Tindakan ini tidak dapat dibatalkan.',
        confirmText: 'Ya, Batalkan (Void)',
        confirmButtonClass: 'btn btn-danger',
        onConfirm: () => {
            voidForm.post(route('inventory.transfers.void', props.transferId), {
                preserveScroll: true,
                onSuccess: () => {
                    showVoidForm.value = false
                    fetchDetail()
                    emit('refresh')
                },
            })
        },
    })
}

const formatDate = dateString => {
    if (!dateString) return '-'
    const date = new Date(dateString)
    return date.toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    })
}

const formatNumber = num => {
    return Number(num || 0).toLocaleString('id-ID', {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    })
}

const formatCurrency = val => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val || 0))
}
</script>
