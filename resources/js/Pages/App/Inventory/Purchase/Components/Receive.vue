<template>
    <form class="space-y-3" @submit.prevent="submit">
        <!-- Informasi Dokumen Pembelian -->
        <div
            v-if="purchase"
            class="bg-slate-50 border border-slate-200 p-3 rounded-lg text-xs space-y-1.5"
        >
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <div>
                    <span class="text-slate-400 block text-[11px]">Nomor PO:</span>
                    <span class="font-bold text-slate-800">{{ purchase.po_number }}</span>
                </div>
                <div>
                    <span class="text-slate-400 block text-[11px]">Pemasok:</span>
                    <span class="font-semibold text-slate-700">{{
                        purchase.supplier?.name || '-'
                    }}</span>
                </div>
                <div>
                    <span class="text-slate-400 block text-[11px]">Outlet Tujuan:</span>
                    <span class="font-semibold text-slate-700">{{
                        purchase.outlet?.name || '-'
                    }}</span>
                </div>
            </div>
            <div
                v-if="purchase.reference_number"
                class="text-slate-500 pt-1 border-t border-slate-200/60"
            >
                <span class="text-slate-400">No. Referensi:</span> {{ purchase.reference_number }}
            </div>
        </div>

        <!-- Input Tanggal Terima -->
        <div>
            <TextField
                id="received_at"
                v-model="form.received_at"
                type="date"
                label="Tanggal Diterima"
                :class="{ 'is-invalid': form.errors.received_at }"
                :error="form.errors.received_at"
                required
            />
        </div>

        <DisclosureSection title="Informasi Surat Jalan & Catatan" :default-open="true">
            <TextField
                id="delivery_order_number"
                v-model="form.delivery_order_number"
                label="Nomor Surat Jalan (DO)"
                placeholder="Misal: SJ-2026-00129"
                :class="{ 'is-invalid': form.errors.delivery_order_number }"
                :error="form.errors.delivery_order_number"
            />

            <TextareaField
                id="notes"
                v-model="form.notes"
                label="Catatan Penerimaan"
                placeholder="Kondisi barang saat tiba, nomor polisi armada, atau catatan lain..."
                :class="{ 'is-invalid': form.errors.notes }"
                :error="form.errors.notes"
                rows="2"
            />
        </DisclosureSection>

        <!-- Input Penerimaan Barang -->
        <div class="border-t border-slate-200 pt-2 space-y-2">
            <div>
                <h3 class="text-xs font-bold text-slate-800">
                    Rincian Fisik Barang & Konversi Satuan
                </h3>
                <p class="text-[11px] text-slate-500">
                    Masukkan jumlah fisik barang yang diterima pada pengiriman ini. Sesuaikan faktor
                    konversi jika kemasan berbeda dengan satuan dasar inventori.
                </p>
            </div>

            <div
                v-if="form.items.length === 0"
                class="text-center py-6 text-xs text-slate-500 border border-dashed border-slate-300 rounded-lg bg-slate-50/50"
            >
                Seluruh barang dalam pesanan pembelian ini telah diterima lengkap.
            </div>

            <div v-else class="space-y-2">
                <DrawerTableContainer
                    aria-label="Daftar barang penerimaan pembelian"
                    :active-row-context="activeRowContext"
                >
                    <table class="w-full text-xs text-left min-w-[920px] border-collapse">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                        >
                            <tr>
                                <th class="px-2.5 py-2 w-10 text-center">#</th>
                                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                                <th class="px-2.5 py-2 min-w-[100px] text-right">Dipesan</th>
                                <th class="px-2.5 py-2 min-w-[105px] text-right">Belum Tiba</th>
                                <th class="px-2.5 py-2 min-w-[140px]">
                                    Jml Diterima <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[135px]">
                                    Faktor Konversi <span class="text-danger">*</span>
                                </th>
                                <th class="px-2.5 py-2 min-w-[120px] text-right">
                                    Masuk Inventori
                                </th>
                                <th
                                    v-if="form.items.length > 1"
                                    class="px-2.5 py-2 w-10 text-center"
                                >
                                    Aksi
                                </th>
                            </tr>
                        </thead>
                        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                            <tr
                                v-for="(item, index) in form.items"
                                :key="item.purchase_order_item_id || index"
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
                                        Beli:
                                        <span class="font-medium text-slate-600">
                                            {{ item.uom_name }}
                                        </span>
                                        • Dasar:
                                        <span class="font-medium text-slate-600">
                                            {{ item.base_uom_name }}
                                        </span>
                                    </div>
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-medium text-slate-700">
                                    {{ formatQuantity(item.qty_ordered) }}
                                    <span class="font-normal text-slate-400">
                                        {{ item.uom_name }}
                                    </span>
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-bold text-amber-600">
                                    {{ formatQuantity(item.outstanding_qty) }}
                                    <span class="font-normal text-slate-400">
                                        {{ item.uom_name }}
                                    </span>
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'qty_rcv_' + index"
                                        v-model="item.qty_received"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0.0001"
                                        :max="Number(item.outstanding_qty)"
                                        step="any"
                                        :error="form.errors[`items.${index}.qty_received`]"
                                        required
                                    />
                                </td>

                                <td class="px-2 py-2">
                                    <NumberField
                                        :id="'conv_' + index"
                                        v-model="item.conversion_factor"
                                        size="sm"
                                        :select-on-focus="true"
                                        min="0.0001"
                                        step="any"
                                        :error="form.errors[`items.${index}.conversion_factor`]"
                                        title="Faktor pengali ke satuan dasar inventori (contoh: 1 dus = 24 botol, isi 24)"
                                        required
                                    />
                                    <div
                                        v-if="
                                            item.uom_name !== item.base_uom_name &&
                                            Number(item.conversion_factor) === 1
                                        "
                                        class="text-[10px] text-amber-600 font-medium mt-0.5 flex items-center gap-1"
                                        :title="`Satuan beli (${item.uom_name}) berbeda dengan satuan dasar (${item.base_uom_name}), faktor konversi masih 1`"
                                    >
                                        <FontAwesomeIcon :icon="faExclamationTriangle" />
                                        <span>Cek konversi</span>
                                    </div>
                                </td>

                                <td class="px-2.5 py-2.5 text-right font-bold text-emerald-600">
                                    {{
                                        formatQuantity(
                                            Number(item.qty_received || 0) *
                                                Number(item.conversion_factor || 1)
                                        )
                                    }}
                                    <span class="font-normal text-slate-400">
                                        {{ item.base_uom_name }}
                                    </span>
                                </td>

                                <td v-if="form.items.length > 1" class="px-2 py-2 text-center">
                                    <button
                                        type="button"
                                        tabindex="-1"
                                        class="btn btn-flat btn-sm text-danger h-[30px] w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                        title="Jangan terima barang ini sekarang"
                                        @click="removeItem(index)"
                                    >
                                        <FontAwesomeIcon :icon="faTrash" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </DrawerTableContainer>

                <!-- Peringatan Faktor Konversi Jika Satuan Berbeda Tapi Nilai 1 -->
                <div
                    v-if="hasConversionMismatch"
                    class="p-2.5 bg-amber-50 border border-amber-200 rounded-lg text-[11px] text-amber-800 flex items-start gap-1.5"
                >
                    <FontAwesomeIcon
                        :icon="faExclamationTriangle"
                        class="text-amber-500 mt-0.5 shrink-0"
                    />
                    <div>
                        <span class="font-semibold">Perhatian:</span> Terdapat item dengan satuan
                        beli berbeda dari satuan dasar inventori, tetapi faktor konversi masih
                        bernilai 1. Pastikan isi konversi sesuai jumlah satuan dasar per kemasan.
                    </div>
                </div>
            </div>
        </div>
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
            class="btn btn-main cursor-pointer"
            title="Konfirmasi penerimaan barang fisik ke gudang"
            aria-label="Terima"
            :disabled="form.processing || form.items.length === 0"
            @click="submit"
        >
            Terima
        </button>
    </Teleport>
