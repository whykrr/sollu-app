<template>
    <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />
    <form
        class="space-y-3"
        @submit.prevent="submit(purchaseMode === 'direct' ? 'direct' : 'submit')"
    >
        <!-- Banner Alasan Penolakan (Jika Revisi PO Ditolak) -->
        <div
            v-if="purchase?.status === $enums.PurchaseOrderStatus?.Rejected"
            class="p-3 bg-red-50 border border-red-200 rounded-lg text-xs text-red-800 space-y-1"
        >
            <div class="font-bold text-red-900">
                Pengajuan PO sebelumnya ditolak oleh
                {{ purchase.rejected_by?.name || 'Supervisor' }}
            </div>
            <div v-if="purchase.rejection_reason">
                Alasan: <span class="font-medium">{{ purchase.rejection_reason }}</span>
            </div>
            <div class="text-[11px] text-red-700">
                Silakan perbaiki rincian pesanan lalu ajukan ulang.
            </div>
        </div>

        <!-- Informasi Utama Pembelian -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
            <SearchableDropdownField
                id="supplier_id"
                v-model="form.supplier_id"
                label="Pemasok (Supplier)"
                placeholder="Pilih Pemasok..."
                search-placeholder="Cari pemasok..."
                :options="supplierOptions"
                :error="form.errors.supplier_id"
                clearable
            />

            <!-- Pilihan Outlet: HANYA jika tidak ada selectedOutlet aktif di sidebar -->
            <div v-if="!selectedOutlet">
                <SearchableDropdownField
                    id="outlet_id"
                    v-model="form.outlet_id"
                    label="Outlet Tujuan"
                    placeholder="Pilih Outlet..."
                    search-placeholder="Cari outlet..."
                    :options="outletOptions"
                    :error="form.errors.outlet_id"
                    required
                />
            </div>

            <TextField
                id="order_date"
                v-model="form.order_date"
                type="date"
                label="Tanggal Pesan"
                :class="{ 'is-invalid': form.errors.order_date }"
                :error="form.errors.order_date"
                required
            />

            <!-- Nomor Surat Jalan (Wajib diisi jika Beli Langsung) -->
            <TextField
                v-if="purchaseMode === 'direct'"
                id="delivery_order_number"
                v-model="form.delivery_order_number"
                label="No. Surat Jalan Pemasok"
                placeholder="Misal: SJ-2026-00891"
                :class="{ 'is-invalid': form.errors.delivery_order_number }"
                :error="form.errors.delivery_order_number"
                required
            />
        </div>

        <DisclosureSection
            title="Info Referensi & Catatan"
            :closed-hint="form.notes || form.reference_number ? 'Ada catatan/ref' : 'Opsional'"
            :default-open="Boolean(form.notes || form.reference_number || form.expected_date)"
        >
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1">
                <TextField
                    id="reference_number"
                    v-model="form.reference_number"
                    label="No. Referensi / Invoice Eksternal"
                    placeholder="Misal: INV-SUP-2026/09/01"
                    :class="{ 'is-invalid': form.errors.reference_number }"
                    :error="form.errors.reference_number"
                />

                <TextField
                    v-if="purchaseMode === 'po'"
                    id="expected_date"
                    v-model="form.expected_date"
                    type="date"
                    label="Tanggal Estimasi Tiba"
                    :class="{ 'is-invalid': form.errors.expected_date }"
                    :error="form.errors.expected_date"
                />
            </div>

            <TextareaField
                id="notes"
                v-model="form.notes"
                label="Catatan Pembelian"
                placeholder="Tambahkan instruksi khusus atau catatan pengiriman..."
                :class="{ 'is-invalid': form.errors.notes }"
                :error="form.errors.notes"
                rows="2"
            />
        </DisclosureSection>

        <!-- Section Daftar Barang yang Dipesan -->
        <div class="border-t border-slate-200 pt-3 space-y-2">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                    <h3 class="text-sm font-bold text-slate-800">Daftar Barang</h3>
                    <p class="text-xs text-slate-500">
                        Pilih barang, tentukan kemasan satuan beli, serta sesuaikan harga dan
                        diskon/pajak.
                    </p>
                </div>
                <div>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        :disabled="!form.outlet_id"
                        :title="
                            !form.outlet_id
                                ? 'Pilih outlet tujuan terlebih dahulu'
                                : 'Pilih beberapa barang sekaligus'
                        "
                        @click="showItemPicker = true"
                    >
                        <FontAwesomeIcon :icon="faListCheck" />
                        <span>Pilih Banyak</span>
                    </button>
                </div>
            </div>

            <div v-if="form.errors.items" class="text-danger text-xs mb-1">
                {{ form.errors.items }}
            </div>

            <!-- Petunjuk Jika Outlet Belum Terpilih -->
            <div
                v-if="!form.outlet_id"
                class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
            >
                Pilih outlet tujuan terlebih dahulu untuk mencari barang.
            </div>

            <!-- Daftar Item (Hybrid Inline Entry + Single-Line Horizontal Scroll) -->
            <div v-else class="space-y-2">
                <DrawerTableContainer
                    aria-label="Daftar barang pembelian"
                    :active-row-context="activeRowContext"
                >
                    <table
                        class="w-full text-xs text-left border-collapse"
                        :class="purchaseMode === 'direct' ? 'min-w-[1180px]' : 'min-w-[1000px]'"
                    >
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th class="px-2.5 py-2 min-w-[155px]">
                                    Satuan Beli <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[105px]">
                                    Qty <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[175px]">
                                    Harga Satuan (Rp) <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[120px]">Diskon (Rp)</th>
                                <th class="px-2.5 py-2 min-w-[120px]">Pajak (Rp)</th>
                                <th
                                    v-if="purchaseMode === 'direct'"
                                    class="px-2.5 py-2 min-w-[130px]"
                                >
                                    Faktor Konversi <span class="text-danger">*</span>
                                </th>
                                <th
                                    v-if="purchaseMode === 'direct'"
                                    class="px-2.5 py-2 min-w-[115px] text-right"
                                >
                                    Masuk Stok
                                </th>
                                <th class="px-2.5 py-2 min-w-[125px] text-right">Subtotal</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in form.items"
                                :key="item.inventory_item_id || index"
                                :data-nav-row="index"
                                class="align-top whitespace-nowrap"
                                :class="rowNavClass(index)"
                            >
                                <td class="px-2.5 py-2.5 text-center font-semibold text-slate-400">
                                    {{ index + 1 }}
                                </td>

                                <td class="px-2.5 py-2 table-sticky-col">
                                    <div
                                        class="font-semibold text-slate-800 max-w-[220px] truncate"
                                        :title="item.name"
                                    >
                                        {{ item.name }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        SKU: {{ item.sku || '-' }} • Dasar:
                                        <span class="font-medium text-slate-600">
                                            {{ item.base_uom_name || '-' }}
                                        </span>
                                    </div>
                                </td>

                                <td class="px-2 py-2">
                                    <SearchableDropdownField
                                        :id="'uom_' + index"
                                        v-model="item.uom_id"
                                        size="sm"
                                        placeholder="Pilih Satuan..."
                                        search-placeholder="Cari satuan..."
                                        :options="uomOptions"
                                        :searchable="true"
                                        :error="form.errors[`items.${index}.uom_id`]"
                                        required
                                        @update:model-value="onUomChange(item)"
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'qty_' + index"
                                        v-model="item.qty_ordered"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0.0001"
                                        step="any"
                                        :error="form.errors[`items.${index}.qty_ordered`]"
                                        required
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'price_' + index"
                                        v-model="item.purchase_price"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0"
                                        step="any"
                                        :error="form.errors[`items.${index}.purchase_price`]"
                                        required
                                        @update:model-value="onPriceManualInput(item)"
                                    />
                                    <div
                                        v-if="
                                            effectiveCanViewCost && getReferenceForCurrentUom(item)
                                        "
                                        class="mt-1 text-[10px] leading-tight"
                                    >
                                        <div
                                            v-if="getPriceDeviation(item)"
                                            class="flex items-center justify-between gap-1 text-amber-600 font-medium"
                                            :title="`Harga berbeda ${getPriceDeviation(item).label} dari pembelian terakhir (${formatCurrency(getReferenceForCurrentUom(item).price)})`"
                                        >
                                            <span>
                                                ⚠ {{ getPriceDeviation(item).label }} vs terakhir
                                            </span>
                                            <button
                                                type="button"
                                                tabindex="-1"
                                                class="underline hover:text-amber-800 cursor-pointer shrink-0"
                                                @click="applyReferencePrice(item)"
                                            >
                                                Pakai
                                                {{
                                                    formatCurrency(
                                                        getReferenceForCurrentUom(item).price
                                                    )
                                                }}
                                            </button>
                                        </div>
                                        <button
                                            v-else-if="isPriceDifferentFromRef(item)"
                                            type="button"
                                            tabindex="-1"
                                            class="text-main hover:underline font-medium cursor-pointer text-left"
                                            title="Klik untuk mengisi ulang dengan harga beli terakhir"
                                            @click="applyReferencePrice(item)"
                                        >
                                            Pakai terakhir:
                                            {{
                                                formatCurrency(
                                                    getReferenceForCurrentUom(item).price
                                                )
                                            }}
                                        </button>
                                        <span v-else class="text-slate-400">
                                            Terakhir ({{
                                                getReferenceForCurrentUom(item).source ===
                                                'supplier'
                                                    ? 'Supplier'
                                                    : 'Outlet'
                                            }}):
                                            {{
                                                formatCurrency(
                                                    getReferenceForCurrentUom(item).price
                                                )
                                            }}
                                        </span>
                                    </div>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'disc_' + index"
                                        v-model="item.discount_amount"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0"
                                        step="any"
                                        :error="form.errors[`items.${index}.discount_amount`]"
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'tax_' + index"
                                        v-model="item.tax_amount"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0"
                                        step="any"
                                        :error="form.errors[`items.${index}.tax_amount`]"
                                    />
                                </td>

                                <td v-if="purchaseMode === 'direct'" class="px-2 py-2">
                                    <NumberField
                                        :id="'conv_' + index"
                                        v-model="item.conversion_factor"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0.0001"
                                        step="any"
                                        :error="form.errors[`items.${index}.conversion_factor`]"
                                        required
                                    />
                                    <div
                                        v-if="
                                            item.uom_id !== item.base_uom_id &&
                                            Number(item.conversion_factor) === 1
                                        "
                                        class="text-[10px] text-amber-600 font-medium mt-0.5 flex items-center gap-1"
                                        :title="`Satuan beli berbeda dengan satuan dasar (${item.base_uom_name}), faktor konversi masih 1`"
                                    >
                                        <FontAwesomeIcon :icon="faExclamationTriangle" />
                                        <span>Cek konversi</span>
                                    </div>
                                </td>

                                <td
                                    v-if="purchaseMode === 'direct'"
                                    class="px-2.5 py-2.5 text-right font-bold text-emerald-600"
                                >
                                    {{
                                        formatQuantity(
                                            Number(item.qty_ordered || 0) *
                                                Number(item.conversion_factor || 1)
                                        )
                                    }}
                                    <span class="font-normal text-slate-400">
                                        {{ item.base_uom_name }}
                                    </span>
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-bold text-slate-800">
                                    {{ formatCurrency(calculateRowSubtotal(item)) }}
                                </td>

                                <td class="px-2 py-2 text-center">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Hapus barang"
                                        @click="removeItem(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>

                            <InlineItemAddRow
                                id="po_inline_add_item"
                                :trailing-colspan="purchaseMode === 'direct' ? 9 : 7"
                                :api-url="route('inventory.purchases.search-items')"
                                :api-params="{
                                    outlet_id: form.outlet_id,
                                    supplier_id: form.supplier_id || undefined,
                                }"
                                search-param-name="search"
                                :limit="20"
                                :min-dropdown-width="360"
                                :disabled-ids="form.items.map(i => i.inventory_item_id)"
                                :allow-select-disabled="true"
                                placeholder="+ Ketik / pilih barang..."
                                search-placeholder="Cari nama barang, SKU, atau barcode..."
                                @select="item => onInlineItemSelect(item)"
                                @duplicate="item => onInlineItemDuplicate(item)"
                            >
                                <template #option="{ item }">
                                    <div class="flex items-center justify-between gap-2 w-full">
                                        <div class="min-w-0">
                                            <div
                                                class="font-semibold text-slate-800 truncate text-xs"
                                            >
                                                {{ item.name }}
                                            </div>
                                            <div class="text-[11px] text-slate-400">
                                                SKU: {{ item.sku || '-' }} •
                                                {{ item.uom?.name || item.uom_name || '-' }}
                                            </div>
                                        </div>
                                        <div class="text-right shrink-0 text-[11px] tabular-nums">
                                            <div class="text-slate-600">
                                                Stok: {{ formatQuantity(item.current_stock ?? 0) }}
                                            </div>
                                            <div
                                                v-if="
                                                    effectiveCanViewCost && item.last_purchase_ref
                                                "
                                                class="text-[10px] text-emerald-700 font-medium"
                                            >
                                                Terakhir:
                                                {{ formatCurrency(item.last_purchase_ref.price) }}
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </InlineItemAddRow>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <!-- Peringatan Faktor Konversi Satuan -->
                <div
                    v-if="hasConversionMismatch"
                    class="p-2.5 bg-amber-50 border border-amber-200 rounded-lg text-[11px] text-amber-800 flex items-start gap-1.5"
                >
                    <FontAwesomeIcon
                        :icon="faExclamationTriangle"
                        class="text-amber-500 mt-0.5 shrink-0"
                    />
                    <div>
                        <span class="font-semibold">Perhatian:</span> Ada item dengan satuan beli
                        berbeda dari satuan dasar inventori, tetapi faktor konversi masih bernilai
                        1. Pastikan nilai konversi sudah sesuai.
                    </div>
                </div>
            </div>

            <!-- Ringkasan Total Pembelian -->
            <div
                v-if="form.items.length > 0"
                class="flex items-center justify-between p-3 bg-slate-50 border border-slate-200 rounded-lg mt-2"
            >
                <div>
                    <div class="text-xs text-slate-500">Total Barang:</div>
                    <div class="font-bold text-xs text-slate-800">
                        {{ form.items.length }} Item ({{ totalQty }} Unit)
                    </div>
                </div>
                <div class="text-right">
                    <div class="text-xs text-slate-500">Total Akhir Pembelian:</div>
                    <div class="font-bold text-base text-main">
                        {{ formatCurrency(totalAmount) }}
                    </div>
                </div>
            </div>
        </div>
    </form>

    <!-- Reusable Multi-Select Item Picker Modal -->
    <ItemPickerModal
        :show="showItemPicker"
        :outlet-id="form.outlet_id"
        :supplier-id="form.supplier_id || undefined"
        :api-url="route('inventory.purchases.search-items')"
        :already-selected-ids="form.items.map(i => i.inventory_item_id)"
        :show-last-purchase-price="effectiveCanViewCost"
        title="Pilih Barang Pembelian"
        @close="showItemPicker = false"
        @selected="onItemsSelected"
    />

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
                :title="primarySubmitTitle"
                :aria-label="primarySubmitLabel"
                :disabled="form.processing || form.items.length === 0 || !form.outlet_id"
                @click="submit(purchaseMode === 'direct' ? 'direct' : 'submit')"
            >
                {{ primarySubmitLabel }}
            </button>
        </template>
    </DraftFormFooter>
