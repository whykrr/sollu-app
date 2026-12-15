<template>
    <div>
        <form class="space-y-4" @submit.prevent="submit(false)">
            <!-- Info Banner Non-P&L -->
            <div
                class="rounded-lg border border-sky-200 bg-sky-50/70 px-3 py-2 text-xs text-sky-900 flex items-start gap-2"
            >
                <FontAwesomeIcon :icon="faCircleInfo" class="mt-0.5 text-sky-600 shrink-0" />
                <div>
                    Seluruh mutasi pada dokumen ini dicatat ke
                    <strong>Ekuitas Saldo Awal (Non-P&amp;L)</strong> —
                    tidak memengaruhi Laba Kotor maupun Laba Bersih operasional.
                </div>
            </div>

            <!-- Header Metadata -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <SearchableDropdownField
                    v-if="!selectedOutlet || outlets.length > 1"
                    id="ob_outlet_id"
                    v-model="form.outlet_id"
                    label="Outlet"
                    placeholder="Pilih outlet..."
                    :options="outletOptions"
                    :disabled="Boolean(document)"
                    :error="form.errors.outlet_id"
                    required
                />

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">
                        Tipe Dokumen <span class="text-danger">*</span>
                    </label>
                    <select
                        v-model="form.mode"
                        class="form-select w-full text-xs rounded-lg border border-slate-300 px-3 py-2 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                        @change="onModeChange"
                    >
                        <option
                            v-for="opt in modeOptions"
                            :key="opt.value"
                            :value="opt.value"
                        >
                            {{ opt.label }}
                        </option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">
                        Tanggal &amp; Jam Efektif
                    </label>
                    <div class="flex items-center gap-1.5">
                        <input
                            v-model="effectiveDatePart"
                            type="date"
                            :max="today"
                            class="form-input flex-1 min-w-0 text-xs rounded-lg border border-slate-300 px-2.5 py-2 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                            @change="onEffectiveDatePartChange"
                        />
                        <input
                            v-model="effectiveTimePart"
                            type="time"
                            :max="effectiveDatePart === today ? formatISOTime(new Date()) : undefined"
                            class="form-input w-24 shrink-0 text-xs rounded-lg border border-slate-300 px-2 py-2 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                            @change="onEffectiveTimePartChange"
                        />
                    </div>
                    <div v-if="form.errors.effective_date" class="text-xs text-danger mt-1">
                        {{ form.errors.effective_date }}
                    </div>
                </div>
            </div>

            <!-- Cari & Tambah Barang -->
            <div class="space-y-2 border-t border-slate-200 pt-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h4 class="text-xs font-bold text-slate-800">Daftar Barang</h4>
                        <p class="text-[11px] text-slate-500">
                            Ubah <strong>Stok Target</strong> atau <strong>Selisih (Delta)</strong> secara sinkron. Kosongkan <strong>HPP Baru</strong> jika tidak ingin mengubah harga modal.
                        </p>
                    </div>
                    <div class="relative w-full sm:w-72">
                        <input
                            v-model="searchQuery"
                            type="text"
                            placeholder="Cari nama barang / SKU / barcode..."
                            class="w-full text-xs rounded-lg border border-slate-300 pl-3 pr-8 py-1.5 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                            :disabled="!form.outlet_id"
                            @input="debouncedSearch"
                        />
                        <FontAwesomeIcon
                            v-if="isSearching"
                            :icon="faSpinner"
                            class="animate-spin text-slate-400 text-xs absolute right-2.5 top-2.5"
                        />
                        <div
                            v-if="searchResults.length > 0"
                            class="absolute z-30 left-0 right-0 mt-1 max-h-56 overflow-y-auto bg-white border border-slate-200 rounded-lg divide-y divide-slate-100"
                        >
                            <button
                                v-for="item in searchResults"
                                :key="item.id"
                                type="button"
                                class="w-full text-left px-3 py-2 text-xs hover:bg-slate-50 flex items-center justify-between gap-2 cursor-pointer"
                                @click="addItem(item)"
                            >
                                <div class="min-w-0">
                                    <div class="font-semibold text-slate-800 truncate">
                                        {{ item.name }}
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        SKU: {{ item.sku || '-' }} • {{ item.uom_name }}
                                    </div>
                                </div>
                                <div class="text-right shrink-0 text-[11px] text-slate-600 tabular-nums">
                                    <div>Stok: {{ item.effective_stock ?? item.current_stock }}</div>
                                    <div v-if="canViewCost">HPP: {{ formatIDR(item.effective_average_cost ?? item.average_cost ?? 0) }}</div>
                                </div>
                            </button>
                        </div>
                    </div>
                </div>

                <div v-if="form.errors.items" class="text-xs text-danger">
                    {{ form.errors.items }}
                </div>

                <div
                    v-if="form.items.length === 0"
                    class="py-8 text-center text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Belum ada barang ditambahkan. Gunakan kolom pencarian di atas untuk memilih barang.
                </div>

                <DrawerTableContainer v-else aria-label="Daftar item saldo awal">
                    <table class="w-full text-xs text-left min-w-[760px] border-collapse">
                        <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap">
                            <tr>
                                <th class="px-2.5 py-2 min-w-[180px]">Barang</th>
                                <th class="px-2.5 py-2 text-right">Stok per Tgl Efektif</th>
                                <th v-if="!isCostOnly" class="px-2.5 py-2 text-right w-28">
                                    Stok Target
                                </th>
                                <th v-if="!isCostOnly" class="px-2.5 py-2 text-right w-28">
                                    Selisih (Delta)
                                </th>
                                <th v-if="canViewCost" class="px-2.5 py-2 text-right">
                                    HPP Lama
                                </th>
                                <th v-if="canViewCost" class="px-2.5 py-2 text-right w-32">
                                    HPP Baru (Opsional)
                                </th>
                                <th v-if="canViewCost" class="px-2.5 py-2 text-right">
                                    Δ Nilai Aset
                                </th>
                                <th class="px-2.5 py-2 w-10"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr v-for="(row, idx) in form.items" :key="row.inventory_item_id">
                                <td class="px-2.5 py-2 align-top">
                                    <div class="font-semibold text-slate-800">{{ row.name }}</div>
                                    <div class="text-[11px] text-slate-400">
                                        {{ row.sku || '-' }} • {{ row.uom_name }}
                                    </div>
                                </td>
                                <td class="px-2.5 py-2 text-right tabular-nums text-slate-600 align-top pt-3">
                                    {{ row.current_stock }}
                                </td>
                                <td v-if="!isCostOnly" class="px-2.5 py-2 align-top">
                                    <input
                                        type="number"
                                        step="any"
                                        min="0"
                                        class="w-full text-right text-xs rounded border border-slate-300 px-2 py-1 tabular-nums focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                                        :value="row.target_qty"
                                        @input="onTargetInput(idx, $event.target.value)"
                                    />
                                </td>
                                <td v-if="!isCostOnly" class="px-2.5 py-2 align-top">
                                    <input
                                        type="number"
                                        step="any"
                                        class="w-full text-right text-xs rounded border border-slate-300 px-2 py-1 tabular-nums focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                                        :value="row.qty_delta"
                                        @input="onDeltaInput(idx, $event.target.value)"
                                    />
                                </td>
                                <td v-if="canViewCost" class="px-2.5 py-2 text-right tabular-nums text-slate-500 align-top pt-3">
                                    {{ formatIDR(row.old_average_cost || 0) }}
                                </td>
                                <td v-if="canViewCost" class="px-2.5 py-2 align-top">
                                    <input
                                        v-model="row.new_average_cost"
                                        type="number"
                                        step="any"
                                        min="0"
                                        placeholder="Tetap"
                                        class="w-full text-right text-xs rounded border border-slate-300 px-2 py-1 tabular-nums focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                                    />
                                </td>
                                <td
                                    v-if="canViewCost"
                                    class="px-2.5 py-2 text-right tabular-nums font-semibold align-top pt-3"
                                    :class="
                                        rowValueDelta(row) > 0
                                            ? 'text-emerald-700'
                                            : rowValueDelta(row) < 0
                                              ? 'text-danger'
                                              : 'text-slate-400'
                                    "
                                >
                                    {{ rowValueDelta(row) > 0 ? '+' : '' }}{{ formatIDR(rowValueDelta(row)) }}
                                </td>
                                <td class="px-2.5 py-2 text-center align-top pt-2.5">
                                    <button
                                        type="button"
                                        class="text-slate-400 hover:text-danger cursor-pointer"
                                        @click="removeItem(idx)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot v-if="canViewCost" class="bg-slate-50 border-t border-slate-200">
                            <tr>
                                <td :colspan="isCostOnly ? 4 : 6" class="px-2.5 py-2 text-right font-bold text-slate-700">
                                    Total Perubahan Nilai Aset (Non-P&amp;L)
                                </td>
                                <td
                                    class="px-2.5 py-2 text-right font-bold tabular-nums"
                                    :class="totalValueDelta >= 0 ? 'text-emerald-700' : 'text-danger'"
                                >
                                    {{ totalValueDelta > 0 ? '+' : '' }}{{ formatIDR(totalValueDelta) }}
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </DrawerTableContainer>
            </div>

            <!-- Owner-only Retroactive COGS Recalculation -->
            <div
                v-if="canRetroactiveCogs && hasCostChanges"
                class="rounded-xl border border-amber-200 bg-amber-50/60 p-3 space-y-2.5"
            >
                <label class="flex items-start justify-between gap-3 cursor-pointer">
                    <div class="space-y-0.5">
                        <div class="text-xs font-bold text-amber-900">
                            Rekalkulasi COGS Penjualan Retroaktif (Khusus Pemilik)
                        </div>
                        <p class="text-[11px] text-amber-800 leading-relaxed">
                            Default perubahan HPP bersifat <strong>prospektif</strong> (hanya berlaku untuk penjualan berikutnya). Aktifkan opsi ini hanya jika HPP awal sebelumnya salah input (mis. Rp 0) dan kamu ingin menghitung ulang HPP transaksi penjualan yang sudah lewat tanpa mengubah nominal struk pelanggan.
                        </p>
                    </div>
                    <Switch v-model="form.recalculate_retroactive_cogs" size="sm" />
                </label>

                <div v-if="form.recalculate_retroactive_cogs" class="grid grid-cols-1 sm:grid-cols-3 gap-2 pt-2 border-t border-amber-200/80">
                    <div>
                        <label class="block text-[11px] font-semibold text-amber-900 mb-1">Dari Tanggal</label>
                        <input
                            v-model="form.retroactive_from_date"
                            type="date"
                            class="w-full text-xs rounded border border-amber-300 bg-white px-2.5 py-1.5"
                            @change="previewSales"
                        />
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-amber-900 mb-1">Sampai Tanggal</label>
                        <input
                            v-model="form.retroactive_to_date"
                            type="date"
                            class="w-full text-xs rounded border border-amber-300 bg-white px-2.5 py-1.5"
                            @change="previewSales"
                        />
                    </div>
                    <div class="flex items-end">
                        <div class="text-[11px] text-amber-900 bg-white border border-amber-200 rounded px-2.5 py-1.5 w-full">
                            Terdampak:
                            <strong>{{ affectedSalesPreview.transaction_count }}</strong> transaksi
                            ({{ affectedSalesPreview.item_line_count }} baris item)
                        </div>
                    </div>
                </div>
            </div>

            <TextareaField
                id="ob_notes"
                v-model="form.notes"
                label="Catatan / Alasan Koreksi"
                placeholder="Contoh: Koreksi salah input stok awal saat migrasi dari aplikasi lama..."
                :error="form.errors.notes"
                rows="2"
            />
        </form>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                :disabled="form.processing"
                @click="handleCancel"
            >
                Batal
            </button>
            <button
                type="button"
                class="btn btn-outline-secondary cursor-pointer"
                :disabled="form.processing || form.items.length === 0"
                @click="submit(true)"
            >
                Simpan Draf
            </button>
            <button
                type="button"
                class="btn btn-main cursor-pointer"
                :disabled="form.processing || form.items.length === 0"
                @click="submit(false)"
            >
                {{ requiresSupervision ? 'Ajukan Persetujuan' : 'Simpan & Terapkan' }}
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { debounce } from 'lodash'
import { faCircleInfo, faSpinner, faTrash } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import Switch from '@/Components/Form/Switch.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatISODate, formatISOTime, resolveDefaultEffectiveTime } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'

