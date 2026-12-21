<template>
    <div>
        <DraftBanner :draft-meta="draftMeta" :stale-warnings="staleWarnings" />
        <div
            v-if="isRevisingRejected"
            class="mb-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 space-y-0.5"
        >
            <div class="font-bold">Revisi Dokumen Ditolak</div>
            <p v-if="rejectionBannerText" class="text-rose-700">
                Alasan sebelumnya: {{ rejectionBannerText }}
            </p>
        </div>
        <div
            v-if="hasStockShortage"
            class="mb-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 space-y-0.5"
        >
            <div class="font-bold">Stok Tersedia Tidak Cukup</div>
            <p class="text-rose-700">{{ stockShortageSummary }}</p>
        </div>
        <form class="space-y-3" @submit.prevent="submit('submit')">
            <!-- Initiation Type Selector (Push vs Pull/Request) -->
            <InitiationTypeSwitch
                v-if="showInitiationSwitch"
                v-model="form.initiation_type"
                label="Jenis Mutasi Stok"
                push-title="Kirim Stok"
                push-description="Kirim stok dari outlet Anda ke outlet tujuan."
                pull-title="Minta Stok (Request)"
                pull-description="Ajukan permintaan stok dari Gudang/outlet lain ke outlet Anda."
                :disabled="isEdit"
                @change="onInitiationTypeChange"
            />

            <!-- Active Method Banner (Read-Only Global Configuration) -->
            <div
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2 text-xs"
                :class="
                    isPullMode
                        ? 'bg-sky-50/80 border-sky-200 text-sky-900'
                        : effectiveMode === 'two_step'
                          ? 'bg-purple-50/70 border-purple-200 text-purple-900'
                          : 'bg-sky-50/70 border-sky-200 text-sky-900'
                "
            >
                <div class="flex items-center gap-2">
                    <span
                        class="badge text-[11px]"
                        :class="
                            isPullMode
                                ? 'badge-info'
                                : effectiveMode === 'two_step'
                                  ? 'badge-purple'
                                  : 'badge-info'
                        "
                    >
                        {{
                            isPullMode
                                ? 'Permintaan Stok (Request)'
                                : effectiveMode === 'two_step'
                                  ? 'Kirim & Terima (2-Langkah)'
                                  : 'Transfer Langsung (1-Langkah)'
                        }}
                    </span>
                    <span class="text-[11px] text-slate-600">
                        {{
                            isPullMode
                                ? 'Dokumen akan dikirim ke outlet penyedia (Gudang) berstatus Diminta dan terkunci hingga diproses atau ditolak.'
                                : isForcedTwoStep
                                  ? 'Otomatis beralih ke 2-Langkah karena Anda tidak memiliki akses ke outlet tujuan.'
                                  : effectiveMode === 'two_step'
                                    ? 'Stok asal terpotong saat dikirim dan perlu konfirmasi terima di outlet tujuan.'
                                    : 'Stok outlet asal langsung berpindah ke outlet tujuan secara atomik.'
                        }}
                    </span>
                </div>
                <span class="text-[11px] font-medium text-slate-500">
                    {{
                        isPullMode
                            ? 'Alur: Request → Validasi Gudang → Terima'
                            : isSupervisionEnabled
                              ? 'Alur: Pengajuan Supervisor'
                              : 'Alur: Langsung Diproses'
                    }}
                </span>
            </div>

            <div
                class="grid grid-cols-1 md:grid-cols-2 gap-2"
                :class="{ '!grid-cols-1': !(userOutlets.length > 1 && !selectedOutlet) }"
            >
                <!-- Mode PULL: Outlet Peminta (to_outlet_id) & Outlet Penyedia/Gudang (from_outlet_id) -->
                <template v-if="isPullMode">
                    <div v-if="userOutlets.length > 1 && !selectedOutlet">
                        <SearchableDropdownField
                            id="to_outlet_id"
                            v-model="form.to_outlet_id"
                            label="Outlet Peminta (Toko Anda)"
                            placeholder="Pilih Outlet Peminta..."
                            search-placeholder="Cari outlet..."
                            :options="userOutletOptions"
                            :error="form.errors.to_outlet_id"
                            :disabled="isEdit"
                            required
                        />
                    </div>
                    <div>
                        <SearchableDropdownField
                            id="from_outlet_id"
                            v-model="form.from_outlet_id"
                            label="Minta Dari Outlet (Gudang Penyedia)"
                            placeholder="Pilih Gudang / Outlet Penyedia..."
                            search-placeholder="Cari outlet penyedia..."
                            :options="providerOutletOptions"
                            :error="form.errors.from_outlet_id"
                            :disabled="!form.to_outlet_id || (form.items.length > 0 && form.from_outlet_id !== '')"
                            required
                        />
                    </div>
                </template>

                <!-- Mode PUSH: Outlet Asal (from_outlet_id) & Outlet Tujuan (to_outlet_id) -->
                <template v-else>
                    <!-- Pilihan Outlet Asal -->
                    <div v-if="userOutlets.length > 1 && !selectedOutlet">
                        <SearchableDropdownField
                            id="from_outlet_id"
                            v-model="form.from_outlet_id"
                            label="Dari Outlet (Asal)"
                            placeholder="Pilih Outlet Asal..."
                            search-placeholder="Cari outlet..."
                            :options="fromOutletOptions"
                            :error="form.errors.from_outlet_id"
                            :disabled="form.items.length > 0 && form.from_outlet_id !== ''"
                            required
                        />
                    </div>

                    <!-- Pilihan Outlet Tujuan -->
                    <div>
                        <SearchableDropdownField
                            id="to_outlet_id"
                            v-model="form.to_outlet_id"
                            label="Ke Outlet (Tujuan)"
                            placeholder="Pilih Outlet Tujuan..."
                            search-placeholder="Cari outlet..."
                            :options="toOutletOptions"
                            :error="form.errors.to_outlet_id"
                            :disabled="!form.from_outlet_id"
                            required
                        />
                    </div>
                </template>
            </div>

            <DisclosureSection
                title="Catatan & Info Tambahan"
                :closed-hint="form.notes ? 'Ada catatan' : 'Opsional'"
                :default-open="Boolean(form.notes)"
            >
                <TextareaField
                    id="notes"
                    v-model="form.notes"
                    label="Catatan Mutasi"
                    placeholder="Tambahkan catatan mengenai mutasi/perpindahan barang ini..."
                    :class="{ 'is-invalid': form.errors.notes }"
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Daftar Barang Mutasi</h3>
                        <p class="text-xs text-slate-500">
                            Pilih dan tentukan kuantitas barang yang ingin dipindahkan ke outlet
                            tujuan.
                        </p>
                    </div>
                    <div>
                        <button
                            type="button"
                            class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!form.from_outlet_id"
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

                <div
                    v-if="!form.from_outlet_id"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet asal terlebih dahulu untuk mencari barang inventori.
                </div>

                <DrawerTableContainer
                    v-else
                    aria-label="Daftar barang mutasi stok"
                    :active-row-context="activeRowContext"
                >
                    <table class="w-full text-xs text-left min-w-[820px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th class="px-2.5 py-2 min-w-[130px] text-right">
                                    {{ isPullMode ? 'Stok Tersedia (Gudang)' : 'Stok Tersedia (Asal)' }}
                                </th>
                                <th class="px-2.5 py-2 min-w-[165px]">
                                    {{ isPullMode ? 'Qty Diminta' : 'Kuantitas Transfer' }}
                                    <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[125px] text-right">
                                    {{ isPullMode ? 'Sisa di Gudang' : 'Sisa Stok Asal' }}
                                </th>
                                <th v-if="canViewHpp" class="px-2.5 py-2 min-w-[130px] text-right">
                                    Estimasi HPP
                                </th>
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
                                        SKU: {{ item.sku || '-' }} •
                                        <span class="font-medium text-slate-600">
                                            {{ item.uom || '-' }}
                                        </span>
                                    </div>
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-semibold text-slate-700">
                                    <div
                                        :class="
                                            getItemAvailableStock(item) <= 0
                                                ? 'text-danger'
                                                : 'text-slate-700'
                                        "
                                    >
                                        {{ getItemAvailableStock(item) }}
                                        <span class="font-normal text-slate-400">
                                            {{ item.uom || '' }}
                                        </span>
                                    </div>
                                    <div
                                        v-if="Number(item.reserved_stock || 0) > 0"
                                        class="text-[10px] font-medium text-amber-700"
                                    >
                                        Terkunci: {{ item.reserved_stock }}
                                    </div>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'qty_' + index"
                                        v-model="item.qty"
                                        size="sm"
                                        :select-on-focus="true"
                                        placeholder="Misal: 10"
                                        min="0.01"
                                        step="any"
                                        :error="
                                            form.errors[`items.${index}.qty`] ||
                                            getRowStockError(index)
                                        "
                                        required
                                    />
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-bold">
                                    <span
                                        :class="
                                            getItemAvailableStock(item) - Number(item.qty || 0) < 0
                                                ? 'text-danger'
                                                : 'text-emerald-600'
                                        "
                                    >
                                        {{
                                            (
                                                getItemAvailableStock(item) - Number(item.qty || 0)
                                            )
                                                .toFixed(2)
                                                .replace(/\.00$/, '')
                                        }}
                                        <span class="font-normal text-slate-400">
                                            {{ item.uom || '' }}
                                        </span>
                                    </span>
                                </td>

                                <td
                                    v-if="canViewHpp"
                                    class="px-2.5 py-2.5 text-right font-medium text-slate-700"
                                >
                                    {{
                                        item.average_cost
                                            ? formatCurrency(
                                                  Number(item.average_cost) * Number(item.qty || 0)
                                              )
                                            : '-'
                                    }}
                                </td>

                                <td class="px-2 py-2 text-center">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Hapus item"
                                        @click="removeItem(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>

                            <InlineItemAddRow
                                id="trf_inline_add_item"
                                :trailing-colspan="canViewHpp ? 5 : 4"
                                :api-url="transferSearchUrl"
                                :api-params="{
                                    outlet_id: form.from_outlet_id,
                                    initiation_type: form.initiation_type,
                                }"
                                search-param-name="query"
                                :limit="20"
                                :min-dropdown-width="340"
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
                                        <div
                                            class="text-right shrink-0 text-[11px] text-slate-600 tabular-nums"
                                        >
                                            <div>
                                                Tersedia:
                                                {{ item.available_stock ?? item.current_stock ?? 0 }}
                                            </div>
                                            <div
                                                v-if="Number(item.reserved_stock || 0) > 0"
                                                class="text-[10px] text-amber-700 font-medium"
                                            >
                                                Terkunci: {{ item.reserved_stock }}
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </InlineItemAddRow>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <!-- Ringkasan Total Mutasi -->
                <div
                    v-if="form.items.length > 0"
                    class="flex flex-wrap items-center justify-between gap-3 p-3 bg-slate-50 border border-slate-200 rounded-lg mt-2"
                >
                    <div>
                        <div class="text-xs text-slate-500">Total Barang:</div>
                        <div class="font-bold text-xs text-slate-800">
                            {{ form.items.length }} Item
                        </div>
                    </div>
                    <div v-if="canViewHpp" class="text-right">
                        <div class="text-xs text-slate-500">Estimasi Total Nilai HPP:</div>
                        <div class="font-bold text-sm text-slate-800">
                            {{ formatCurrency(totalEstimatedHpp) }}
                        </div>
                    </div>
                    <div class="text-right">
                        <div class="text-xs text-slate-500">Total Kuantitas Transfer:</div>
                        <div class="font-bold text-sm text-slate-800">
                            {{ totalQtyTransfer }} Unit
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="form.from_outlet_id"
            :api-url="transferSearchUrl"
            :extra-params="{ initiation_type: form.initiation_type }"
            :already-selected-ids="form.items.map(i => i.inventory_item_id)"
            title="Pilih Barang Mutasi / Transfer"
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
                    :disabled="
                        form.processing ||
                        form.items.length === 0 ||
                        !form.from_outlet_id ||
                        !form.to_outlet_id ||
                        hasStockShortage
                    "
                    @click="submit('submit')"
                >
                    {{ primarySubmitLabel }}
                </button>
            </template>
        </DraftFormFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, nextTick, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faListCheck } from '@fortawesome/free-solid-svg-icons'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useDocumentDraft } from '@/Composable/useDocumentDraft'