</template>

<script setup>
import { ref, computed, watch, onMounted, nextTick } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faExclamationTriangle, faListCheck } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import TextField from '@/Components/Form/TextField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'

const { outlets: userOutlets, selectedOutlet, hasFeature, can } = useAuth()
const { enums } = useEnum()

const hasPOFeature = computed(() => {
    return hasFeature(enums.value.FeatureEnum?.PURCHASE_ORDER)
})

const props = defineProps({
    purchase: {
        type: Object,
        default: null,
    },
    initialDraft: {
        type: Object,
        default: null,
    },
    suppliers: {
        type: Array,
        default: () => [],
    },
    uoms: {
        type: Array,
        default: () => [],
    },
    initialMode: {
        type: String,
        default: 'po',
    },
    supervisionEnabled: {
        type: Boolean,
        default: false,
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
})

const isMounted = ref(false)
const isReady = ref(false)
const showItemPicker = ref(false)
const purchaseMode = ref(!hasPOFeature.value ? 'direct' : props.initialMode || 'po')
const effectiveCanViewCost = computed(
    () => props.canViewCost && can(enums.value.PermissionEnum?.INVENTORY_VIEW_COST)
)

const primarySubmitLabel = computed(() => {
    if (purchaseMode.value === 'direct') {
        return 'Beli Langsung'
    }
    if (props.purchase?.status === enums.value.PurchaseOrderStatus?.Rejected) {
        return props.supervisionEnabled ? 'Ajukan Ulang' : 'Pesan Sekarang'
    }
    if (props.supervisionEnabled) {
        return 'Ajukan Persetujuan'
    }
    return 'Pesan Sekarang'
})

const primarySubmitTitle = computed(() => {
    if (purchaseMode.value === 'direct') {
        return 'Catat pembelian dan terima barang langsung tanpa validasi'
    }
    if (props.supervisionEnabled) {
        return 'Ajukan purchase order untuk diperiksa dan disetujui supervisor'
    }
    return 'Proses purchase order menjadi pesanan resmi ke pemasok'
})

onMounted(() => {
    isMounted.value = true
})

const supplierOptions = computed(() =>
    props.suppliers.map(s => ({
        label: s.name,
        value: s.id,
    }))
)

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: store.id,
    }))
)

