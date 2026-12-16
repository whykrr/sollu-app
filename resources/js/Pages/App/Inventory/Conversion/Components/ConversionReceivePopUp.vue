<template>
    <div>
        <div v-if="isLoading" class="space-y-2 animate-pulse">
            <div class="h-14 bg-slate-200 rounded"></div>
            <div class="h-36 bg-slate-200 rounded"></div>
        </div>

        <form v-else-if="conversion" class="space-y-3" @submit.prevent="submit">
            <div
                class="grid grid-cols-2 gap-2 text-xs bg-slate-50 p-3 rounded-lg border border-slate-200"
            >
                <div>
                    <span class="text-slate-500">Nomor Dokumen</span>
                    <p class="font-bold text-slate-800">{{ conversion.conversion_number }}</p>
                </div>
                <div>
                    <span class="text-slate-500">Rute Outlet</span>
                    <p class="font-semibold text-slate-800">
                        {{ conversion.from_outlet?.name }}
                        <span v-if="conversion.is_cross_outlet">
                            → {{ conversion.to_outlet?.name }}
                        </span>
                    </p>
                </div>
            </div>

            <DrawerTableContainer aria-label="Daftar penerimaan barang konversi">
                <table class="w-full text-xs text-left min-w-[740px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                    >
                        <tr>
                            <th class="px-2.5 py-2 min-w-[200px]">Barang Tujuan</th>
                            <th class="px-2.5 py-2 min-w-[100px] text-right">Qty Target</th>
                            <th class="px-2.5 py-2 min-w-[130px]">
                                Qty Diterima <span class="text-danger">*</span>
                            </th>
                            <th class="px-2.5 py-2 min-w-[95px] text-right">Selisih</th>
                            <th class="px-2.5 py-2 min-w-[200px]">Alasan Selisih</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr
                            v-for="(item, index) in activeRows"
                            :key="item.id"
                            class="align-top hover:bg-slate-50/60"
                        >
                            <td class="px-2.5 py-2 whitespace-nowrap">
                                <div
                                    class="font-semibold text-slate-800 max-w-[210px] truncate"
                                    :title="item._name"
                                >
                                    {{ item._name }}
                                </div>
                                <div class="text-[11px] text-slate-400">
                                    {{ item._subtitle }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2.5 text-right font-semibold text-slate-700">
                                {{ item._target_qty }} {{ item._uom }}
                            </td>
                            <td class="px-2 py-2">
                                <NumberField
                                    :id="'qty_received_' + index"
                                    v-model="item.qty_received"
                                    size="sm"
                                    :min="0"
                                    :max="item._target_qty"
                                    :error="
                                        form.errors[
                                            `${isMultiLine ? 'lines' : 'items'}.${index}.qty_received`
                                        ]
                                    "
                                    required
                                />
                            </td>
                            <td class="px-2.5 py-2.5 text-right whitespace-nowrap">
                                <span
                                    v-if="diffFor(item) > 0"
                                    class="badge badge-danger text-[11px]"
                                >
                                    -{{ diffFor(item) }}
                                </span>
                                <span v-else class="badge badge-success text-[11px]">Pas</span>
                            </td>
                            <td class="px-2 py-2">
                                <TextField
                                    :id="'diff_reason_' + index"
                                    v-model="item.difference_reason"
                                    size="sm"
                                    placeholder="Isi jika ada selisih..."
                                    :disabled="diffFor(item) <= 0"
                                    :error="
                                        form.errors[
                                            `${isMultiLine ? 'lines' : 'items'}.${index}.difference_reason`
                                        ]
                                    "
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </DrawerTableContainer>
        </form>

        <Teleport to="#popUpFooter">
            <div class="flex items-center justify-between w-full gap-2">
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] cursor-pointer"
                    @click="popUpStore.close()"
                >
                    Batal
                </button>
                <button
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    :disabled="form.processing"
                    @click="submit"
                >
                    <FontAwesomeIcon
                        v-if="form.processing"
                        :icon="faSpinner"
                        class="animate-spin"
                    />
                    <span>Konfirmasi Penerimaan</span>
                </button>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faSpinner } from '@fortawesome/free-solid-svg-icons'
import NumberField from '@/Components/Form/NumberField.vue'
import TextField from '@/Components/Form/TextField.vue'
import DrawerTableContainer from '@/Components/Tables/DrawerTableContainer.vue'
import { usePopUpStore } from '@/store/popup'
import { useToastStore } from '@/store/toast'

const props = defineProps({
    conversionId: {
        type: String,
        required: true,
    },
    initialData: {
        type: Object,
        default: null,
    },
})

const emit = defineEmits(['refresh'])

const popUpStore = usePopUpStore()
const toastStore = useToastStore()

const isLoading = ref(!props.initialData)
const conversion = ref(props.initialData || null)

const form = useForm({
    items: [],
    lines: [],
})

const isMultiLine = computed(
    () =>
        Boolean(conversion.value?.conversion_type) &&
        conversion.value.conversion_type !== 'one_to_one'
)

const activeRows = computed(() => (isMultiLine.value ? form.lines : form.items))

const diffFor = item => Math.max(0, Number(item._target_qty || 0) - Number(item.qty_received || 0))

const submit = () => {
    form.transform(data =>
        isMultiLine.value ? { lines: data.lines } : { items: data.items }
    ).post(route('inventory.conversions.receive', props.conversionId), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            popUpStore.close()
            emit('refresh')
        },
        onError: () => {
            toastStore.error('Gagal mengonfirmasi penerimaan barang. Coba lagi ya.')
        },
    })
}

const hydrateLines = () => {
    if (isMultiLine.value) {
        const targetLines = (conversion.value?.lines || []).filter(l => l.role === 'target')
        form.lines = targetLines.map(l => ({
            id: l.id,
            qty_received: Number(l.qty),
            difference_reason: '',
            _name: l.inventory_item?.name || '-',
            _uom: l.inventory_item?.uom?.code || 'Pcs',
            _subtitle: `Kode: ${l.inventory_item?.sku || l.inventory_item?.product_item?.product?.code || '-'}`,
            _target_qty: Number(l.qty),
        }))
    } else {
        form.items = (conversion.value?.items || []).map(i => ({
            id: i.id,
            qty_received: Number(i.target_qty),
            difference_reason: '',
            _name: i.target_inventory_item?.name || '-',
            _uom: i.target_inventory_item?.uom?.code || 'Pcs',
            _subtitle: `Dari: ${i.source_inventory_item?.name || '-'} (${i.source_qty_formatted})`,
            _target_qty: Number(i.target_qty),
        }))
    }
}

onMounted(async () => {
    if (conversion.value) {
        hydrateLines()
        return
    }
    isLoading.value = true
    try {
        const res = await axios.get(route('inventory.conversions.show', props.conversionId))
        conversion.value = res.data?.data || null
        hydrateLines()
    } finally {
        isLoading.value = false
    }
})
</script>