import { useAuth } from '@/Composable/useAuth'
import DraftBanner from '@/Components/UI/DraftBanner.vue'
import DraftFormFooter from '@/Components/UI/DraftFormFooter.vue'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import InlineItemAddRow from '@/Components/Tables/InlineItemAddRow.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'
import InitiationTypeSwitch from '@/Components/Inventory/InitiationTypeSwitch.vue'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import { useInventoryStockValidation } from '@/Composable/useInventoryStockValidation'

const props = defineProps({
    transferData: {
        type: Object,
        default: null,
    },
    initialDraft: {
        type: Object,
        default: null,
    },
    businessOutlets: {
        type: Array,
        default: () => [],
    },
    transferSettings: {
        type: Object,
        default: () => ({
            transfer_mode: 'direct',
            show_hpp: true,
            allow_stock_request: false,
            allow_partial_fulfillment: false,
        }),
    },
    canViewHpp: {
        type: Boolean,
        default: false,
    },
    isSupervisionEnabled: {
        type: Boolean,
        default: false,
    },
    allowNegativeStock: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['refresh'])
const { outlets: userOutlets, selectedOutlet, isRoot } = useAuth()
const isHydratingDraft = ref(false)
const showItemPicker = ref(false)
const transferSearchUrl = route('inventory.transfers.search-items')

const defaultUserOutletId = computed(
    () =>
        selectedOutlet.value?.id ||
        (userOutlets.value?.length === 1 ? String(userOutlets.value[0].id) : '')
)

const form = useForm({
    initiation_type: 'push',
    from_outlet_id: defaultUserOutletId.value,
    to_outlet_id: '',
    submit_action: 'submit',
    notes: '',
    items: [],
})

const isEdit = computed(() => !!props.transferData)
const isPullMode = computed(() => form.initiation_type === 'pull')
const showInitiationSwitch = computed(
    () => Boolean(props.transferSettings?.allow_stock_request) && !isEdit.value
)
const isRevisingRejected = computed(() => props.transferData?.status === 'rejected')
const rejectionBannerText = computed(
    () => props.transferData?.rejection_reason || props.transferData?.notes || ''
)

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
    documentType: 'stock_transfer',
    isEdit,
    initialDraft: props.initialDraft,
    getOutletId: () => (isPullMode.value ? form.to_outlet_id || null : form.from_outlet_id || null),
    getPayload: () => {
        const toOpt = toOutletOptions.value.find(o => String(o.value) === String(form.to_outlet_id))
        return {
            initiation_type: form.initiation_type,
            from_outlet_id: form.from_outlet_id || null,
            to_outlet_id: form.to_outlet_id || null,
            to_outlet_name: toOpt?.label || null,
            notes: form.notes || '',
            items: form.items.map(i => ({
                inventory_item_id: i.inventory_item_id,
                name: i.name,
                sku: i.sku,
                uom: i.uom,
                system_qty: Number(i.system_qty ?? 0),
                average_cost: i.average_cost ?? null,
                qty: Number(i.qty ?? 1),
            })),
        }
    },
    getSummaryMeta: () => {
        const toOpt = toOutletOptions.value.find(o => String(o.value) === String(form.to_outlet_id))
        return {
            to_outlet_name: toOpt?.label || null,
            item_count: form.items.length,
        }
    },
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form, onSaveDraft: draftSaverFn })

