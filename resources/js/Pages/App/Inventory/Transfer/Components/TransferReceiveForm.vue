<template>
    <div class="space-y-3">
        <!-- Transfer Header Summary -->
        <div
            v-if="transferData"
            class="grid grid-cols-1 sm:grid-cols-3 gap-2 bg-slate-50 p-3 rounded-lg border border-slate-200 text-xs"
        >
            <div>
                <span class="text-slate-500 font-medium">No. Dokumen Transfer</span>
                <p class="font-bold text-slate-800 mt-0.5">{{ transferData.transfer_number }}</p>
            </div>
            <div>
                <span class="text-slate-500 font-medium">Dari Outlet (Pengirim)</span>
                <p class="font-semibold text-slate-800 mt-0.5">
                    {{ transferData.from_outlet?.name || transferData.fromOutlet?.name || '-' }}
                </p>
            </div>
            <div>
                <span class="text-slate-500 font-medium">Ke Outlet (Tujuan Anda)</span>
                <p class="font-semibold text-slate-800 mt-0.5">
                    {{ transferData.to_outlet?.name || transferData.toOutlet?.name || '-' }}
                </p>
            </div>
        </div>

        <!-- Summary KPI Widgets -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
            <div class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                <span class="text-[11px] text-slate-500 font-medium block">Total Jenis Item</span>
                <span class="text-base font-bold text-slate-800">{{ form.items.length }}</span>
            </div>
            <div class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                <span class="text-[11px] text-slate-500 font-medium block">Total Qty Dikirim</span>
                <span class="text-base font-bold text-slate-800">{{ totalQtySentFormatted }}</span>
            </div>
            <div class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                <span class="text-[11px] text-slate-500 font-medium block">Total Qty Diterima</span>
                <span class="text-base font-bold text-emerald-600">{{
                    totalQtyReceivedFormatted
                }}</span>
            </div>
            <div class="p-2.5 rounded-lg border border-slate-200 bg-slate-50 text-center">
                <span class="text-[11px] text-slate-500 font-medium block">Total Selisih</span>
                <span
                    class="text-base font-bold"
                    :class="totalDiscrepancy > 0 ? 'text-rose-600' : 'text-slate-400'"
                >
                    {{ totalDiscrepancyFormatted }}
                </span>
            </div>
        </div>

        <!-- Discrepancy Warning Banner -->
        <div
            v-if="totalDiscrepancy > 0"
            class="p-2.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-xs flex items-center justify-between"
        >
            <span>
                ⚠️ <strong>Perhatian:</strong> Terdapat selisih {{ totalDiscrepancyFormatted }} item
                antara barang yang dikirim dengan yang Anda terima fisik.
            </span>
            <button
                type="button"
                class="text-xs text-amber-700 underline font-semibold hover:text-amber-900"
                @click="receiveAll"
            >
                Terima Semua Penuh
            </button>
        </div>

        <!-- Receive Form Items Table -->
        <div class="space-y-1.5">
            <div class="flex items-center justify-between">
                <h3 class="text-xs font-bold text-slate-800 uppercase tracking-wider">
                    Verifikasi Fisik Barang Diterima
                </h3>
                <span class="text-[11px] text-slate-500">
                    Sesuaikan jumlah fisik barang yang benar-benar diterima di outlet.
                </span>
            </div>

            <div
                v-if="form.items.length === 0"
                class="text-center py-8 text-slate-400 border border-slate-200 rounded-lg text-xs"
            >
                Tidak ada item transfer untuk diverifikasi.
            </div>

            <DrawerTableContainer
                v-else
                aria-label="Verifikasi fisik barang diterima"
                :active-row-context="activeRowContext"
            >
                <table class="w-full text-xs text-left min-w-[900px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                    >
                        <tr>
                            <th class="px-2.5 py-2 w-10 text-center">#</th>
                            <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Item / Bahan</th>
                            <th class="px-2.5 py-2 min-w-[90px] text-center">Satuan</th>
                            <th class="px-2.5 py-2 min-w-[110px] text-right">Qty Dikirim</th>
                            <th class="px-2.5 py-2 min-w-[150px]">
                                Qty Diterima Fisik <span class="text-danger">*</span>
                            </th>
                            <th class="px-2.5 py-2 min-w-[95px] text-right">Selisih</th>
                            <th class="px-2.5 py-2 min-w-[210px]">Alasan Selisih</th>
                        </tr>
                    </thead>
                    <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
                        <tr
                            v-for="(item, idx) in form.items"
                            :key="item.id"
                            :data-nav-row="idx"
                            class="align-top whitespace-nowrap"
                            :class="rowNavClass(idx)"
                        >
                            <td class="px-2.5 py-2.5 text-center font-semibold text-slate-400">
                                {{ idx + 1 }}
                            </td>
                            <td class="px-2.5 py-2 table-sticky-col">
                                <div
                                    class="font-semibold text-slate-800 max-w-[220px] truncate"
                                    :title="item.name"
                                >
                                    {{ item.name }}
                                </div>
                                <div v-if="item.sku" class="text-[11px] text-slate-400">
                                    SKU: {{ item.sku }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2.5 text-center text-slate-600">
                                {{ item.uom_name || '-' }}
                            </td>
                            <td class="px-2.5 py-2.5 text-right font-medium text-slate-700">
                                {{ item.qty_sent_formatted }}
                            </td>
                            <td class="px-2 py-2">
                                <NumberField
                                    :id="'qty_received_' + idx"
                                    v-model="item.qty_received"
                                    :min="0"
                                    :max="item.qty_sent"
                                    step="0.01"
                                    size="sm"
                                    :select-on-focus="true"
                                    :error="form.errors[`items.${idx}.qty_received`]"
                                />
                            </td>
                            <td class="px-2.5 py-2.5 text-right">
                                <span
                                    class="font-semibold"
                                    :class="
                                        item.qty_sent - item.qty_received > 0
                                            ? 'text-rose-600'
                                            : 'text-slate-500'
                                    "
                                >
                                    {{ formatNumber(item.qty_sent - item.qty_received) }}
                                </span>
                            </td>
                            <td class="px-2 py-2">
                                <TextField
                                    v-if="item.qty_sent - item.qty_received > 0"
                                    :id="'difference_reason_' + idx"
                                    v-model="item.difference_reason"
                                    size="sm"
                                    placeholder="Misal: Rusak di jalan, Pecah"
                                    :error="form.errors[`items.${idx}.difference_reason`]"
                                />
                                <div
                                    v-else
                                    class="h-[30px] flex items-center text-[11px] text-slate-400 italic"
                                >
                                    -
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>
        </div>

        <!-- Teleport Drawer Footer -->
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
                :disabled="form.processing || form.items.length === 0"
                @click="confirmSubmit"
            >
                Terima
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { onMounted, ref, computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useFormDirtyGuard } from '@/Composable/useFormDirtyGuard'
import { useModalStore } from '@/store/notification'
import NumberField from '@/Components/Form/NumberField.vue'
import TextField from '@/Components/Form/TextField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { useTableKeyboardNav } from '@/Composable/useTableKeyboardNav'

const props = defineProps({
    transferData: Object,
})

const emit = defineEmits(['refresh'])
const isMounted = ref(false)
const modalStore = useModalStore()

const form = useForm({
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
            subtitle: `Dikirim: ${row.qty_sent_formatted} ${row.uom_name || ''}`.trim(),
        }
    },
})

