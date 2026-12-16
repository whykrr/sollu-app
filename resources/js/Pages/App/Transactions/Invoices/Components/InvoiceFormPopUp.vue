<template>
    <div class="space-y-3">
        <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />
        <!-- Banner Error Validasi / Terbit Faktur -->
        <div
            v-if="topLevelError"
            class="bg-rose-50 border border-rose-200 text-rose-700 rounded-xl px-3 py-2 text-xs flex items-start justify-between gap-2"
        >
            <span>{{ topLevelError }}</span>
        </div>

        <!-- Section 1: Outlet, Pelanggan & Tanggal -->
        <div
            class="grid grid-cols-1 md:grid-cols-2 gap-2.5 bg-slate-50/70 border border-slate-200 rounded-xl p-3"
        >
            <AsyncOutletDropdown
                v-model="form.outlet_id"
                label="Outlet Penjualan"
                :disabled="isEdit"
                :error="form.errors.outlet_id"
                size="sm"
            />

            <AsyncSelectField
                v-model="form.customer_id"
                v-model:selected-label="selectedCustomerLabel"
                label="Pelanggan"
                placeholder="Pilih pelanggan..."
                search-placeholder="Cari nama atau nomor HP..."
                :api-url="route('api.internal.customers.search')"
                option-value="id"
                option-label="label"
                :required="outletSettings.require_customer"
                :error="form.errors.customer_id"
                size="sm"
            />

            <TextField
                id="inv_date"
                v-model="form.invoice_date"
                type="date"
                label="Tanggal Faktur"
                :error="form.errors.invoice_date"
                size="sm"
            />

            <div class="grid grid-cols-2 gap-2">
                <DropdownField
                    id="inv_term_preset"
                    v-model="selectedTermPreset"
                    label="Termin Pembayaran"
                    :options="termPresetOptions"
                    size="sm"
                />
                <TextField
                    id="inv_due_date"
                    v-model="form.due_date"
                    type="date"
                    label="Jatuh Tempo"
                    :error="form.errors.due_date"
                    size="sm"
                />
            </div>

            <TextField
                id="inv_customer_po"
                v-model="form.customer_po_number"
                label="No. PO Pelanggan (Opsional)"
                placeholder="PO/2026/001"
                size="sm"
            />

            <DropdownField
                id="inv_tax_mode"
                v-model="form.tax_mode"
                label="Mode Pajak (PPN)"
                :options="taxModeOptions"
                size="sm"
            />
        </div>

        <!-- Section 2: Tambah Item Produk / Layanan -->
        <div class="border border-slate-200 rounded-xl p-3 space-y-2.5 bg-white">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                    <h4 class="text-xs font-bold uppercase tracking-wider text-slate-700">
                        Daftar Barang / Layanan
                    </h4>
                    <p class="text-[11px] text-slate-400">
                        Ketik langsung pada baris tambah di bawah tabel, lalu tekan Enter untuk
                        berpindah kolom.
                    </p>
                </div>
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer self-start sm:self-auto"
                    :disabled="!form.outlet_id"
                    @click="showItemPicker = true"
                >
                    <FontAwesomeIcon :icon="faListCheck" />
                    <span>Pilih Banyak</span>
                </button>
            </div>

            <div v-if="form.errors.items" class="text-xs text-danger font-medium">
                {{ form.errors.items }}
            </div>

            <DrawerTableContainer
                aria-label="Daftar item faktur penjualan"
                :active-row-context="activeRowContext"
            >
                <table class="w-full text-xs min-w-[820px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                    >
                        <tr>
                            <th class="px-2.5 py-2 text-left min-w-[230px] table-sticky-col">
                                Produk / Jasa
                            </th>
                            <th class="px-2 py-2 text-right w-24">Qty</th>
                            <th class="px-2 py-2 text-center w-20">Satuan</th>
                            <th class="px-2 py-2 text-right w-36">Harga Satuan (Rp)</th>
                            <th class="px-2 py-2 text-right w-32">Diskon (Rp)</th>
                            <th class="px-2 py-2 text-right w-36">Subtotal</th>
                            <th class="px-2 py-2 text-center w-12">Aksi</th>
                        </tr>
                    </thead>
                    <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                        <tr
                            v-for="(item, idx) in form.items"
                            :key="item.product_item_id || item.product_id || idx"
                            :data-nav-row="idx"
                            class="align-top whitespace-nowrap"
                            :class="rowNavClass(idx)"
                        >
                            <td class="px-2.5 py-2 table-sticky-col">
                                <div
                                    class="font-medium text-slate-800 max-w-[220px] truncate"
                                    :title="item.product_name"
                                >
                                    {{ item.product_name }}
                                </div>
                                <div
                                    class="flex items-center gap-1.5 text-[10px] text-slate-400 mt-0.5"
                                >
                                    <span class="font-mono">{{ item.sku || '-' }}</span>
                                    <template
                                        v-if="
                                            item.track_inventory &&
                                            item.available_stock !== null &&
                                            item.available_stock !== undefined
                                        "
                                    >
                                        <span>•</span>
                                        <span
                                            :class="
                                                !outletSettings.allow_negative_stock &&
                                                Number(item.qty || 0) >
                                                    Number(item.available_stock ?? 0)
                                                    ? 'text-rose-600 font-semibold'
                                                    : 'text-emerald-700 font-medium'
                                            "
                                        >
                                            Stok: {{ formatStockQty(item.available_stock) }}
                                        </span>
                                    </template>
                                </div>
                            </td>
                            <td class="px-2 py-2">
                                <NumberField
                                    v-model="item.qty"
                                    size="sm"
                                    :select-on-focus="true"
                                    :error="form.errors[`items.${idx}.qty`]"
                                />
                            </td>
                            <td class="px-2 py-2 text-center text-slate-600 pt-3">
                                {{ item.uom_name || 'Pcs' }}
                            </td>
                            <td class="px-2 py-2">
                                <NumberField
                                    v-model="item.price"
                                    size="sm"
                                    :select-on-focus="true"
                                    :disabled="!canEditPrice"
                                    :error="form.errors[`items.${idx}.price`]"
                                />
                            </td>
                            <td class="px-2 py-2">
                                <NumberField
                                    v-model="item.discount_value"
                                    size="sm"
                                    :select-on-focus="true"
                                    :error="form.errors[`items.${idx}.discount_value`]"
                                />
                            </td>
                            <td
                                class="px-2 py-2 text-right font-semibold text-slate-800 pt-3 font-mono"
                            >
                                {{ formatCurrency(computeLineSubtotal(item)) }}
                            </td>
                            <td class="px-2 py-2 text-center pt-2">
                                <button
                                    type="button"
                                    tabindex="-1"
                                    class="text-slate-400 hover:text-danger p-1.5 cursor-pointer"
                                    title="Hapus baris"
                                    @click="removeItem(idx)"
                                >
                                    <FontAwesomeIcon :icon="faTrash" />
                                </button>
                            </td>
                        </tr>

                        <InlineItemAddRow
                            id="inv_inline_add_item"
                            :has-index-column="false"
                            :trailing-colspan="6"
                            :disabled="!form.outlet_id"
                            :api-url="route('api.internal.products.items')"
                            :api-params="{
                                outlet_id: form.outlet_id,
                                channel: 'wholesale',
                                check_promo: 0,
                                with_stock: 1,
                            }"
                            search-param-name="query"
                            :limit="15"
                            :min-dropdown-width="380"
                            :option-value="
                                item => item.product_item_id || item.product_id || item.id
                            "
                            option-label="name"
                            :disabled-ids="existingOptionIds"
                            disabled-badge-text="Sudah (+1)"
                            :allow-select-disabled="true"
                            placeholder="+ Ketik / pilih produk atau jasa..."
                            search-placeholder="Ketik nama, kode, atau SKU..."
                            hint="Enter di kolom terakhir otomatis lompat ke sini."
                            @select="item => onAddItem(item, { focusNew: true })"
                            @duplicate="item => onAddItem(item, { focusNew: true })"
                        >
                            <template #option="{ item }">
                                <div class="flex items-center justify-between gap-2 w-full">
                                    <div class="min-w-0 flex-1">
                                        <div class="font-medium text-slate-800 truncate text-xs">
                                            {{ item.name }}
                                        </div>
                                        <div
                                            class="flex items-center gap-1.5 text-[10px] text-slate-500 mt-0.5"
                                        >
                                            <span
                                                class="font-mono bg-slate-100 text-slate-700 px-1 py-0.5 rounded"
                                            >
                                                {{ item.sku || item.code || '-' }}
                                            </span>
                                            <span>•</span>
                                            <span class="font-mono font-semibold text-slate-700">
                                                {{ formatCurrency(item.price) }}
                                            </span>
                                        </div>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        <span
                                            v-if="item.track_inventory"
                                            class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold whitespace-nowrap"
                                            :class="
                                                Number(item.available_stock ?? 0) > 0
                                                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200/70'
                                                    : 'bg-rose-50 text-rose-700 border border-rose-200/70'
                                            "
                                        >
                                            Stok: {{ formatStockQty(item.available_stock ?? 0) }}
                                            {{ item.uom || 'Pcs' }}
                                        </span>
                                        <span
                                            v-else
                                            class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600"
                                        >
                                            Non-Stok
                                        </span>
                                    </div>
                                </div>
                            </template>
                        </InlineItemAddRow>
                    </tbody>
                </table>
            </DrawerTableContainer>

            <ItemPickerModal
                :show="showItemPicker"
                :outlet-id="form.outlet_id"
                :api-url="route('api.internal.products.items')"
                :extra-params="{ channel: 'wholesale', check_promo: 0, with_stock: 1 }"
                :already-selected-ids="form.items.map(i => i.product_item_id || i.product_id)"
                title="Pilih Banyak Produk / Jasa"
                @close="showItemPicker = false"
                @selected="onBulkItemsSelected"
            />
        </div>

        <!-- Section 3: Ringkasan Biaya, Pajak, Diskon & Opsi Tambahan -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-3">
            <div class="lg:col-span-6 space-y-2.5">
                <DisclosureSection
                    title="Detail Alamat, Rekening &amp; Catatan"
                    :default-open="false"
                >
                    <div class="space-y-2">
                        <TextareaField
                            id="inv_shipping_addr"
                            v-model="form.shipping_address"
                            label="Alamat Pengiriman"
                            rows="2"
                            size="sm"
                        />
                        <TextareaField
                            id="inv_bank_info"
                            v-model="form.bank_info_snapshot"
                            label="Info Rekening Pembayaran (PDF)"
                            rows="2"
                            size="sm"
                        />
                        <TextareaField
                            id="inv_tnc"
                            v-model="form.terms_and_conditions"
                            label="Syarat &amp; Ketentuan (PDF)"
                            rows="2"
                            size="sm"
                        />
                        <TextareaField
                            id="inv_notes"
                            v-model="form.notes"
                            label="Catatan Internal / Faktur"
                            rows="2"
                            size="sm"
                        />
                    </div>
                </DisclosureSection>

                <!-- Opsi DP / Pelunasan Awal Saat Terbit (Tampil pada Buat Baru maupun Edit Draf) -->
                <div
                    v-if="
                        can($enums.PermissionEnum?.SALES_INVOICE_ISSUE) ||
                        can($enums.PermissionEnum?.SALES_INVOICE_CREATE) ||
                        can($enums.PermissionEnum?.SALES_INVOICE_UPDATE)
                    "
                    class="border border-slate-200 rounded-xl p-3 space-y-2 bg-slate-50/50"
                    :class="{ 'ring-1 ring-main/30 bg-main/[0.02]': selectedTermPreset === '0' }"
                >
                    <label class="flex items-center justify-between cursor-pointer select-none">
                        <div>
                            <div class="text-xs font-semibold text-slate-700">
                                Catat Pembayaran / Uang Muka (DP) Saat Terbit
                            </div>
                            <div class="text-[11px] text-slate-400">
                                <template v-if="selectedTermPreset === '0'">
                                    Otomatis aktif untuk termin Tunai (0 Hari) — hanya dicatat saat
                                    klik Terbitkan Faktur.
                                </template>
                                <template v-else>
                                    Opsional jika pelanggan langsung membayar sebagian atau penuh
                                    saat faktur diterbitkan.
                                </template>
                            </div>
                        </div>
                        <Switch v-model="withInitialPayment" size="sm" />
                    </label>

                    <div
                        v-if="withInitialPayment"
                        class="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1"
                    >
                        <DropdownField
                            id="dp_method"
                            v-model="form.payment.payment_method_id"
                            label="Metode Pembayaran"
                            placeholder="Pilih metode..."
                            :options="paymentMethodOptions"
                            :error="form.errors['payment.payment_method_id']"
                            size="sm"
                        />
                        <NumberField
                            id="dp_amount"
                            v-model="form.payment.amount"
                            label="Nominal DP / Bayar (Rp)"
                            :error="form.errors['payment.amount']"
                            size="sm"
                            @update:model-value="onPaymentAmountManualChange"
                        />
                        <TextField
                            id="dp_ref"
                            v-model="form.payment.payment_reference"
                            label="No. Referensi"
                            placeholder="TRF-..."
                            :error="form.errors['payment.payment_reference']"
                            size="sm"
                        />
                    </div>
                </div>
            </div>

            <div
                class="lg:col-span-6 bg-slate-50 border border-slate-200 rounded-xl p-3 space-y-2 text-xs"
            >
                <div class="grid grid-cols-2 gap-2">
                    <DropdownField
                        id="inv_disc_type"
                        v-model="form.discount_type"
                        label="Diskon Faktur"
                        :options="discountTypeOptions"
                        size="sm"
                    />
                    <NumberField
                        id="inv_disc_val"
                        v-model="form.discount_value"
                        label="Nilai Diskon"
                        :disabled="form.discount_type === 'none'"
                        size="sm"
                    />
                    <NumberField
                        id="inv_tax_rate"
                        v-model="form.tax_rate"
                        label="Tarif PPN (%)"
                        size="sm"
                    />
                    <NumberField
                        id="inv_shipping_fee"
                        v-model="form.shipping_fee"
                        label="Ongkos Kirim (Rp)"
                        size="sm"
                    />
                    <NumberField
                        id="inv_other_fee"
                        v-model="form.other_fee"
                        label="Biaya Lainnya (Rp)"
                        size="sm"
                    />
                </div>

                <div class="border-t border-slate-200 pt-2 space-y-1">
                    <div class="flex justify-between text-slate-600">
                        <span>Subtotal Item</span>
                        <span class="font-mono">{{ formatCurrency(totals.subtotal) }}</span>
                    </div>
                    <div v-if="totals.discount > 0" class="flex justify-between text-rose-600">
                        <span>Diskon Faktur</span>
                        <span class="font-mono">- {{ formatCurrency(totals.discount) }}</span>
                    </div>
                    <div v-if="totals.tax > 0" class="flex justify-between text-slate-600">
                        <span
                            >PPN ({{ form.tax_rate }}%
                            {{ form.tax_mode === 'inclusive' ? 'Inklusif' : 'Eksklusif' }})</span
                        >
                        <span class="font-mono">{{ formatCurrency(totals.tax) }}</span>
                    </div>
                    <div
                        v-if="Number(form.shipping_fee) > 0"
                        class="flex justify-between text-slate-600"
                    >
                        <span>Ongkos Kirim</span>
                        <span class="font-mono">{{ formatCurrency(form.shipping_fee) }}</span>
                    </div>
                    <div
                        v-if="Number(form.other_fee) > 0"
                        class="flex justify-between text-slate-600"
                    >
                        <span>Biaya Lainnya</span>
                        <span class="font-mono">{{ formatCurrency(form.other_fee) }}</span>
                    </div>
                    <div
                        class="flex justify-between text-sm font-bold text-slate-900 border-t border-slate-200 pt-1.5"
                    >
                        <span>Grand Total</span>
                        <span class="font-mono text-main">{{
                            formatCurrency(totals.grandTotal)
                        }}</span>
                    </div>
                </div>
            </div>
        </div>

        <DraftFormFooter
            :processing="form.processing"
            :saving-draft="savingDraft"
            :show-draft-button="canUseDraft"
            @cancel="handleCancel()"
            @save-draft="saveDraft()"
        >
            <template #primary>
                <button
                    v-if="
                        outletSettings.require_approval &&
                        !can($enums.PermissionEnum?.SALES_INVOICE_APPROVE)
                    "
                    type="button"
                    class="btn btn-main cursor-pointer"
                    :disabled="form.processing || form.items.length === 0"
                    @click="submit('submit_approval')"
                >
                    Ajukan Persetujuan
                </button>
                <button
                    v-else-if="can($enums.PermissionEnum?.SALES_INVOICE_ISSUE)"
                    type="button"
                    class="btn btn-main cursor-pointer"
                    :disabled="form.processing || form.items.length === 0"
                    @click="submit('issue')"
                >
                    Terbitkan Faktur
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faListCheck } from '@fortawesome/free-solid-svg-icons'
import AsyncOutletDropdown from '@/Components/Form/AsyncOutletDropdown.vue'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import Switch from '@/Components/Form/Switch.vue'
import TextField from '@/Components/Form/TextField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { useAuth } from '@/Composable/useAuth.js'
import { useEnum } from '@/Composable/useEnum.js'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard.js'
import { useDocumentDraft } from '@/Composable/useDocumentDraft.js'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav.js'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'