const { tableBodyRef, activeRowContext, focusRowFirstInput, focusRowByDuplicate, rowNavClass } =
    useTableKeyboardNav({
        getRowContext: idx => {
            const row = form.items[idx]
            if (!row) return null
            return {
                index: idx,
                title: row.name,
                subtitle: row.sku || row.uom || '',
            }
        },
    })

const userOutletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: String(store.id),
    }))
)

const fromOutletOptions = userOutletOptions

const toOutletOptions = computed(() => {
    const source =
        props.businessOutlets?.length > 0 ? props.businessOutlets : userOutlets.value || []
    return source
        .filter(store => String(store.id) !== String(form.from_outlet_id))
        .map(store => ({
            label: store.name,
            value: String(store.id),
        }))
})

const providerOutletOptions = computed(() => {
    const source =
        props.businessOutlets?.length > 0 ? props.businessOutlets : userOutlets.value || []
    return source
        .filter(store => String(store.id) !== String(form.to_outlet_id))
        .map(store => ({
            label: store.name,
            value: String(store.id),
        }))
})

const onInitiationTypeChange = type => {
    if (isEdit.value) return
    form.items = []
    if (type === 'pull') {
        form.to_outlet_id = defaultUserOutletId.value
        form.from_outlet_id = ''
    } else {
        form.from_outlet_id = defaultUserOutletId.value
        form.to_outlet_id = ''
    }
}