const uomOptions = computed(() =>
    props.uoms.map(u => ({
        label: `${u.name} (${u.code})`,
        value: u.id,
    }))
)

const form = useForm({
    supplier_id: '',
    outlet_id: selectedOutlet.value?.id || '',
    reference_number: '',
    delivery_order_number: '',
    order_date: new Date().toISOString().split('T')[0],
    expected_date: '',
    notes: '',
    submit_action: 'submit',
    items: [],
})

const isEditMode = computed(() => Boolean(props.purchase?.id))
const isRevisingRejected = computed(() => props.purchase?.status === 'rejected')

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
    documentType: 'purchase_order',
    isEdit: isEditMode,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id || null,
    getPayload: () => {
        const sup = props.suppliers.find(s => String(s.id) === String(form.supplier_id))
        return {
            outlet_id: form.outlet_id || null,
            supplier_id: form.supplier_id || null,
            supplier_name: sup?.name || null,
            purchase_mode: purchaseMode.value,
            reference_number: form.reference_number || '',
            delivery_order_number: form.delivery_order_number || '',
            order_date: form.order_date || '',
            expected_date: form.expected_date || '',
            notes: form.notes || '',
            items: form.items.map(i => ({ ...i })),
        }
    },
    getSummaryMeta: () => {
        const sup = props.suppliers.find(s => String(s.id) === String(form.supplier_id))
        const estTotal = form.items.reduce(
            (sum, i) => sum + Number(i.qty_ordered || 0) * Number(i.purchase_price || 0),
            0
        )
        return {
            mode: purchaseMode.value,
            supplier_name: sup?.name || null,
            item_count: form.items.length,
            estimated_total: estTotal || null,
        }
    },
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const { tableBodyRef, activeRowContext, focusRowInput, focusRowByDuplicate, rowNavClass } =
    useTableKeyboardNav({
        getRowContext: idx => {
            const row = form.items[idx]
            if (!row) return null
            return {
                index: idx,
                title: row.name,
                subtitle: row.sku || row.base_uom_name || '',
            }
        },
    })

