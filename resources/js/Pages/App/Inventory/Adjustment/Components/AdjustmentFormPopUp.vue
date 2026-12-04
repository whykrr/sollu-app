<template>
    <div>
        <form class="space-y-3" @submit.prevent="submit">
            <!-- Pilihan Outlet: HANYA jika buat baru, outlet user > 1 DAN tidak ada selectedOutlet aktif di sidebar -->
            <div v-if="!isEditMode && outletOptions.length > 1 && !selectedOutlet">
                <SearchableDropdownField
                    id="outlet_id"
                    v-model="form.outlet_id"
                    label="Pilih Outlet"
                    placeholder="Pilih Outlet..."
                    search-placeholder="Cari outlet..."
                    :options="outletOptions"
                    :error="form.errors.outlet_id"
                    required
                />
            </div>

            <DisclosureSection
                title="Catatan & Info Tambahan"
                :closed-hint="form.notes ? 'Ada catatan' : 'Opsional'"
                :default-open="Boolean(form.notes)"
            >
                <TextareaField
                    id="notes"
                    v-model="form.notes"
                    label="Catatan Dokumen"
                    placeholder="Tambahkan catatan umum mengenai dokumen penyesuaian ini..."
                    :class="{ 'is-invalid': form.errors.notes }"
                    :error="form.errors.notes"
                    rows="2"
                />
            </DisclosureSection>

            <div class="border-t border-slate-200 pt-3 space-y-2">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800">Daftar Barang Penyesuaian</h3>
                        <p class="text-xs text-slate-500">
                            Pilih barang, alasan, kuantitas perubahan, dan catatan untuk
                            masing-masing item.
                        </p>
                    </div>
                    <div>
                        <button
                            type="button"
                            class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!form.outlet_id"
                            :title="
                                !form.outlet_id
                                    ? 'Pilih outlet terlebih dahulu'
                                    : 'Buka daftar barang untuk disesuaikan'
                            "
                            @click="showItemPicker = true"
                        >
                            <FontAwesomeIcon :icon="faPlus" />
                            <span>Item</span>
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
                    Pilih outlet terlebih dahulu untuk mencari barang inventori.
                </div>

                <!-- Empty State Jika Belum Ada Item -->
                <div
                    v-else-if="form.items.length === 0"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50 space-y-2"
                >
                    <p>Belum ada barang ditambahkan untuk disesuaikan.</p>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        :disabled="!form.outlet_id"
                        @click="showItemPicker = true"
                    >
                        <FontAwesomeIcon :icon="faPlus" />
                        <span>Tambah Barang</span>
                    </button>
                </div>

                <!-- Daftar Item Penyesuaian (Tabel Single-Line Horizontal Scroll) -->
                <div
                    v-else
                    class="border border-slate-200 rounded-lg overflow-x-auto max-h-96 overflow-y-auto floating-scroll"
                >
                    <table class="w-full text-xs text-left min-w-[980px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap sticky top-0 z-10"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[210px]">Barang</th>
                                <th class="px-2.5 py-2 min-w-[100px] text-right">Stok Saat Ini</th>
                                <th class="px-2.5 py-2 min-w-[165px]">
                                    Alasan <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[125px]">
                                    Perubahan Qty <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[140px]">HPP / Biaya Satuan</th>
                                <th class="px-2.5 py-2 min-w-[115px] text-right">Proyeksi Stok</th>
                                <th class="px-2.5 py-2 min-w-[185px]">Catatan</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in form.items"
                                :key="item.inventory_item_id || index"
                                class="align-top hover:bg-slate-50/60"
                            >
                                <td
                                    class="px-2.5 py-2.5 text-center font-semibold text-slate-400 whitespace-nowrap"
                                >
                                    {{ index + 1 }}
                                </td>

                                <td class="px-2.5 py-2 whitespace-nowrap">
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

                                <td
                                    class="px-2.5 py-2.5 text-right font-semibold text-slate-700 whitespace-nowrap"
                                >
                                    {{ item.current_stock ?? 0 }}
                                    <span class="font-normal text-slate-400">
                                        {{ item.uom || '' }}
                                    </span>
                                </td>

                                <td class="px-2 py-2">
                                    <DropdownField
                                        :id="'reason_' + index"
                                        v-model="item.reason"
                                        size="sm"
                                        placeholder="Pilih alasan..."
                                        :options="manualReasonOptions"
                                        :error="form.errors[`items.${index}.reason`]"
                                        required
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'qty_' + index"
                                        v-model="item.qty_change"
                                        size="sm"
                                        placeholder="-2 atau 5"
                                        step="any"
                                        :error="form.errors[`items.${index}.qty_change`]"
                                        required
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        v-if="Number(item.qty_change) > 0"
                                        :id="'unit_cost_' + index"
                                        v-model="item.unit_cost"
                                        size="sm"
                                        placeholder="Auto (Moving Avg)"
                                        min="0"
                                        step="any"
                                        :error="form.errors[`items.${index}.unit_cost`]"
                                    />
                                    <div
                                        v-else
                                        class="h-[30px] flex items-center text-[11px] text-slate-400 px-2 bg-slate-50 border border-slate-200 rounded whitespace-nowrap"
                                    >
                                        Auto (Moving Avg)
                                    </div>
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-bold whitespace-nowrap">
                                    <span
                                        :class="
                                            calculateProjectedStock(item) < 0
                                                ? 'text-danger'
                                                : 'text-emerald-600'
                                        "
                                    >
                                        {{ calculateProjectedStock(item) }}
                                        <span class="font-normal text-slate-400">
                                            {{ item.uom || '' }}
                                        </span>
                                    </span>
                                </td>

                                <td class="px-2 py-2">
                                    <TextField
                                        :id="'desc_' + index"
                                        v-model="item.description"
                                        size="sm"
                                        placeholder="Catatan (opsional)"
                                        :error="form.errors[`items.${index}.description`]"
                                    />
                                </td>

                                <td class="px-2 py-2 text-center whitespace-nowrap">
                                    <button
                                        type="button"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Hapus item"
                                        @click="removeItem(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Ringkasan Total Penyesuaian -->
                <div
                    v-if="form.items.length > 0"
                    class="flex items-center justify-between p-3 bg-slate-50 border border-slate-200 rounded-lg mt-2"
                >
                    <div>
                        <div class="text-xs text-slate-500">Total Barang:</div>
                        <div class="font-bold text-xs text-slate-800">
                            {{ form.items.length }} Item
                        </div>
                    </div>
                    <div class="text-right">
                        <div class="text-xs text-slate-500">Total Perubahan Stok:</div>
                        <div
                            class="font-bold text-sm"
                            :class="netQtyChange >= 0 ? 'text-emerald-600' : 'text-danger'"
                        >
                            {{ netQtyChange >= 0 ? '+' : '' }}{{ netQtyChange }} Unit
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <!-- Reusable Multi-Select Item Picker Modal -->
        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="form.outlet_id"
            :api-url="route('api.internal.inventory-items.search')"
            :already-selected-ids="form.items.map(i => i.inventory_item_id)"
            title="Pilih Barang Penyesuaian Stok"
            @close="showItemPicker = false"
            @selected="onItemsSelected"
        />

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                type="button"
                class="btn btn-outline-secondary mr-auto cursor-pointer"
                :disabled="form.processing || form.items.length === 0 || !form.outlet_id"
                @click="submit(true)"
            >
                Simpan Draf
            </button>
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
                class="btn btn-main cursor-pointer"
                :title="
                    requiresSupervision
                        ? 'Ajukan penyesuaian stok untuk persetujuan supervisor'
                        : 'Terapkan penyesuaian stok ke buku besar'
                "
                :aria-label="requiresSupervision ? 'Ajukan Persetujuan' : 'Terapkan'"
                :disabled="form.processing || form.items.length === 0 || !form.outlet_id"
                @click="submit(false)"
            >
                {{ requiresSupervision ? 'Ajukan Persetujuan' : 'Terapkan' }}
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faPlus } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import DropdownField from '@/Components/Form/DropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import TextField from '@/Components/Form/TextField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'