const hasDestinationAccess = computed(() => {
    if (isRoot.value || !form.to_outlet_id) return true
    return (userOutlets.value || []).some(store => String(store.id) === String(form.to_outlet_id))
})

const configuredMode = computed(() => props.transferSettings?.transfer_mode || 'direct')
const isForcedTwoStep = computed(
    () =>
        configuredMode.value === 'direct' &&
        Boolean(form.to_outlet_id) &&
        !hasDestinationAccess.value
)
const effectiveMode = computed(() => (isForcedTwoStep.value ? 'two_step' : configuredMode.value))

const primarySubmitLabel = computed(() => {
    if (isRevisingRejected.value) {
        if (isPullMode.value || props.isSupervisionEnabled) {
            return 'Ajukan Ulang'
        }
        return effectiveMode.value === 'two_step' ? 'Revisi & Kirim Mutasi' : 'Revisi & Terapkan'
    }
    if (isPullMode.value) {
        return 'Kirim Permintaan Stok'
    }
    if (isEdit.value && props.transferData?.status === 'pending') {
        return 'Simpan Perubahan'
    }
    if (props.isSupervisionEnabled) {
        return 'Ajukan Mutasi'
    }
    return effectiveMode.value === 'two_step' ? 'Kirim Mutasi' : 'Simpan & Terapkan'
})