// Watch outlet changes: reset items if outlet changes
watch(
    () => form.outlet_id,
    (newVal, oldVal) => {
        if (!isReady.value) return
        if (oldVal && newVal !== oldVal && !props.purchase) {
            form.items = []
        }
    }
)

// Watch supplier changes: refresh last purchase price references for current rows
watch(
    () => form.supplier_id,
    async (newVal, oldVal) => {
        if (!isReady.value || newVal === oldVal) return
        if (!effectiveCanViewCost.value || !form.outlet_id || form.items.length === 0) return

        try {
            const response = await axios.get(route('inventory.purchases.last-prices'), {
                params: {
                    outlet_id: form.outlet_id,
                    supplier_id: newVal || undefined,
                    item_ids: form.items.map(i => i.inventory_item_id),
                },
            })

            const prices = response.data?.prices || {}
            form.items.forEach(row => {
                const nextRef = prices[row.inventory_item_id] || null
                row._last_purchase_ref = nextRef

                if (nextRef && !row._price_manually_edited) {
                    row.uom_id = nextRef.uom_id || row.base_uom_id
                    row.conversion_factor = Number(nextRef.conversion_factor || 1)
                    row.purchase_price = Number(nextRef.price || 0)
                }
            })
        } catch (error) {
            console.error('Failed to refresh supplier last purchase prices', error)
        }
    }
)

