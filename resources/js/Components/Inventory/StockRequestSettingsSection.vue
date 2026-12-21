<template>
    <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
        <div class="flex items-start justify-between gap-4">
            <div class="space-y-1">
                <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                    <FontAwesomeIcon :icon="faPaperPlane" class="text-main" />
                    <span>{{ title }}</span>
                </div>
                <p class="text-[11px] text-slate-500 leading-relaxed">
                    {{ description }}
                </p>
                <p v-if="dependencyHint" class="text-[11px] text-amber-600 font-medium">
                    {{ dependencyHint }}
                </p>
            </div>
            <Switch
                :id="`${idPrefix}_allow_stock_request`"
                :model-value="allowStockRequest"
                :disabled="disabled"
                size="md"
                @update:model-value="onToggleRequest"
            />
        </div>

        <div
            v-if="allowStockRequest && !disabled"
            class="border-t border-slate-100 pt-3 flex items-start justify-between gap-4"
        >
            <div class="space-y-1">
                <div class="text-xs font-semibold text-slate-800">
                    Izinkan Penyesuaian Kuantitas saat Validasi Gudang
                </div>
                <p class="text-[11px] text-slate-500 leading-relaxed">
                    Jika diaktifkan, outlet penyedia (Gudang) dapat menyesuaikan kuantitas kirim
                    lebih kecil dari permintaan bila stok terbatas. Sistem menyimpan
                    <em>qty diminta</em> dan <em>qty dikirim</em> beserta catatan untuk jejak audit.
                    Jika nonaktif, Gudang wajib memenuhi penuh atau menolak dokumen.
                </p>
            </div>
            <Switch
                :id="`${idPrefix}_allow_partial_fulfillment`"
                :model-value="allowPartialFulfillment"
                size="md"
                @update:model-value="emit('update:allowPartialFulfillment', $event)"
            />
        </div>
    </div>
</template>

<script setup>
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPaperPlane } from '@fortawesome/free-solid-svg-icons'
import Switch from '@/Components/Form/Switch.vue'

const props = defineProps({
    idPrefix: {
        type: String,
        required: true,
    },
    title: {
        type: String,
        default: 'Izinkan Permintaan Stok Antar-Outlet (Request / Pull)',
    },
    description: {
        type: String,
        default:
            'Mengaktifkan alur 4 langkah ERP: Toko mengajukan permintaan ke Gudang → Gudang menerima notifikasi & mencetak Picking List → Gudang validasi & kirim (atau tolak) → Toko konfirmasi terima.',
    },
    dependencyHint: {
        type: String,
        default: '',
    },
    allowStockRequest: {
        type: Boolean,
        default: false,
    },
    allowPartialFulfillment: {
        type: Boolean,
        default: false,
    },
    disabled: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['update:allowStockRequest', 'update:allowPartialFulfillment'])

const onToggleRequest = value => {
    emit('update:allowStockRequest', value)
    if (!value && props.allowPartialFulfillment) {
        emit('update:allowPartialFulfillment', false)
    }
}
</script>