const getItemAvailableStock = item => {
    if (item?.available_stock !== undefined && item?.available_stock !== null) {
        return Number(item.available_stock)
    }
    return Number(item?.system_qty ?? 0) - Math.max(0, Number(item?.reserved_stock ?? 0))
}

const {
    hasStockShortage,
    stockShortageSummary,
    getRowError: getRowStockError,
} = useInventoryStockValidation({
    rows: computed(() => form.items),
    allowNegativeStock: computed(() => props.allowNegativeStock),
    getCurrentStock: row => Number(row?.system_qty ?? 0),
    getReservedStock: row => Math.max(0, Number(row?.reserved_stock ?? 0)),
    getAvailableStock: getItemAvailableStock,
})

const totalQtyTransfer = computed(() => {
    const total = form.items.reduce((sum, item) => sum + Number(item.qty || 0), 0)
    return total.toFixed(2).replace(/\.00$/, '')
})

const totalEstimatedHpp = computed(() => {
    return form.items.reduce(
        (sum, item) => sum + Number(item.average_cost || 0) * Number(item.qty || 0),
        0
    )
})

const formatCurrency = val => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val || 0))
}

watch(
    () => form.from_outlet_id,
    (newVal, oldVal) => {
        if (!isHydratingDraft.value && oldVal && newVal !== oldVal) {
            form.items = []
            if (!isPullMode.value && form.to_outlet_id === newVal) {
                form.to_outlet_id = ''
            }
        }
    }
)

watch(
    () => form.to_outlet_id,
    (newVal, oldVal) => {
        if (!isHydratingDraft.value && isPullMode.value && oldVal && newVal !== oldVal) {
            if (form.from_outlet_id === newVal) {
                form.from_outlet_id = ''
                form.items = []
            }
        }
    }
)