const calculateRowSubtotal = item => {
    const qty = Number(item.qty_ordered || 0)
    const price = Number(item.purchase_price || 0)
    const discount = Number(item.discount_amount || 0)
    const tax = Number(item.tax_amount || 0)
    const subtotal = qty * price - discount + tax
    return Math.max(0, subtotal)
}

const totalAmount = computed(() => {
    return form.items.reduce((sum, item) => sum + calculateRowSubtotal(item), 0)
})

const totalQty = computed(() => {
    return form.items.reduce((sum, item) => sum + Number(item.qty_ordered || 0), 0)
})

const hasConversionMismatch = computed(() => {
    if (purchaseMode.value !== 'direct') return false
    return form.items.some(
        item => item.uom_id !== item.base_uom_id && Number(item.conversion_factor) === 1
    )
})

const formatCurrency = value => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(value || 0)
}

const formatQuantity = value => {
    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(Number(value || 0))
}

const getReferenceForCurrentUom = item => {
    const refData = item._last_purchase_ref
    if (!refData) return null

    if (refData.uom_id && String(item.uom_id) === String(refData.uom_id)) {
        return {
            price: Number(refData.price || 0),
            conversion_factor: Number(refData.conversion_factor || 1),
            source: refData.source,
        }
    }

    if (item.base_uom_id && String(item.uom_id) === String(item.base_uom_id)) {
        return {
            price: Number(refData.base_price ?? refData.price ?? 0),
            conversion_factor: 1,
            source: refData.source,
        }
    }

    return null
}