const props = defineProps({
    transactionId: {
        type: String,
        default: null,
    },
    initialData: {
        type: Object,
        default: null,
    },
    initialOptions: {
        type: Object,
        default: null,
    },
    initialDraft: {
        type: Object,
        default: null,
    },
})

const { can, selectedOutlet } = useAuth()
const { enums } = useEnum()

const isEdit = computed(() => Boolean(props.transactionId))
const isReady = ref(false)
const isHydrating = ref(true)
const showItemPicker = ref(false)
const selectedCustomerLabel = ref('')
const paymentMethods = ref([])
const withInitialPayment = ref(false)
const isPaymentAmountManual = ref(false)
const outletSettings = ref({
    default_due_days: 14,
    require_customer: true,
    allow_negative_stock: false,
    allow_custom_price: true,
    default_tax_mode: 'exclusive',
    auto_apply_outlet_tax: true,
    default_tax_rate: 0,
    require_approval: false,
    default_terms_and_conditions: '',
    default_bank_info: '',
})

const today = new Date().toISOString().slice(0, 10)
const addDays = (dateStr, days) => {
    const d = new Date(dateStr || today)
    d.setDate(d.getDate() + Number(days || 0))
    return d.toISOString().slice(0, 10)
}

const form = useForm({
    outlet_id: selectedOutlet.value?.id || '',
    customer_id: '',
    invoice_date: today,
    due_date: addDays(today, 14),
    payment_term: 'credit',
    payment_term_code: 'net_14',
    customer_po_number: '',
    billing_address: '',
    shipping_address: '',
    tax_mode: 'exclusive',
    tax_rate: 0,
    discount_type: 'none',
    discount_value: 0,
    shipping_fee: 0,
    other_fee: 0,
    terms_and_conditions: '',
    bank_info_snapshot: '',
    notes: '',
    action: 'draft',
    items: [],
    payment: {
        payment_method_id: '',
        amount: 0,
        payment_reference: '',
    },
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
    documentType: 'sales_invoice',
    isEdit,
    initialDraft: props.initialDraft,
    getOutletId: () => form.outlet_id || null,
    getPayload: () => ({
        ...form.data(),
        customer_name: selectedCustomerLabel.value || null,
        selected_term_preset: selectedTermPreset.value,
    }),
    getSummaryMeta: () => ({
        customer_name: selectedCustomerLabel.value || null,
        item_count: form.items.length,
        estimated_total: form.items.reduce(
            (sum, i) => sum + Number(i.qty || 0) * Number(i.price || 0),
            0
        ),
    }),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const { tableBodyRef, activeRowContext, focusRowFirstInput, focusRowByDuplicate, rowNavClass } =
    useTableKeyboardNav({
        getRowContext: idx => {
            const row = form.items[idx]
            if (!row) return null
            return {
                index: idx,
                title: row.product_name,
                subtitle: row.sku || row.uom_name || '',
            }
        },
    })

const existingOptionIds = computed(() =>
    form.items.map(r => r.product_item_id || r.product_id).filter(Boolean)
)

const selectedTermPreset = ref('14')
const termPresetOptions = [
    { value: '0', label: 'Tunai / COD (0 Hari)' },
    { value: '7', label: 'Net 7 Hari' },
    { value: '14', label: 'Net 14 Hari' },
    { value: '30', label: 'Net 30 Hari' },
    { value: '45', label: 'Net 45 Hari' },
    { value: '60', label: 'Net 60 Hari' },
    { value: 'custom', label: 'Tanggal Kustom' },
]

const taxModeOptions = [
    { value: 'exclusive', label: 'Eksklusif (PPN di luar harga)' },
    { value: 'inclusive', label: 'Inklusif (PPN termasuk harga)' },
]

const discountTypeOptions = [
    { value: 'none', label: 'Tanpa Diskon' },
    { value: 'fixed', label: 'Nominal (Rp)' },
    { value: 'percentage', label: 'Persentase (%)' },
]

const paymentMethodOptions = computed(() =>
    paymentMethods.value.map(pm => ({ value: pm.id, label: pm.name }))
)

const canEditPrice = computed(
    () =>
        outletSettings.value.allow_custom_price &&
        can(enums.value?.PermissionEnum?.SALES_INVOICE_OVERRIDE_PRICE)
)

const computeLineSubtotal = item => {
    const gross = Number(item.qty || 0) * Number(item.price || 0)
    const disc = Math.min(gross, Number(item.discount_value || 0))
    return Math.max(0, gross - disc)
}

const totals = computed(() => {
    const subtotal = form.items.reduce((sum, item) => sum + computeLineSubtotal(item), 0)
    let discount = 0
    if (form.discount_type === 'percentage') {
        discount = (subtotal * Math.min(100, Number(form.discount_value || 0))) / 100
    } else if (form.discount_type === 'fixed') {
        discount = Math.min(subtotal, Number(form.discount_value || 0))
    }

    const taxableBase = Math.max(0, subtotal - discount)
    const rate = Math.max(0, Number(form.tax_rate || 0))
    const tax =
        rate <= 0
            ? 0
            : form.tax_mode === 'inclusive'
              ? (taxableBase * rate) / (100 + rate)
              : (taxableBase * rate) / 100

    const extra = Number(form.shipping_fee || 0) + Number(form.other_fee || 0)
    const grandTotal =
        form.tax_mode === 'inclusive' ? taxableBase + extra : taxableBase + tax + extra

    return { subtotal, discount, tax, grandTotal }
})

const formatStockQty = qty => {
    const num = Number(qty || 0)
    return Number.isInteger(num)
        ? num.toLocaleString('id-ID')
        : num.toLocaleString('id-ID', { maximumFractionDigits: 2 })
}

const topLevelError = computed(() => {
    const e = form.errors || {}
    return (
        e.status ||
        e.items ||
        e.payment ||
        e['payment.payment_method_id'] ||
        e['payment.amount'] ||
        ''
    )
})

const onPaymentAmountManualChange = () => {
    isPaymentAmountManual.value = true
}

const applyCashTermPaymentCard = () => {
    withInitialPayment.value = true
    isPaymentAmountManual.value = false
    form.payment.amount = totals.value.grandTotal
    if (paymentMethods.value.length > 0 && !form.payment.payment_method_id) {
        form.payment.payment_method_id = paymentMethods.value[0].id
    }
}

const applyOutletContext = data => {
    const cfg = data?.settings || {}
    outletSettings.value = { ...outletSettings.value, ...cfg }
    paymentMethods.value = data?.payment_methods || []

    if (!isEdit.value) {
        form.tax_mode = cfg.default_tax_mode || 'exclusive'
        form.tax_rate = cfg.auto_apply_outlet_tax ? Number(cfg.default_tax_rate || 0) : 0
        form.terms_and_conditions = cfg.default_terms_and_conditions || ''
        form.bank_info_snapshot = cfg.default_bank_info || ''
        const dueDays = String(cfg.default_due_days ?? 14)
        selectedTermPreset.value = ['0', '7', '14', '30', '45', '60'].includes(dueDays)
            ? dueDays
            : 'custom'
        form.payment_term = dueDays === '0' ? 'cash' : 'credit'
        form.payment_term_code = dueDays === '0' ? 'cash' : `net_${dueDays}`
        form.due_date = addDays(form.invoice_date, cfg.default_due_days ?? 14)
        if (dueDays === '0') {
            applyCashTermPaymentCard()
        }
    }

    if (paymentMethods.value.length > 0 && !form.payment.payment_method_id) {
        form.payment.payment_method_id = paymentMethods.value[0].id
    }
}

const loadOutletContext = async outletId => {
    if (!outletId) return
    try {
        const res = await axios.get(route('transactions.invoices.form-options'), {
            params: { outlet_id: outletId },
        })
        applyOutletContext(res.data?.data || {})
    } catch (e) {
        console.error('Gagal memuat konfigurasi outlet:', e)
    }
}

watch(
    () => form.outlet_id,
    async newId => {
        if (!newId || isHydrating.value) return
        if (isReady.value && !isEdit.value) {
            form.items = []
        }
        await loadOutletContext(newId)
    }
)

watch([selectedTermPreset, () => form.invoice_date], ([preset, invDate], [prevPreset]) => {
    if (!isReady.value) return
    if (preset === '0') {
        form.payment_term = 'cash'
        form.payment_term_code = 'cash'
        form.due_date = invDate
        if (prevPreset !== '0') {
            applyCashTermPaymentCard()
        }
    } else if (preset !== 'custom') {
        form.payment_term = 'credit'
        form.payment_term_code = `net_${preset}`
        form.due_date = addDays(invDate, preset)
        if (prevPreset === '0') {
            withInitialPayment.value = false
            isPaymentAmountManual.value = false
        }
    } else {
        form.payment_term = 'credit'
        form.payment_term_code = 'custom'
    }
})

watch(
    () => totals.value.grandTotal,
    newTotal => {
        if (
            selectedTermPreset.value === '0' &&
            withInitialPayment.value &&
            !isPaymentAmountManual.value
        ) {
            form.payment.amount = newTotal
        }
    }
)

const onAddItem = (item, { focusNew = false } = {}) => {
    if (!item) return

    const targetItemId = item.product_item_id ? String(item.product_item_id) : null
    const targetProductId = item.product_id ? String(item.product_id) : null

    const existingIdx = form.items.findIndex(row => {
        if (targetItemId) {
            return row.product_item_id && String(row.product_item_id) === targetItemId
        }
        return !row.product_item_id && targetProductId && String(row.product_id) === targetProductId
    })

    if (existingIdx !== -1) {
        const existing = form.items[existingIdx]
        existing.qty = Number(existing.qty || 0) + 1
        existing.track_inventory = Boolean(item.track_inventory)
        if (item.available_stock !== undefined) {
            existing.available_stock = item.available_stock ?? null
        }
        if (focusNew) {
            focusRowByDuplicate(existingIdx, 0)
        }
        return
    }

    form.items.push({
        product_id: item.product_id,
        product_item_id: item.product_item_id || null,
        inventory_item_id: item.inventory_item_id || null,
        product_name: item.name,
        sku: item.sku || '',
        uom_name: item.uom || 'Pcs',
        track_inventory: Boolean(item.track_inventory),
        available_stock: item.available_stock ?? null,
        qty: 1,
        price: Number(item.price || 0),
        discount_type: 'fixed',
        discount_value: 0,
        notes: '',
    })

    if (focusNew) {
        focusRowFirstInput(form.items.length - 1)
    }
}

const onBulkItemsSelected = newItems => {
    if (!Array.isArray(newItems) || newItems.length === 0) return
    const firstNewIdx = form.items.length
    newItems.forEach(item => onAddItem(item, { focusNew: false }))
    if (form.items.length > firstNewIdx) {
        focusRowFirstInput(firstNewIdx)
    }
}

const removeItem = idx => {
    form.items.splice(idx, 1)
}

onMounted(async () => {
    isHydrating.value = true
    try {
        if (isEdit.value) {
            let tx = props.initialData
            if (!tx) {
                const res = await axios.get(
                    route('transactions.invoices.show', props.transactionId)
                )
                tx = res.data?.data
            }
            if (tx) {
                form.outlet_id = tx.outlet_id
                if (props.initialOptions) {
                    applyOutletContext(props.initialOptions)
                } else {
                    await loadOutletContext(tx.outlet_id)
                }
                form.customer_id = tx.customer_id || ''
                selectedCustomerLabel.value = tx.customer?.name || ''
                form.invoice_date = tx.invoice?.invoice_date?.slice(0, 10) || today
                form.due_date = tx.invoice?.due_date?.slice(0, 10) || today
                form.payment_term = tx.invoice?.payment_term || 'credit'
                form.payment_term_code = tx.invoice?.payment_term_code || 'custom'

                const code = tx.invoice?.payment_term_code || ''
                if (form.payment_term === 'cash' || code === 'cash') {
                    selectedTermPreset.value = '0'
                } else if (
                    code.startsWith('net_') &&
                    ['7', '14', '30', '45', '60'].includes(code.slice(4))
                ) {
                    selectedTermPreset.value = code.slice(4)
                } else {
                    selectedTermPreset.value = 'custom'
                }

                form.customer_po_number = tx.invoice?.customer_po_number || ''
                form.billing_address = tx.invoice?.billing_address || ''
                form.shipping_address = tx.invoice?.shipping_address || ''
                form.tax_mode = tx.invoice?.tax_mode || 'exclusive'
                form.tax_rate = Number(tx.invoice?.tax_rate || 0)
                form.discount_type = tx.discount_type || 'none'
                form.discount_value = Number(tx.discount_value || 0)
                form.shipping_fee = Number(tx.shipping_fee || 0)
                form.other_fee = Number(tx.invoice?.other_fee ?? tx.service_charge_amount ?? 0)
                form.terms_and_conditions = tx.invoice?.terms_and_conditions || ''
                form.bank_info_snapshot = tx.invoice?.bank_info_snapshot || ''
                form.notes = tx.notes || ''
                form.items = (tx.items || []).map(i => ({
                    product_id: i.product_id,
                    product_item_id: i.product_item_id,
                    inventory_item_id: i.inventory_item_id,
                    product_name: i.product_name,
                    sku: i.sku || '',
                    uom_name: i.uom_name || 'Pcs',
                    track_inventory: Boolean(i.metadata?.track_inventory ?? false),
                    available_stock: i.available_stock ?? null,
                    qty: Number(i.qty || 1),
                    price: Number(i.price || 0),
                    discount_type: 'fixed',
                    discount_value: Number(i.discount_amount || 0),
                    notes: i.notes || '',
                }))

                if (selectedTermPreset.value === '0') {
                    applyCashTermPaymentCard()
                }
            }
        } else if (props.initialDraft?.payload) {
            const p = props.initialDraft.payload
            if (p.outlet_id) {
                form.outlet_id = String(p.outlet_id)
                await loadOutletContext(form.outlet_id)
            }
            if (p.customer_id !== undefined) form.customer_id = p.customer_id || ''
            if (p.customer_name !== undefined) selectedCustomerLabel.value = p.customer_name || ''
            if (p.invoice_date) form.invoice_date = p.invoice_date
            if (p.due_date) form.due_date = p.due_date
            if (p.payment_term) form.payment_term = p.payment_term
            if (p.payment_term_code) form.payment_term_code = p.payment_term_code
            if (p.selected_term_preset) selectedTermPreset.value = p.selected_term_preset
            if (p.customer_po_number !== undefined) form.customer_po_number = p.customer_po_number || ''
            if (p.billing_address !== undefined) form.billing_address = p.billing_address || ''
            if (p.shipping_address !== undefined) form.shipping_address = p.shipping_address || ''
            if (p.tax_mode) form.tax_mode = p.tax_mode
            if (p.tax_rate !== undefined) form.tax_rate = Number(p.tax_rate || 0)
            if (p.discount_type) form.discount_type = p.discount_type
            if (p.discount_value !== undefined) form.discount_value = Number(p.discount_value || 0)
            if (p.shipping_fee !== undefined) form.shipping_fee = Number(p.shipping_fee || 0)
            if (p.other_fee !== undefined) form.other_fee = Number(p.other_fee || 0)
            if (p.terms_and_conditions !== undefined) {
                form.terms_and_conditions = p.terms_and_conditions || ''
            }
            if (p.bank_info_snapshot !== undefined) form.bank_info_snapshot = p.bank_info_snapshot || ''
            if (p.notes !== undefined) form.notes = p.notes || ''
            if (Array.isArray(p.items)) {
                form.items = p.items.map(i => ({ ...i }))
            }
        } else if (props.initialOptions) {
            applyOutletContext(props.initialOptions)
        } else if (form.outlet_id) {
            await loadOutletContext(form.outlet_id)
        }
    } finally {
        await nextTick()
        isHydrating.value = false
        form.defaults()
        isReady.value = true
    }
})

const submit = actionType => {
    form.action = actionType
    const payloadTransform = data => {
        const base =
            !withInitialPayment.value || actionType !== 'issue'
                ? { ...data, payment: null }
                : data
        return isEdit.value ? base : applyDraftId(base)
    }

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                if (!isEdit.value) onPublished()
                forceClose()
            }
        },
    }

    if (isEdit.value) {
        form.transform(payloadTransform).put(
            route('transactions.invoices.update', props.transactionId),
            options
        )
    } else {
        form.transform(payloadTransform).post(route('transactions.invoices.store'), options)
    }
}
</script>