const props = defineProps({
    document: { type: Object, default: null },
    outlets: { type: Array, default: () => [] },
    requiresSupervision: { type: Boolean, default: false },
    canRetroactiveCogs: { type: Boolean, default: false },
    canViewCost: { type: Boolean, default: true },
})

const { selectedOutlet } = useAuth()
const { getOptions } = useEnum()

const isMounted = ref(false)
const searchQuery = ref('')
const searchResults = ref([])
const isSearching = ref(false)
const affectedSalesPreview = ref({ transaction_count: 0, item_line_count: 0 })

const today = formatISODate(new Date())
const initialEffectiveDatePart = props.document?.effective_date
    ? formatISODate(props.document.effective_date)
    : today
const initialEffectiveTimePart = props.document?.effective_date
    ? formatISOTime(props.document.effective_date) || resolveDefaultEffectiveTime(initialEffectiveDatePart, today)
    : formatISOTime(new Date())

const effectiveDatePart = ref(initialEffectiveDatePart)
const effectiveTimePart = ref(initialEffectiveTimePart)

const outletOptions = computed(() =>
    (props.outlets || []).map(o => ({ value: String(o.id), label: o.name }))
)
const modeOptions = computed(() => getOptions('OpeningBalanceMode'))

const form = useForm({
    outlet_id:
        props.document?.outlet_id ||
        selectedOutlet.value?.id ||
        (props.outlets?.length === 1 ? props.outlets[0].id : ''),
    mode: props.document?.mode || 'migration_correction',
    effective_date: `${initialEffectiveDatePart} ${initialEffectiveTimePart}`,
    is_draft: true,
    recalculate_retroactive_cogs: Boolean(props.document?.recalculate_retroactive_cogs),
    retroactive_from_date: props.document?.retroactive_from_date?.slice(0, 10) || today,
    retroactive_to_date: props.document?.retroactive_to_date?.slice(0, 10) || today,
    notes: props.document?.notes || '',
    items: (props.document?.items || []).map(i => ({
        inventory_item_id: i.inventory_item_id,
        name: i.inventory_item?.name || '-',
        sku: i.inventory_item?.product_item?.sku || '',
        uom_name: i.inventory_item?.uom?.name || 'Pcs',
        input_mode: i.input_mode || 'target',
        current_stock: Number(i.system_qty_snapshot ?? 0),
        target_qty: i.target_qty !== null ? Number(i.target_qty) : Number(i.system_qty_snapshot ?? 0),
        qty_delta: Number(i.qty_delta ?? 0),
        old_average_cost: Number(i.old_average_cost ?? 0),
        new_average_cost: i.new_average_cost !== null ? Number(i.new_average_cost) : '',
        notes: i.notes || '',
    })),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

const isCostOnly = computed(() => form.mode === 'cost_revaluation')

const hasCostChanges = computed(() =>
    form.items.some(
        r =>
            r.new_average_cost !== '' &&
            r.new_average_cost !== null &&
            Math.abs(Number(r.new_average_cost) - Number(r.old_average_cost || 0)) >= 0.0001
    )
)

onMounted(() => {
    isMounted.value = true
})

const onModeChange = () => {
    if (form.mode === 'cost_revaluation') {
        form.items.forEach(row => {
            row.input_mode = 'cost_only'
            row.target_qty = row.current_stock
            row.qty_delta = 0
        })
    } else {
        form.items.forEach(row => {
            if (row.input_mode === 'cost_only') row.input_mode = 'target'
        })
    }
}

const syncEffectiveDateField = () => {
    const dateVal = effectiveDatePart.value
    const timeVal = effectiveTimePart.value || resolveDefaultEffectiveTime(dateVal, today)
    effectiveTimePart.value = timeVal
    form.effective_date = dateVal ? `${dateVal} ${timeVal}` : ''
}

const onEffectiveDatePartChange = () => {
    effectiveTimePart.value = resolveDefaultEffectiveTime(effectiveDatePart.value, today)
    syncEffectiveDateField()
    refreshEffectiveSnapshots()
}

const onEffectiveTimePartChange = () => {
    syncEffectiveDateField()
    refreshEffectiveSnapshots()
}

const debouncedSearch = debounce(async () => {
    if (!form.outlet_id || searchQuery.value.trim().length < 1) {
        searchResults.value = []
        return
    }
    isSearching.value = true
    try {
        const res = await axios.get(route('inventory.opening-balances.search-items'), {
            params: {
                outlet_id: form.outlet_id,
                search: searchQuery.value,
                effective_date: form.effective_date,
            },
        })
        searchResults.value = res.data || []
    } catch {
        searchResults.value = []
    } finally {
        isSearching.value = false
    }
}, 300)

const refreshEffectiveSnapshots = async () => {
    if (!form.outlet_id || !form.effective_date || form.items.length === 0) return
    try {
        const res = await axios.get(route('inventory.opening-balances.search-items'), {
            params: {
                outlet_id: form.outlet_id,
                effective_date: form.effective_date,
                item_ids: form.items.map(r => r.inventory_item_id),
            },
        })
        const byId = new Map((res.data || []).map(entry => [entry.id, entry]))
        form.items.forEach(row => {
            const snap = byId.get(row.inventory_item_id)
            if (!snap) return
            const nextStock = Number(snap.effective_stock ?? 0)
            row.current_stock = nextStock
            if (snap.effective_average_cost !== undefined) {
                row.old_average_cost = Number(snap.effective_average_cost || 0)
            }
            if (row.input_mode === 'target') {
                row.qty_delta = Number((Number(row.target_qty ?? 0) - nextStock).toFixed(4))
            } else if (row.input_mode === 'delta') {
                row.target_qty = Number((nextStock + Number(row.qty_delta ?? 0)).toFixed(4))
            } else {
                row.target_qty = nextStock
            }
        })
    } catch {
        // Keep existing snapshot values if request fails
    }
}

const addItem = item => {
    if (form.items.some(r => r.inventory_item_id === item.id)) {
        searchResults.value = []
        searchQuery.value = ''
        return
    }
    const effectiveStock = Number(item.effective_stock ?? item.current_stock ?? 0)
    const effectiveCost = Number(item.effective_average_cost ?? item.average_cost ?? 0)
    form.items.push({
        inventory_item_id: item.id,
        name: item.name,
        sku: item.sku || '',
        uom_name: item.uom_name || 'Pcs',
        input_mode: isCostOnly.value ? 'cost_only' : 'target',
        current_stock: effectiveStock,
        target_qty: effectiveStock,
        qty_delta: 0,
        old_average_cost: effectiveCost,
        new_average_cost: '',
        notes: '',
    })
    searchResults.value = []
    searchQuery.value = ''
}

const removeItem = idx => {
    form.items.splice(idx, 1)
}

const onTargetInput = (idx, raw) => {
    const row = form.items[idx]
    const target = Number(raw || 0)
    row.input_mode = 'target'
    row.target_qty = target
    row.qty_delta = Number((target - row.current_stock).toFixed(4))
}

const onDeltaInput = (idx, raw) => {
    const row = form.items[idx]
    const delta = Number(raw || 0)
    row.input_mode = 'delta'
    row.qty_delta = delta
    row.target_qty = Number((row.current_stock + delta).toFixed(4))
}

const rowValueDelta = row => {
    const oldVal = Math.max(0, Number(row.current_stock || 0) * Number(row.old_average_cost || 0))
    const newQty = Math.max(0, Number(row.current_stock || 0) + Number(row.qty_delta || 0))
    const newCost =
        row.new_average_cost !== '' && row.new_average_cost !== null
            ? Number(row.new_average_cost)
            : Number(row.old_average_cost || 0)
    return newQty * newCost - oldVal
}

const totalValueDelta = computed(() =>
    form.items.reduce((sum, r) => sum + rowValueDelta(r), 0)
)

const previewSales = async () => {
    if (!form.outlet_id || !form.recalculate_retroactive_cogs || form.items.length === 0) return
    try {
        const res = await axios.post(route('inventory.opening-balances.preview-affected-sales'), {
            outlet_id: form.outlet_id,
            item_ids: form.items.map(i => i.inventory_item_id),
            from_date: form.retroactive_from_date,
            to_date: form.retroactive_to_date,
        })
        affectedSalesPreview.value = res.data || { transaction_count: 0, item_line_count: 0 }
    } catch {
        affectedSalesPreview.value = { transaction_count: 0, item_line_count: 0 }
    }
}

const submit = isDraft => {
    form.is_draft = isDraft
    const payloadTransform = data => ({
        ...data,
        items: data.items.map(r => ({
            inventory_item_id: r.inventory_item_id,
            input_mode: isCostOnly.value ? 'cost_only' : r.input_mode,
            target_qty: isCostOnly.value ? null : r.target_qty,
            qty_delta: isCostOnly.value ? 0 : r.qty_delta,
            new_average_cost:
                r.new_average_cost !== '' && r.new_average_cost !== null
                    ? Number(r.new_average_cost)
                    : null,
            notes: r.notes || null,
        })),
    })

    const options = {
        preserveScroll: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) {
                forceClose()
            }
        },
    }

    if (props.document?.id) {
        form.transform(payloadTransform).put(
            route('inventory.opening-balances.update', props.document.id),
            options
        )
    } else {
        form.transform(payloadTransform).post(
            route('inventory.opening-balances.store'),
            options
        )
    }
}
</script>