const isPriceDifferentFromRef = item => {
    const activeRef = getReferenceForCurrentUom(item)
    if (!activeRef) return false
    return Math.abs(Number(item.purchase_price || 0) - activeRef.price) > 0.01
}

const getPriceDeviation = item => {
    const activeRef = getReferenceForCurrentUom(item)
    if (!activeRef || activeRef.price <= 0) return null

    const currentPrice = Number(item.purchase_price || 0)
    if (currentPrice <= 0) return null

    const diffRatio = (currentPrice - activeRef.price) / activeRef.price
    if (Math.abs(diffRatio) <= 0.2) return null

    const pct = Math.round(diffRatio * 100)
    return {
        ratio: diffRatio,
        label: pct > 0 ? `+${pct}%` : `${pct}%`,
    }
}

const applyReferencePrice = item => {
    const activeRef = getReferenceForCurrentUom(item)
    if (!activeRef) return
    item.purchase_price = activeRef.price
    item.conversion_factor = activeRef.conversion_factor
    item._price_manually_edited = false
}

const onPriceManualInput = item => {
    item._price_manually_edited = true
}

const onUomChange = item => {
    const activeRef = getReferenceForCurrentUom(item)
    if (activeRef) {
        if (!item._price_manually_edited) {
            item.purchase_price = activeRef.price
        }
        item.conversion_factor = activeRef.conversion_factor
    } else if (item.base_uom_id && String(item.uom_id) === String(item.base_uom_id)) {
        item.conversion_factor = 1
    }
}

const buildPurchaseRow = item => {
    const refData = effectiveCanViewCost.value ? item.last_purchase_ref || null : null
    const baseUomId = item.uom_id || item.uom?.id || (props.uoms[0]?.id ?? '')

    return {
        inventory_item_id: item.id,
        name: item.name,
        sku: item.sku || '-',
        base_uom_id: baseUomId,
        base_uom_name: item.uom?.name || item.uom_name || '-',
        uom_id: refData?.uom_id || baseUomId,
        qty_ordered: 1,
        purchase_price: refData ? Number(refData.price || 0) : 0,
        discount_amount: 0,
        tax_amount: 0,
        conversion_factor: refData ? Number(refData.conversion_factor || 1) : 1,
        _last_purchase_ref: refData,
        _price_manually_edited: false,
    }
}

const onInlineItemSelect = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 1)
        return
    }
    form.items.push(buildPurchaseRow(item))
    focusRowInput(form.items.length - 1, 1) // Focus directly to Qty (UOM pre-filled)
}

const onInlineItemDuplicate = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 1)
    }
}

const onItemsSelected = newItems => {
    if (!Array.isArray(newItems) || newItems.length === 0) return
    const firstNewIdx = form.items.length
    newItems.forEach(item => {
        const exists = form.items.find(i => String(i.inventory_item_id) === String(item.id))
        if (!exists) {
            form.items.push(buildPurchaseRow(item))
        }
    })
    if (form.items.length > firstNewIdx) {
        focusRowInput(firstNewIdx, 1)
    }
}