onMounted(async () => {
    form.clearErrors()

    if (props.transferData) {
        form.initiation_type = props.transferData.initiation_type || 'push'
        form.from_outlet_id = props.transferData.from_outlet_id
            ? String(props.transferData.from_outlet_id)
            : ''
        form.to_outlet_id = props.transferData.to_outlet_id
            ? String(props.transferData.to_outlet_id)
            : ''
        form.notes = props.transferData.notes || ''
        form.items = (props.transferData.items || []).map(i => ({
            inventory_item_id: i.inventory_item_id,
            name: i.inventory_item?.name || i.inventoryItem?.name || '-',
            sku: i.inventory_item?.sku || i.inventoryItem?.sku || '-',
            uom: i.inventory_item?.uom?.name || i.inventoryItem?.uom?.name || '-',
            system_qty: Number(i.current_stock ?? 0),
            reserved_stock: Math.max(0, Number(i.reserved_stock ?? 0)),
            available_stock:
                i.available_stock !== undefined && i.available_stock !== null
                    ? Number(i.available_stock)
                    : Number(i.current_stock ?? 0) - Math.max(0, Number(i.reserved_stock ?? 0)),
            average_cost: i.unit_cost ?? null,
            qty: Number(i.qty ?? 1),
        }))
        form.defaults()
    } else if (props.initialDraft?.payload) {
        isHydratingDraft.value = true
        const p = props.initialDraft.payload
        if (p.initiation_type) form.initiation_type = p.initiation_type
        if (p.from_outlet_id) form.from_outlet_id = String(p.from_outlet_id)
        if (p.to_outlet_id) form.to_outlet_id = String(p.to_outlet_id)
        if (p.notes !== undefined) form.notes = p.notes || ''
        if (Array.isArray(p.items)) {
            form.items = p.items.map(i => ({
                inventory_item_id: i.inventory_item_id || i.id,
                name: i.name || '-',
                sku: i.sku || '-',
                uom: i.uom || '-',
                system_qty: Number(i.system_qty ?? i.current_stock ?? 0),
                reserved_stock: Math.max(0, Number(i.reserved_stock ?? 0)),
                available_stock:
                    i.available_stock !== undefined && i.available_stock !== null
                        ? Number(i.available_stock)
                        : Number(i.system_qty ?? i.current_stock ?? 0) -
                          Math.max(0, Number(i.reserved_stock ?? 0)),
                average_cost: i.average_cost ?? i.unit_cost ?? null,
                qty: Number(i.qty ?? 1),
            }))
        }
        await nextTick()
        form.defaults()
        isHydratingDraft.value = false
    }
})

const buildTransferRow = item => {
    const cur = Number(item.current_stock ?? 0)
    const res = Math.max(0, Number(item.reserved_stock ?? 0))
    return {
        inventory_item_id: item.id,
        name: item.name,
        sku: item.sku || '-',
        uom: item.uom?.name || item.uom_name || '-',
        system_qty: cur,
        reserved_stock: res,
        available_stock:
            item.available_stock !== undefined && item.available_stock !== null
                ? Number(item.available_stock)
                : cur - res,
        average_cost: item.average_cost ?? null,
        qty: 1,
    }
}

const onInlineItemSelect = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
        return
    }
    form.items.push(buildTransferRow(item))
    focusRowFirstInput(form.items.length - 1)
}

const onInlineItemDuplicate = item => {
    const existingIdx = form.items.findIndex(i => String(i.inventory_item_id) === String(item.id))
    if (existingIdx !== -1) {
        focusRowByDuplicate(existingIdx, 0)
    }
}

const onItemsSelected = newItems => {
    if (!Array.isArray(newItems) || newItems.length === 0) return
    const firstNewIdx = form.items.length
    newItems.forEach(item => {
        const exists = form.items.find(i => String(i.inventory_item_id) === String(item.id))
        if (!exists) {
            form.items.push(buildTransferRow(item))
        }
    })
    if (form.items.length > firstNewIdx) {
        focusRowFirstInput(firstNewIdx)
    }
}

const removeItem = index => {
    form.items.splice(index, 1)
}

const submit = action => {
    if (hasStockShortage.value) return
    form.submit_action = action
    if (isEdit.value) {
        form.put(route('inventory.transfers.update', props.transferData.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                forceClose()
                emit('refresh')
            },
        })
    } else {
        form.transform(data => applyDraftId({ ...data, submit_action: 'submit' }))
        form.post(route('inventory.transfers.store'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: page => {
                if (!page.props.app?.flash?.failed) {
                    onPublished()
                    forceClose()
                    emit('refresh')
                }
            },
        })
    }
}
</script>