onMounted(() => {
    isMounted.value = true
    if (props.transferData?.items) {
        form.items = props.transferData.items.map(i => ({
            id: i.id,
            name: i.inventory_item?.name || i.inventoryItem?.name || 'Unknown',
            sku: i.inventory_item?.sku || i.inventoryItem?.sku || '',
            uom_name: i.inventory_item?.uom?.name || i.inventoryItem?.uom?.name || '',
            qty_sent: Number(i.qty || 0),
            qty_sent_formatted: i.qty_formatted,
            qty_received: Number(i.qty || 0), // initialize with actual numeric sent qty
            difference_reason: i.difference_reason || '',
        }))
    } else {
        form.items = []
    }
    form.defaults()
})

const totalQtySent = computed(() => {
    return form.items.reduce((acc, item) => acc + Number(item.qty_sent || 0), 0)
})

const totalQtyReceived = computed(() => {
    return form.items.reduce((acc, item) => acc + Number(item.qty_received || 0), 0)
})

const totalDiscrepancy = computed(() => {
    return form.items.reduce((acc, item) => {
        const diff = Number(item.qty_sent || 0) - Number(item.qty_received || 0)
        return acc + Math.max(0, diff)
    }, 0)
})

const totalQtySentFormatted = computed(() => formatNumber(totalQtySent.value))
const totalQtyReceivedFormatted = computed(() => formatNumber(totalQtyReceived.value))
const totalDiscrepancyFormatted = computed(() => formatNumber(totalDiscrepancy.value))

const receiveAll = () => {
    form.items.forEach(item => {
        item.qty_received = item.qty_sent
    })
}

const confirmSubmit = () => {
    if (!props.transferData?.id) return

    const hasDiscrepancy = totalDiscrepancy.value > 0
    modalStore.open({
        title: 'Konfirmasi Penerimaan Stok',
        message: hasDiscrepancy
            ? `Terdapat selisih sebanyak ${totalDiscrepancyFormatted.value} item dengan yang dikirimkan. Stok di outlet Anda hanya akan bertambah sesuai jumlah yang diterima. Lanjutkan?`
            : 'Pastikan seluruh barang fisik yang diterima di outlet sudah sesuai dengan rincian formulir.',
        confirmText: 'Ya, Konfirmasi Penerimaan',
        confirmButtonClass: 'btn btn-main',
        onConfirm: () => {
            submit()
        },
    })
}

const submit = () => {
    if (props.transferData?.id) {
        form.post(route('inventory.transfers.receive', props.transferData.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                forceClose()
                emit('refresh')
            },
        })
    }
}

const formatNumber = num => {
    return Number(num || 0).toLocaleString('id-ID', {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    })
}
</script>
