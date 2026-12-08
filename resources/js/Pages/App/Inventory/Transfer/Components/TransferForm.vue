<template>
    <div>
        <form class="space-y-3" @submit.prevent="submit">
            <div
                class="grid grid-cols-1 md:grid-cols-2 gap-2"
                :class="{ '!grid-cols-1': !(userOutlets.length > 1 && !selectedOutlet) }"
            >
                <!-- Pilihan Outlet Asal: HANYA jika userOutlets > 1 DAN tidak ada selectedOutlet aktif di sidebar -->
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
            </div>

            <!-- Pilihan Mode Transfer -->
            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">
                    Metode / Alur Mutasi Stok
                </label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <label
                        class="relative flex flex-col p-2.5 border rounded-lg transition-colors text-xs"
                        :class="[
                            isDirectModeDisabled
                                ? 'border-slate-200 bg-slate-100 text-slate-400 cursor-not-allowed opacity-70'
                                : form.transfer_mode === 'direct'
                                  ? 'border-primary bg-primary/5 text-primary-dark font-medium cursor-pointer'
                                  : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700 cursor-pointer',
                        ]"
                    >
                        <div class="flex items-center gap-2 mb-1">
                            <input
                                v-model="form.transfer_mode"
                                type="radio"
                                value="direct"
                                :disabled="isDirectModeDisabled"
                                class="text-primary focus:ring-primary h-3.5 w-3.5"
                            />
                            <span
                                class="font-bold text-xs"
                                :class="isDirectModeDisabled ? 'text-slate-400' : 'text-slate-900'"
                                >Transfer Langsung (1-Langkah)</span
                            >
                        </div>
                        <p class="text-[11px] text-slate-500 pl-5.5 leading-relaxed">
                            {{
                                isDirectModeDisabled
                                    ? 'Dinonaktifkan otomatis karena Anda tidak memiliki akses ke outlet tujuan.'
                                    : 'Stok langsung terpotong dari asal dan seketika masuk ke outlet tujuan.'
                            }}
                        </p>
                    </label>

                    <label
                        class="relative flex flex-col p-2.5 border rounded-lg cursor-pointer transition-colors text-xs"
                        :class="
                            form.transfer_mode === 'two_step'
                                ? 'border-primary bg-primary/5 text-primary-dark font-medium'
                                : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700'
                        "
                    >
                        <div class="flex items-center gap-2 mb-1">
                            <input
                                v-model="form.transfer_mode"
                                type="radio"
                                value="two_step"
                                class="text-primary focus:ring-primary h-3.5 w-3.5"
                            />
                            <span class="font-bold text-xs text-slate-900"
                                >Kirim & Terima (2-Langkah)</span
                            >
                        </div>
                        <p class="text-[11px] text-slate-500 pl-5.5 leading-relaxed">
                            Stok asal dipotong saat dikirim dan butuh konfirmasi penerimaan di
                            outlet tujuan.
                        </p>
                    </label>
                </div>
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
                            class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                            :disabled="!form.from_outlet_id"
                            :title="
                                !form.from_outlet_id
                                    ? 'Pilih outlet asal terlebih dahulu'
                                    : 'Buka daftar barang untuk mutasi'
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
                    v-if="!form.from_outlet_id"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
                >
                    Pilih outlet asal terlebih dahulu untuk mencari barang inventori.
                </div>

                <!-- Empty State Jika Belum Ada Item -->
                <div
                    v-else-if="form.items.length === 0"
                    class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50 space-y-2"
                >
                    <p>Belum ada barang ditambahkan untuk mutasi stok.</p>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                        :disabled="!form.from_outlet_id"
                        @click="showItemPicker = true"
                    >
                        <FontAwesomeIcon :icon="faPlus" />
                        <span>Tambah Barang</span>
                    </button>
                </div>

                <!-- Daftar Item Mutasi (Tabel Single-Line Horizontal Scroll) -->
                <DrawerTableContainer v-else aria-label="Daftar barang mutasi stok">
                    <table class="w-full text-xs text-left min-w-[820px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[220px]">Barang</th>
                                <th class="px-2.5 py-2 min-w-[120px] text-right">
                                    Stok Saat Ini (Asal)
                                </th>
                                <th class="px-2.5 py-2 min-w-[165px]">
                                    Kuantitas Transfer <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[125px] text-right">Sisa Stok Asal</th>
                                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in form.items"
                                :key="item.inventory_item_id || index"
                                class="align-top whitespace-nowrap hover:bg-slate-50/60"
                            >
                                <td class="px-2.5 py-2.5 text-center font-semibold text-slate-400">
                                    {{ index + 1 }}
                                </td>

                                <td class="px-2.5 py-2">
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
                                    {{ item.system_qty }}
                                    <span class="font-normal text-slate-400">
                                        {{ item.uom || '' }}
                                    </span>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'qty_' + index"
                                        v-model="item.qty"
                                        size="sm"
                                        placeholder="Misal: 10"
                                        min="0.01"
                                        step="any"
                                        :error="form.errors[`items.${index}.qty`]"
                                        required
                                    />
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-bold">
                                    <span
                                        :class="
                                            Number(item.system_qty || 0) - Number(item.qty || 0) < 0
                                                ? 'text-danger'
                                                : 'text-emerald-600'
                                        "
                                    >
                                        {{
                                            (Number(item.system_qty || 0) - Number(item.qty || 0))
                                                .toFixed(2)
                                                .replace(/\.00$/, '')
                                        }}
                                        <span class="font-normal text-slate-400">
                                            {{ item.uom || '' }}
                                        </span>
                                    </span>
                                </td>

                                <td class="px-2 py-2 text-center">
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
                </DrawerTableContainer>

                <!-- Ringkasan Total Mutasi -->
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
                        <div class="text-xs text-slate-500">Total Kuantitas Transfer:</div>
                        <div class="font-bold text-sm text-slate-800">
                            {{ totalQtyTransfer }} Unit
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <!-- Reusable Multi-Select Item Picker Modal -->
        <ItemPickerModal
            :show="showItemPicker"
            :outlet-id="form.from_outlet_id"
            :already-selected-ids="form.items.map(i => i.inventory_item_id)"
            title="Pilih Barang Mutasi / Transfer"
            @close="showItemPicker = false"
            @selected="onItemsSelected"
        />

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                title="Batal dan tutup formulir"
                aria-label="Batal"
                :disabled="form.processing"
                @click="handleCancel"
            >
                Batal
            </button>
            <button
                type="button"
                class="btn btn-main cursor-pointer"
                :title="
                    isEdit
                        ? 'Simpan perubahan mutasi transfer'
                        : form.transfer_mode === 'two_step'
                          ? 'Kirim barang ke outlet tujuan (butuh konfirmasi)'
                          : 'Proses transfer langsung antar-outlet'
                "
                :aria-label="
                    isEdit
                        ? 'Simpan Perubahan'
                        : form.transfer_mode === 'two_step'
                          ? 'Kirim'
                          : 'Transfer'
                "
                :disabled="
                    form.processing ||
                    form.items.length === 0 ||
                    !form.from_outlet_id ||
                    !form.to_outlet_id
                "
                @click="submit"
            >
                {{
                    isEdit
                        ? 'Simpan Perubahan'
                        : form.transfer_mode === 'two_step'
                          ? 'Kirim'
                          : 'Transfer'
                }}
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faPlus } from '@fortawesome/free-solid-svg-icons'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useAuth } from '@/Composable/useAuth'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import ItemPickerModal from '@/Components/Inventory/ItemPickerModal.vue'