const props = defineProps({
    adjustment: {
        type: Object,
        default: null,
    },
    requiresSupervision: {
        type: Boolean,
        default: false,
    },
})

const { outlets: userOutlets, selectedOutlet } = useAuth()
const { getOptions, enums } = useEnum()

const isMounted = ref(false)
const showItemPicker = ref(false)
const isEditMode = computed(() => Boolean(props.adjustment?.id))

onMounted(() => {
    isMounted.value = true
})

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: store.id,
    }))
)

const manualReasonOptions = computed(() => {
    const initialStockVal = enums.value?.AdjustmentReason?.InitialStock || 'initial_stock'
    return (getOptions('AdjustmentReason') || []).filter(opt => opt.value !== initialStockVal)
})

const form = useForm({
    outlet_id:
        props.adjustment?.outlet_id ||
        selectedOutlet.value?.id ||
        (userOutlets.value?.length === 1 ? userOutlets.value[0].id : ''),
    notes: props.adjustment?.notes || '',
    is_draft: false,
    items: (props.adjustment?.items || []).map(item => ({
        inventory_item_id: item.inventory_item_id,
        name: item.inventory_item?.name || '-',
        sku: item.inventory_item?.sku || '-',
        uom: item.inventory_item?.uom?.name || '-',
        current_stock: Number(item.current_stock ?? 0),
        reason: item.reason || '',
        qty_change: item.qty_change ?? '',
        unit_cost: item.unit_cost ?? '',
        description: item.description || '',
    })),
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

// Watch outlet changes on create mode: reset items if outlet changes
watch(
    () => form.outlet_id,
    (newVal, oldVal) => {
        if (!isEditMode.value && oldVal && newVal !== oldVal) {
            form.items = []
        }
    }
)

const calculateProjectedStock = item => {
    const current = Number(item.current_stock || 0)
    const change = Number(item.qty_change || 0)
    return current + change
}

const netQtyChange = computed(() => {
    return form.items.reduce((sum, item) => sum + Number(item.qty_change || 0), 0)
})

const onItemsSelected = newItems => {
    newItems.forEach(item => {
        const exists = form.items.find(i => String(i.inventory_item_id) === String(item.id))
        if (!exists) {
            form.items.push({
                inventory_item_id: item.id,
                name: item.name,
                sku: item.sku || '-',
                uom: item.uom?.name || item.uom_name || '-',
                current_stock: Number(item.current_stock ?? 0),
                reason: '',
                qty_change: '',
                unit_cost: '',
                description: '',
            })
        }
    })
}

const removeItem = index => {
    form.items.splice(index, 1)
}

const submit = (asDraft = false) => {
    form.is_draft = asDraft
    if (isEditMode.value) {
        form.put(route('inventory.adjustments.update', props.adjustment.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => forceClose(),
        })
        return
    }

    form.post(route('inventory.adjustments.store'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => forceClose(),
    })
}
</script>