</template>

<script setup>
import { watch, ref, computed, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faTrash, faExclamationTriangle } from '@fortawesome/free-solid-svg-icons'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'
import DisclosureSection from '@/Components/Form/DisclosureSection.vue'
import NumberField from '@/Components/Form/NumberField.vue'
import TextField from '@/Components/Form/TextField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'

const props = defineProps({
    purchase: {
        type: Object,
        default: null,
    },
})

const isMounted = ref(false)
onMounted(() => {
    isMounted.value = true
})

const form = useForm({
    delivery_order_number: '',
    received_at: new Date().toISOString().split('T')[0],
    notes: '',
    items: [],
})

const { handleCancel, forceClose } = useFormDirtyGuard({ form })

const { tableBodyRef, activeRowContext, rowNavClass } = useTableKeyboardNav({
    getRowContext: idx => {
        const row = form.items[idx]
        if (!row) return null
        return {
            index: idx,
            title: row.name,
            subtitle: `Sisa: ${formatQuantity(row.outstanding_qty)} ${row.uom_name}`,
        }
    },
})

const hasConversionMismatch = computed(() => {
    return form.items.some(
        item => item.uom_name !== item.base_uom_name && Number(item.conversion_factor) === 1
    )
})

const formatQuantity = value => {
    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(Number(value || 0))
}

watch(
    () => props.purchase,
    data => {
        form.reset()
        if (data && data.items) {
            // Filter hanya item yang masih memiliki sisa kuantitas belum diterima (outstanding > 0)
            const remainingItems = data.items
                .map(i => {
                    const ordered = Number(i.qty_ordered || 0)
                    const received = Number(i.qty_received || 0)
                    const outstanding = Math.max(0, ordered - received)
                    return {
                        purchase_order_item_id: i.id,
                        name: i.inventory_item?.name || 'Item',
                        uom_name: i.uom?.name || i.inventory_item?.uom?.name || '-',
                        base_uom_name: i.inventory_item?.uom?.name || '-',
                        qty_ordered: ordered,
                        qty_received: outstanding, // default isi sisa
                        outstanding_qty: outstanding,
                        conversion_factor: Number(i.conversion_factor || 1),
                    }
                })
                .filter(i => i.outstanding_qty > 0)

            form.items = remainingItems
        } else {
            form.items = []
        }
        form.defaults()
    },
    { immediate: true }
)

const removeItem = index => {
    form.items.splice(index, 1)
}

const submit = () => {
    if (props.purchase?.id) {
        form.post(route('inventory.purchases.receive', props.purchase.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => forceClose(),
        })
    }
}
</script>