const removeItem = index => {
    form.items.splice(index, 1)
}

// Inisialisasi Data jika Mode Edit
watch(
    () => props.purchase,
    async data => {
        isReady.value = false
        form.reset()

        if (data) {
            form.supplier_id = data.supplier_id || ''
            form.outlet_id = data.outlet_id || selectedOutlet.value?.id || ''
            form.reference_number = data.reference_number || ''
            form.order_date = data.order_date || new Date().toISOString().split('T')[0]
            form.expected_date = data.expected_date || ''
            form.notes = data.notes || ''

            if (data.items && data.items.length > 0) {
                form.items = data.items.map(i => ({
                    inventory_item_id: i.inventory_item_id,
                    name: i.inventory_item?.name || 'Item',
                    sku: i.inventory_item?.sku || '-',
                    base_uom_id: i.inventory_item?.uom_id || '',
                    base_uom_name: i.inventory_item?.uom?.name || '-',
                    uom_id: i.uom_id || i.inventory_item?.uom_id || '',
                    qty_ordered: i.qty_ordered,
                    purchase_price: i.purchase_price,
                    discount_amount: i.discount_amount || 0,
                    tax_amount: i.tax_amount || 0,
                    conversion_factor: i.conversion_factor || 1,
                    _last_purchase_ref: effectiveCanViewCost.value
                        ? i.last_purchase_ref || null
                        : null,
                    _price_manually_edited: true,
                }))
            } else {
                form.items = []
            }
        } else if (props.initialDraft?.payload) {
            const p = props.initialDraft.payload
            if (p.purchase_mode === 'direct' || p.purchase_mode === 'po') {
                purchaseMode.value = p.purchase_mode
            }
            form.supplier_id = p.supplier_id || ''
            form.outlet_id = p.outlet_id || selectedOutlet.value?.id || ''
            form.reference_number = p.reference_number || ''
            form.delivery_order_number = p.delivery_order_number || ''
            form.order_date = p.order_date || new Date().toISOString().split('T')[0]
            form.expected_date = p.expected_date || ''
            form.notes = p.notes || ''
            form.items = Array.isArray(p.items)
                ? p.items.map(i => ({
                      inventory_item_id: i.inventory_item_id,
                      name: i.name || 'Item',
                      sku: i.sku || '-',
                      base_uom_id: i.base_uom_id || i.uom_id || '',
                      base_uom_name: i.base_uom_name || '-',
                      uom_id: i.uom_id || i.base_uom_id || '',
                      qty_ordered: i.qty_ordered ?? i.qty ?? 1,
                      purchase_price: i.purchase_price ?? i.unit_cost ?? 0,
                      discount_amount: i.discount_amount || 0,
                      tax_amount: i.tax_amount || 0,
                      conversion_factor: i.conversion_factor || 1,
                      _last_purchase_ref: null,
                      _price_manually_edited: true,
                  }))
                : []
        } else {
            // Mode Tambah Baru
            form.outlet_id =
                selectedOutlet.value?.id ||
                (userOutlets.value?.length === 1 ? userOutlets.value[0].id : '')
        }
        await nextTick()
        form.defaults()
        isReady.value = true
    },
    { immediate: true }
)

const submit = (action = 'submit') => {
    if (purchaseMode.value === 'direct' || action === 'direct') {
        form.transform(data => applyDraftId({ ...data }))
        form.post(route('inventory.purchases.direct'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: page => {
                if (!page.props.app?.flash?.failed) {
                    onPublished()
                    forceClose()
                }
            },
        })
        return
    }

    form.submit_action = 'submit'

    if (props.purchase?.id) {
        form.transform(data => ({ ...data, submit_action: action === 'draft' ? 'submit' : action }))
        form.put(route('inventory.purchases.update', props.purchase.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => forceClose(),
        })
    } else {
        form.transform(data => applyDraftId({ ...data, submit_action: 'submit' }))
        form.post(route('inventory.purchases.store'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: page => {
                if (!page.props.app?.flash?.failed) {
                    onPublished()
                    forceClose()
                }
            },
        })
    }
}
</script>
