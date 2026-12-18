<template>
    <div class="space-y-3">
        <div
            v-if="errorMessage"
            class="p-3 rounded-lg bg-red-50 border border-red-200 text-xs text-red-700"
        >
            {{ errorMessage }}
        </div>

        <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />
        <div
            v-if="isRevisingRejected"
            class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 space-y-0.5"
        >
            <div class="font-bold">Revisi Dokumen Ditolak</div>
            <p v-if="rejectionBannerText" class="text-rose-700">
                Alasan sebelumnya: {{ rejectionBannerText }}
            </p>
        </div>

        <form class="space-y-3" @submit.prevent="submit()">
            <!-- Outlet hanya tampil jika buat baru, multi-outlet, & tidak ada selectedOutlet aktif -->
            <div v-if="!isEditMode && outletOptions.length > 1 && !selectedOutlet">
                <SearchableDropdownField
                    id="lc_outlet_id"
                    v-model="form.outlet_id"
                    label="Pilih Outlet"
                    placeholder="Pilih outlet..."
                    search-placeholder="Cari outlet..."
                    size="sm"
                    :options="outletOptions"
                    :error="form.errors.outlet_id"
                    required
                />
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <DropdownField
                    id="lc_allocation_method"
                    v-model="form.allocation_method"
                    label="Metode Alokasi"
                    size="sm"
                    placeholder="Pilih metode alokasi..."
                    :options="methodOptions"
                    :error="form.errors.allocation_method"
                    required
                />
                <TextField
                    id="lc_effective_date"
                    v-model="form.effective_date"
                    type="date"
                    label="Tanggal Efektif"
                    size="sm"
                    :error="form.errors.effective_date"
                />
            </div>

            <DisclosureSection
                title="Vendor, Referensi & Catatan"
                :closed-hint="optionalHint"
                :default-open="Boolean(form.vendor_name || form.reference_number || form.notes)"
                :error="
                    Boolean(
                        form.errors.vendor_name || form.errors.reference_number || form.errors.notes
                    )
                "
            >
                <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                    <TextField
                        id="lc_vendor_name"
                        v-model="form.vendor_name"
                        label="Vendor / Ekspedisi"
                        size="sm"
                        placeholder="Nama kurir, PPJK, atau ekspedisi"
                        :error="form.errors.vendor_name"
                    />
                    <TextField
                        id="lc_reference_number"
                        v-model="form.reference_number"
                        label="No. Referensi Tagihan"
                        size="sm"
                        placeholder="No. resi atau invoice ongkir"
                        :error="form.errors.reference_number"
                    />
                </div>
                <TextareaField
                    id="lc_notes"
                    v-model="form.notes"
                    label="Catatan Dokumen"
                    placeholder="Keterangan tambahan biaya tambahan pembelian..."
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <!-- Pilih Surat Jalan (AsyncSelectField multiple, zero nested scroll) -->
            <AsyncSelectField
                id="lc_goods_receipt_ids"
                v-model="form.goods_receipt_ids"
                v-model:selected-label="selectedReceiptLabels"
                multiple
                label="Surat Jalan / Goods Receipt (Selesai)"
                placeholder="Pilih 1 atau lebih Surat Jalan (GR) selesai..."
                search-placeholder="Cari no. GR, surat jalan, atau PO..."
                size="sm"
                :api-url="route('inventory.landed-costs.search-receipts')"
                :api-params="{ outlet_id: form.outlet_id }"
                search-param-name="q"
                :limit="25"
                option-value="id"
                option-label="label"
                :disabled="!form.outlet_id"
                :error="form.errors.goods_receipt_ids"
                required
            >
                <template #option="{ item }">
                    <div class="flex items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <div class="font-semibold text-slate-800 truncate">
                                {{ item.receipt_number }}
                                <span v-if="item.po_number" class="font-normal text-slate-500">
                                    ({{ item.po_number }})
                                </span>
                            </div>
                            <div class="text-[11px] text-slate-500 truncate">
                                {{ item.supplier_name || 'Tanpa Supplier' }}
                            </div>
                        </div>
                        <div class="text-right tabular-nums text-slate-700 font-medium shrink-0">
                            {{ formatIDR(item.total_cost) }}
                        </div>
                    </div>
                </template>
            </AsyncSelectField>

            <!-- Komponen Biaya Tambahan -->
            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Rincian Biaya Tambahan</h3>
                        <p class="text-xs text-slate-500">
                            Tambahkan komponen ongkir, bea cukai, asuransi, atau bongkar muat.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        @click="addCharge"
                    >
                        <FontAwesomeIcon :icon="faPlus" class="text-[11px]" />
                        <span>Tambah Biaya</span>
                    </button>
                </div>

                <div v-if="form.errors.charges" class="text-danger text-xs">
                    {{ form.errors.charges }}
                </div>

                <DrawerTableContainer
                    aria-label="Rincian biaya tambahan"
                    :active-row-context="chargesNav.activeRowContext.value"
                >
                    <table class="w-full text-xs text-left min-w-[600px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 min-w-[165px]">Jenis Biaya</th>
                                <th class="px-2.5 py-2 min-w-[230px]">Deskripsi</th>
                                <th class="px-2.5 py-2 min-w-[140px] text-right">Nominal (Rp)</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody
                            :ref="el => (chargesNav.tableBodyRef.value = el)"
                            class="divide-y divide-slate-100 bg-white"
                        >
                            <tr
                                v-for="(c, idx) in form.charges"
                                :key="idx"
                                :data-nav-row="idx"
                                class="align-top"
                                :class="chargesNav.rowNavClass(idx)"
                            >
                                <td class="px-2 py-2">
                                    <DropdownField
                                        :id="'charge_type_' + idx"
                                        v-model="c.charge_type"
                                        size="sm"
                                        :options="chargeTypeOptions"
                                        :error="form.errors[`charges.${idx}.charge_type`]"
                                    />
                                </td>
                                <td class="px-2 py-2">
                                    <TextField
                                        :id="'charge_desc_' + idx"
                                        v-model="c.description"
                                        size="sm"
                                        placeholder="Contoh: Ongkir ekspedisi"
                                        :error="form.errors[`charges.${idx}.description`]"
                                    />
                                </td>
                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'charge_amount_' + idx"
                                        v-model="c.amount"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0"
                                        step="any"
                                        placeholder="0"
                                        :error="form.errors[`charges.${idx}.amount`]"
                                    />
                                </td>
                                <td class="px-2 py-2 text-center whitespace-nowrap">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Hapus baris biaya"
                                        :disabled="form.charges.length <= 1"
                                        @click="removeCharge(idx)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <div class="flex flex-wrap items-center justify-between gap-2 text-xs px-1">
                    <span class="text-slate-600">
                        Total Biaya Tambahan:
                        <strong class="text-slate-900 tabular-nums">{{
                            formatIDR(totalCharge)
                        }}</strong>
                    </span>
                    <span
                        v-if="isPreviewLoading"
                        class="inline-flex items-center gap-1.5 text-slate-500"
                    >
                        <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-main" />
                        <span>Menghitung alokasi otomatis...</span>
                    </span>
                </div>
            </div>

            <!-- Live Pratinjau Alokasi -->
            <div
                v-if="displayAllocations.length > 0 || previewError"
                class="border-t border-slate-200 pt-3 space-y-2"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-sm font-bold text-slate-800">Pratinjau Alokasi per Item</h3>
                    <div
                        v-if="isManualMethod"
                        class="text-xs tabular-nums"
                        :class="
                            Math.abs(manualDiff) > 0.01
                                ? 'text-danger font-semibold'
                                : 'text-emerald-700 font-semibold'
                        "
                    >
                        Selisih Manual: {{ formatIDR(manualDiff) }}
                    </div>
                </div>

                <div v-if="previewError" class="text-xs text-danger">
                    {{ previewError }}
                </div>

                <div v-if="form.errors.manual_allocations" class="text-xs text-danger">
                    {{ form.errors.manual_allocations }}
                </div>

                <div
                    v-if="displayAllocations.length > 0"
                    class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs"
                >
                    <div class="rounded-lg border border-emerald-200 bg-emerald-50/60 p-2.5">
                        <div class="text-emerald-700">Kapitalisasi HPP Sisa Stok (Non-P&amp;L)</div>
                        <div class="font-bold text-emerald-800 tabular-nums">
                            {{ formatIDR(displayTotals.capitalized) }}
                        </div>
                    </div>
                    <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-2.5">
                        <div class="text-amber-700">Varians HPP Stok Terjual (Laba Rugi)</div>
                        <div class="font-bold text-amber-800 tabular-nums">
                            {{ formatIDR(displayTotals.expensed) }}
                        </div>
                    </div>
                </div>

                <DrawerTableContainer
                    v-if="displayAllocations.length > 0"
                    aria-label="Pratinjau alokasi biaya tambahan"
                    :active-row-context="allocationsNav.activeRowContext.value"
                >
                    <table class="w-full text-xs text-left min-w-[700px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">
                                    GR / Barang
                                </th>
                                <th class="px-2.5 py-2 text-right">Qty GR / Sisa</th>
                                <th class="px-2.5 py-2 text-right min-w-[140px]">Alokasi</th>
                                <th class="px-2.5 py-2 text-right">Kapitalisasi</th>
                                <th class="px-2.5 py-2 text-right">Varians HPP</th>
                            </tr>
                        </thead>
                        <tbody
                            :ref="el => (allocationsNav.tableBodyRef.value = el)"
                            class="divide-y divide-slate-100 bg-white"
                        >
                            <tr
                                v-for="(a, idx) in displayAllocations"
                                :key="a.goods_receipt_item_id"
                                :data-nav-row="idx"
                                class="align-top whitespace-nowrap"
                                :class="allocationsNav.rowNavClass(idx)"
                            >
                                <td class="px-2.5 py-2 table-sticky-col">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[220px] truncate"
                                        :title="a.item_name"
                                    >
                                        {{ a.item_name }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        {{ a.receipt_number }}
                                    </div>
                                </td>
                                <td class="px-2.5 py-2.5 text-right tabular-nums text-slate-600">
                                    {{ a.received_inventory_qty }} / {{ a.qty_on_hand_snapshot }}
                                </td>
                                <td class="px-2 py-2 text-right tabular-nums">
                                    <NumberField
                                        v-if="isManualMethod"
                                        :id="'manual_alloc_' + a.goods_receipt_item_id"
                                        v-model="form.manual_allocations[a.goods_receipt_item_id]"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0"
                                        step="any"
                                        placeholder="0"
                                    />
                                    <span
                                        v-else
                                        class="inline-block py-0.5 text-slate-800 font-medium"
                                    >
                                        {{ formatIDR(a.allocated_amount) }}
                                    </span>
                                </td>
                                <td
                                    class="px-2.5 py-2.5 text-right tabular-nums text-emerald-700 font-medium"
                                >
                                    {{ formatIDR(a.capitalized_amount) }}
                                </td>
                                <td
                                    class="px-2.5 py-2.5 text-right tabular-nums text-amber-700 font-medium"
                                >
                                    {{ formatIDR(a.expensed_variance_amount) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>
            </div>
        </form>

        <DraftFormFooter
            :processing="form.processing"
            :saving-draft="savingDraft"
            :show-draft-button="canUseDraft && !isRevisingRejected"
            @cancel="handleCancel"
            @save-draft="saveDraft()"
        >
            <template #primary>
                <button
                    type="button"
                    class="btn btn-main cursor-pointer"
                    :disabled="isSubmitDisabled"
                    @click="submit()"
                >
                    {{ primaryButtonLabel }}
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { debounce } from 'lodash'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPlus, faSpinner, faTrash } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import TextField from '@/Components/Form/TextField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'

const props = defineProps({
    document: { type: Object, default: null },
    initialDraft: { type: Object, default: null },
    outlets: { type: Array, default: () => [] },
    requiresSupervision: { type: Boolean, default: false },
    initialReceiptId: { type: String, default: null },
    initialReceipt: { type: Object, default: null },
})

const { selectedOutlet } = useAuth()
const { getOptions, enums } = useEnum()

const isMounted = ref(false)
const isReady = ref(false)
const isPreviewLoading = ref(false)
const errorMessage = ref('')
const previewError = ref('')
const baseAllocations = ref([])

const isEditMode = computed(() => Boolean(props.document?.id))
const isRevisingRejected = computed(() => props.document?.status === 'rejected')
const rejectionBannerText = computed(() => props.document?.rejection_reason || '')
const primaryButtonLabel = computed(() => {
    if (isRevisingRejected.value) {
        return props.requiresSupervision ? 'Ajukan Ulang' : 'Revisi & Terapkan'
    }
    return props.requiresSupervision ? 'Ajukan Persetujuan' : 'Simpan & Terapkan'
})

const round4 = v => Math.round(Number(v || 0) * 10000) / 10000

const toDateInput = value => {
    if (!value) return ''
    const d = new Date(value)
    if (Number.isNaN(d.getTime())) {
        return String(value).slice(0, 10)
    }
    const pad = n => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

const methodEnum = computed(() => enums.value?.LandedCostAllocationMethod || {})
const chargeTypeEnum = computed(() => enums.value?.LandedCostChargeType || {})
const methodOptions = computed(() => getOptions('LandedCostAllocationMethod') || [])
const chargeTypeOptions = computed(() => getOptions('LandedCostChargeType') || [])

const outletOptions = computed(() =>
    (props.outlets || []).map(o => ({
        value: String(o.id),
        label: o.name,
    }))
)

const initialOutletId = computed(() => {
    if (props.document?.outlet_id) return String(props.document.outlet_id)
    if (props.initialReceipt?.outlet_id) return String(props.initialReceipt.outlet_id)
    if (selectedOutlet.value?.id) return String(selectedOutlet.value.id)
    if (props.outlets?.length === 1) return String(props.outlets[0].id)
    return ''
})

const initialManualMap = {}
if (props.document?.allocations?.length) {
    props.document.allocations.forEach(a => {
        if (a.goods_receipt_item_id) {
            initialManualMap[String(a.goods_receipt_item_id)] = Number(a.allocated_amount || 0)
        }
    })
}

const selectedReceiptLabels = ref(
    props.document?.receipts?.length
        ? props.document.receipts
              .filter(r => r.goods_receipt)
              .map(r => ({
                  id: String(r.goods_receipt_id),
                  label: r.goods_receipt.delivery_order_number
                      ? `${r.goods_receipt.receipt_number} (${r.goods_receipt.delivery_order_number})`
                      : r.goods_receipt.receipt_number,
              }))
        : props.initialReceipt
          ? [{ id: String(props.initialReceipt.id), label: props.initialReceipt.label }]
          : []
)

const form = useForm({
    outlet_id: initialOutletId.value,
    allocation_method: props.document?.allocation_method || '',
    effective_date: toDateInput(props.document?.effective_date),
    vendor_name: props.document?.vendor_name || '',
    reference_number: props.document?.reference_number || '',
    notes: props.document?.notes || '',
    is_draft: false,
    goods_receipt_ids: props.document?.receipts?.length
        ? props.document.receipts.map(r => String(r.goods_receipt_id))
        : props.initialReceiptId
          ? [String(props.initialReceiptId)]
          : [],
    charges: props.document?.charges?.length
        ? props.document.charges.map(c => ({
              charge_type: c.charge_type,
              description: c.description || '',
              amount: Number(c.amount || 0),
          }))
        : [{ charge_type: '', description: 'Ongkos kirim ekspedisi', amount: 0 }],
    manual_allocations: initialManualMap,
})

const {
    draftMeta,
    staleWarnings,
    savingDraft,
    canUseDraft,
    saveDraft,
    draftSaverFn,
    applyDraftId,
    onPublished,
} = useDocumentDraft({
    documentType: 'landed_cost',
    isEdit: isEditMode,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id || null,
    getPayload: () => ({
        outlet_id: form.outlet_id || null,
        allocation_method: form.allocation_method || '',
        effective_date: form.effective_date || null,
        vendor_name: form.vendor_name || '',
        reference_number: form.reference_number || '',
        notes: form.notes || '',
        goods_receipt_ids: [...form.goods_receipt_ids],
        receipt_labels: [...selectedReceiptLabels.value],
        charges: form.charges.map(c => ({ ...c })),
        manual_allocations: { ...form.manual_allocations },
    }),
    getSummaryMeta: () => ({
        receipt_label: form.reference_number || selectedReceiptLabels.value?.[0]?.label || null,
        item_count: form.charges.length,
        estimated_total: totalCharge.value || null,
    }),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const isManualMethod = computed(
    () => Boolean(methodEnum.value.Manual) && form.allocation_method === methodEnum.value.Manual
)

const optionalHint = computed(() => {
    const filled = [form.vendor_name, form.reference_number, form.notes].filter(Boolean).length
    return filled > 0 ? `${filled} terisi` : 'Opsional'
})

const totalCharge = computed(() =>
    round4(form.charges.reduce((sum, c) => sum + Math.max(0, Number(c.amount || 0)), 0))
)

// Hitung ulang kapitalisasi vs varians HPP secara real-time untuk mode Manual
const displayAllocations = computed(() => {
    if (!isManualMethod.value) {
        return baseAllocations.value
    }

    const remainingPool = {}
    return baseAllocations.value.map(row => {
        const invId = String(row.inventory_item_id)
        const currentStock = Math.max(0, Number(row.qty_on_hand_snapshot || 0))
        if (!(invId in remainingPool)) {
            remainingPool[invId] = currentStock
        }

        const receivedQty = Number(row.received_inventory_qty || 0)
        const allocated = Math.max(
            0,
            Number(form.manual_allocations[row.goods_receipt_item_id] || 0)
        )
        const qtyCap = Math.min(receivedQty, remainingPool[invId])
        remainingPool[invId] = Math.max(0, remainingPool[invId] - qtyCap)
        const capAmount = receivedQty > 0 ? round4(allocated * (qtyCap / receivedQty)) : 0
        const expAmount = round4(allocated - capAmount)

        return {
            ...row,
            allocated_amount: round4(allocated),
            capitalized_amount: capAmount,
            expensed_variance_amount: expAmount,
        }
    })
})

const displayTotals = computed(() => ({
    capitalized: round4(
        displayAllocations.value.reduce((s, r) => s + Number(r.capitalized_amount || 0), 0)
    ),
    expensed: round4(
        displayAllocations.value.reduce((s, r) => s + Number(r.expensed_variance_amount || 0), 0)
    ),
}))

const manualSum = computed(() =>
    round4(
        displayAllocations.value.reduce(
            (s, r) =>
                s + Math.max(0, Number(form.manual_allocations[r.goods_receipt_item_id] || 0)),
            0
        )
    )
)

const manualDiff = computed(() => round4(totalCharge.value - manualSum.value))

const isSubmitDisabled = computed(() => {
    if (
        form.processing ||
        !isReady.value ||
        !form.outlet_id ||
        form.goods_receipt_ids.length === 0 ||
        totalCharge.value <= 0 ||
        !form.isDirty
    ) {
        return true
    }
    if (isManualMethod.value && Math.abs(manualDiff.value) > 0.01) {
        return true
    }
    return false
})

const addCharge = () => {
    form.charges.push({
        charge_type: chargeTypeEnum.value.Other || '',
        description: '',
        amount: 0,
    })
}

const chargesNav = useTableKeyboardNav({
    getRowContext: idx => {
        const c = form.charges[idx]
        if (!c) return null
        return {
            index: idx,
            title: c.description || 'Komponen biaya',
            subtitle: formatIDR(c.amount || 0),
        }
    },
    onLastRowEnter: () => {
        addCharge()
        chargesNav.focusRowFirstInput(form.charges.length - 1)
    },
})

const allocationsNav = useTableKeyboardNav({
    getRowContext: idx => {
        const a = displayAllocations.value[idx]
        if (!a) return null
        return {
            index: idx,
            title: a.item_name,
            subtitle: a.receipt_number || '',
        }
    },
})

const removeCharge = idx => {
    if (form.charges.length > 1) {
        form.charges.splice(idx, 1)
    }
}

const fetchPreview = async () => {
    if (!form.outlet_id || form.goods_receipt_ids.length === 0 || totalCharge.value <= 0) {
        baseAllocations.value = []
        previewError.value = ''
        return
    }

    const validCharges = form.charges.filter(c => Number(c.amount || 0) > 0)
    if (validCharges.length === 0) {
        baseAllocations.value = []
        previewError.value = ''
        return
    }

    // Pada mode Manual, gunakan ByValue sementara bila jumlah manual belum pas agar daftar GR tetap tampil
    const effectiveMethod = isManualMethod.value ? methodEnum.value.ByValue : form.allocation_method

    if (!effectiveMethod) return

    isPreviewLoading.value = true
    previewError.value = ''
    try {
        const res = await axios.post(route('inventory.landed-costs.preview'), {
            outlet_id: form.outlet_id,
            goods_receipt_ids: form.goods_receipt_ids,
            allocation_method: effectiveMethod,
            charges: validCharges,
            manual_allocations: {},
        })
        const rows = res.data?.data?.allocations || []
        baseAllocations.value = rows

        if (isManualMethod.value) {
            rows.forEach(row => {
                const key = String(row.goods_receipt_item_id)
                if (!(key in form.manual_allocations)) {
                    form.manual_allocations[key] = Number(row.allocated_amount || 0)
                }
            })
        }
    } catch (e) {
        previewError.value =
            e.response?.data?.message || 'Gagal menghitung pratinjau alokasi otomatis.'
    } finally {
        isPreviewLoading.value = false
    }
}

const debouncedFetchPreview = debounce(() => {
    fetchPreview()
}, 400)

watch(
    () => form.outlet_id,
    (newVal, oldVal) => {
        if (!isEditMode.value && isReady.value && oldVal && newVal !== oldVal) {
            form.goods_receipt_ids = []
            selectedReceiptLabels.value = []
            baseAllocations.value = []
            form.manual_allocations = {}
        }
    }
)

watch(
    () => [form.outlet_id, form.goods_receipt_ids, form.allocation_method, form.charges],
    () => {
        if (!isReady.value) return
        debouncedFetchPreview()
    },
    { deep: true }
)

const submit = () => {
    errorMessage.value = ''
    if (form.goods_receipt_ids.length === 0) {
        errorMessage.value = 'Pilih minimal 1 Surat Jalan (GR) selesai.'
        return
    }
    if (isManualMethod.value && Math.abs(manualDiff.value) > 0.01) {
        errorMessage.value = `Total alokasi manual harus sama dengan total biaya tambahan (selisih: ${formatIDR(manualDiff.value)}).`
        return
    }

    form.transform(data => {
        const mapped = {
            outlet_id: data.outlet_id,
            allocation_method: data.allocation_method,
            effective_date: data.effective_date || null,
            vendor_name: data.vendor_name || null,
            reference_number: data.reference_number || null,
            notes: data.notes || null,
            is_draft: false,
            goods_receipt_ids: data.goods_receipt_ids,
            charges: data.charges.map(c => ({
                charge_type: c.charge_type,
                description: c.description,
                amount: Number(c.amount || 0),
            })),
            manual_allocations: isManualMethod.value ? data.manual_allocations : {},
        }
        return isEditMode.value ? mapped : applyDraftId(mapped)
    })

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                if (!isEditMode.value) onPublished()
                forceClose()
            }
        },
        onError: errs => {
            errorMessage.value = Object.values(errs).flat().join(' ')
        },
    }

    if (isEditMode.value) {
        form.put(route('inventory.landed-costs.update', props.document.id), options)
    } else {
        form.post(route('inventory.landed-costs.store'), options)
    }
}

onMounted(async () => {
    isMounted.value = true
    if (props.initialDraft?.payload && !isEditMode.value) {
        const p = props.initialDraft.payload
        if (p.outlet_id) form.outlet_id = String(p.outlet_id)
        if (p.allocation_method) form.allocation_method = p.allocation_method
        if (p.effective_date) form.effective_date = toDateInput(p.effective_date)
        if (p.vendor_name !== undefined) form.vendor_name = p.vendor_name || ''
        if (p.reference_number !== undefined) form.reference_number = p.reference_number || ''
        if (p.notes !== undefined) form.notes = p.notes || ''
        if (Array.isArray(p.goods_receipt_ids)) {
            form.goods_receipt_ids = p.goods_receipt_ids.map(id => String(id))
        }
        if (Array.isArray(p.receipt_labels)) {
            selectedReceiptLabels.value = p.receipt_labels
        }
        if (Array.isArray(p.charges) && p.charges.length > 0) {
            form.charges = p.charges.map(c => ({
                charge_type: c.charge_type || '',
                description: c.description || '',
                amount: Number(c.amount || 0),
            }))
        }
        if (p.manual_allocations && typeof p.manual_allocations === 'object') {
            form.manual_allocations = { ...p.manual_allocations }
        }
    }
    if (!form.allocation_method && methodEnum.value.ByValue) {
        form.allocation_method = methodEnum.value.ByValue
    }
    if (
        form.charges.length === 1 &&
        !form.charges[0].charge_type &&
        chargeTypeEnum.value.Shipping
    ) {
        form.charges[0].charge_type = chargeTypeEnum.value.Shipping
    }

    await nextTick()
    form.defaults()
    isReady.value = true

    if (form.outlet_id && form.goods_receipt_ids.length > 0 && totalCharge.value > 0) {
        await fetchPreview()
    }
})

onBeforeUnmount(() => {
    debouncedFetchPreview.cancel()
})
</script>