const props = defineProps({
    transferData: {
        type: Object,
        default: null,
    },
    businessOutlets: {
        type: Array,
        default: () => [],
    },
})

const emit = defineEmits(['refresh'])
const { outlets: userOutlets, selectedOutlet, business, isRoot } = useAuth()
const isMounted = ref(false)
const showItemPicker = ref(false)

const initialTransferMode = computed(
    () => business.value?.settings?.default_transfer_mode || 'direct'
)

const form = useForm({
    from_outlet_id:
        selectedOutlet.value?.id ||
        (userOutlets.value?.length === 1 ? userOutlets.value[0].id : ''),
    to_outlet_id: '',
    transfer_mode: initialTransferMode.value,
    notes: '',
    items: [],
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

const isEdit = computed(() => !!props.transferData)

const fromOutletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: String(store.id),
    }))
)

const toOutletOptions = computed(() => {
    const source = props.businessOutlets?.length > 0 ? props.businessOutlets : userOutlets.value || []
    return source
        .filter(store => String(store.id) !== String(form.from_outlet_id))
        .map(store => ({
            label: store.name,
            value: String(store.id),
        }))
})

const hasDestinationAccess = computed(() => {
    if (isRoot.value || !form.to_outlet_id) return true
    return (userOutlets.value || []).some(store => String(store.id) === String(form.to_outlet_id))
})

const isDirectModeDisabled = computed(() => Boolean(form.to_outlet_id) && !hasDestinationAccess.value)

watch(
    () => form.to_outlet_id,
    newVal => {
        if (newVal && !hasDestinationAccess.value) {
            form.transfer_mode = 'two_step'
        }
    }
)

const totalQtyTransfer = computed(() => {
    const total = form.items.reduce((sum, item) => sum + Number(item.qty || 0), 0)
    return total.toFixed(2).replace(/\.00$/, '')
})

watch(
    () => form.from_outlet_id,
    (newVal, oldVal) => {
        if (oldVal && newVal !== oldVal) {
            form.items = []
            if (form.to_outlet_id === newVal) {
                form.to_outlet_id = ''
            }
        }
    }
)

onMounted(() => {
    isMounted.value = true
    form.clearErrors()

    if (props.transferData) {
        form.from_outlet_id = props.transferData.from_outlet_id
            ? String(props.transferData.from_outlet_id)
            : ''
        form.to_outlet_id = props.transferData.to_outlet_id
            ? String(props.transferData.to_outlet_id)
            : ''
        form.transfer_mode = props.transferData.transfer_mode || 'direct'
        form.notes = props.transferData.notes || ''
        form.items = (props.transferData.items || []).map(i => ({
            inventory_item_id: i.inventory_item_id,
            name: i.inventory_item?.name || i.inventoryItem?.name || '-',
            sku: i.inventory_item?.sku || i.inventoryItem?.sku || '-',
            uom: i.inventory_item?.uom?.name || i.inventoryItem?.uom?.name || '-',
            system_qty: Number(i.current_stock ?? 0),
            qty: Number(i.qty ?? 1),
        }))
        form.defaults()
    }
})

const onItemsSelected = newItems => {
    newItems.forEach(item => {
        const exists = form.items.find(i => String(i.inventory_item_id) === String(item.id))
        if (!exists) {
            form.items.unshift({
                inventory_item_id: item.id,
                name: item.name,
                sku: item.sku || '-',
                uom: item.uom?.name || item.uom_name || '-',
                system_qty: Number(item.current_stock ?? 0),
                qty: 1,
            })
        }
    })
}

const removeItem = index => {
    form.items.splice(index, 1)
}

const submit = () => {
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
        form.post(route('inventory.transfers.store'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                forceClose()
                emit('refresh')
            },
        })
    }
}
</script>
