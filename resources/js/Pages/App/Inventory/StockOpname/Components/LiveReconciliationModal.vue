<template>
    <Modal
        :show="show"
        :title="title"
        size="max-w-3xl"
        :show-close="true"
        :close-on-backdrop="true"
        @close="emit('close')"
    >
        <div v-if="isLoading" class="py-10 text-center text-xs text-slate-500">
            <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-main text-base mb-2" />
            <div>Memeriksa mutasi stok berjalan &amp; menyiapkan pratinjau rekonsiliasi...</div>
        </div>

        <div v-else-if="preview" class="space-y-3 text-xs">
            <!-- Uncounted blocking alert -->
            <div
                v-if="preview.uncounted_items > 0"
                class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2.5 text-rose-800 space-y-1"
            >
                <div class="font-bold flex items-center gap-1.5">
                    <FontAwesomeIcon :icon="faTriangleExclamation" />
                    <span>Masih ada {{ preview.uncounted_items }} barang belum dihitung</span>
                </div>
                <p class="text-[11px] text-rose-700">
                    Lengkapi hasil hitung fisik atau hapus barang yang tidak termasuk sesi ini
                    sebelum finalisasi.
                </p>
            </div>

            <!-- Summary Grid -->
            <div
                class="grid grid-cols-2 sm:grid-cols-5 gap-2 p-3 bg-slate-50 border border-slate-200 rounded-lg"
            >
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Terhitung</div>
                    <div class="font-bold text-slate-800 text-sm mt-0.5 tabular-nums">
                        {{ preview.counted_items }} / {{ preview.total_items }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Cocok</div>
                    <div class="font-bold text-slate-700 text-sm mt-0.5 tabular-nums">
                        {{ preview.matched_items }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Berselisih</div>
                    <div class="font-bold text-slate-800 text-sm mt-0.5 tabular-nums">
                        {{ preview.variance_items }}
                    </div>
                </div>
                <div class="text-center">
                    <div class="text-slate-500 text-[11px]">Surplus / Defisit</div>
                    <div class="font-bold text-sm mt-0.5 tabular-nums">
                        <span class="text-emerald-600">+{{ formatQty(preview.total_surplus) }}</span>
                        <span class="text-slate-300 mx-1">/</span>
                        <span class="text-danger">-{{ formatQty(preview.total_shortage) }}</span>
                    </div>
                </div>
                <div v-if="preview.can_view_hpp" class="text-center col-span-2 sm:col-span-1">
                    <div class="text-slate-500 text-[11px]">Dampak Nilai</div>
                    <div
                        class="font-bold text-sm mt-0.5 tabular-nums"
                        :class="
                            Number(preview.net_financial_impact ?? 0) > 0
                                ? 'text-emerald-600'
                                : Number(preview.net_financial_impact ?? 0) < 0
                                  ? 'text-danger'
                                  : 'text-slate-600'
                        "
                    >
                        {{ formatIDR(preview.net_financial_impact ?? 0) }}
                    </div>
                </div>
            </div>

            <!-- Zero-cost surplus warning (informational) -->
            <div
                v-if="preview.can_view_hpp && preview.zero_cost_surplus_count > 0"
                class="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-sky-900 text-[11px] flex items-start gap-2"
            >
                <FontAwesomeIcon :icon="faCircleInfo" class="mt-0.5 shrink-0 text-sky-600" />
                <span>
                    Terdapat <strong>{{ preview.zero_cost_surplus_count }}</strong> barang surplus
                    yang belum memiliki HPP (Rp 0). Valuasi surplus akan tercatat Rp 0 dan tetap
                    dapat dilanjutkan.
                </span>
            </div>

            <!-- Reserved stock warning -->
            <div
                v-if="preview.reservation_warning_count > 0"
                class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-amber-900 space-y-1.5"
            >
                <div class="font-bold flex items-center gap-1.5">
                    <FontAwesomeIcon :icon="faTriangleExclamation" class="text-amber-600" />
                    <span>
                        Peringatan Reservasi Stok ({{ preview.reservation_warning_count }} barang)
                    </span>
                </div>
                <p class="text-[11px] text-amber-800">
                    Stok akhir setelah opname lebih kecil dari stok yang sedang direservasi oleh
                    Transfer/Konversi pending. Opname tetap bisa dilanjutkan, namun harap tindak
                    lanjuti dokumen reservasi terkait.
                </p>
                <ul class="space-y-0.5 text-[11px] text-amber-900 list-disc pl-4">
                    <li v-for="w in preview.reservation_warnings.slice(0, 5)" :key="w.inventory_item_id">
                        <strong>{{ w.name }}</strong>: proyeksi akhir
                        {{ formatQty(w.projected_final_stock) }} {{ w.uom }}, tereservasi
                        {{ formatQty(w.reserved_stock) }} {{ w.uom }}
                    </li>
                </ul>
            </div>

            <!-- Live Movement Drift Table -->
            <div v-if="preview.drifted_count > 0" class="space-y-1.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="font-bold text-slate-800 flex items-center gap-1.5">
                        <FontAwesomeIcon :icon="faArrowsRotate" class="text-amber-600" />
                        <span>
                            Mutasi Berjalan Terdeteksi ({{ preview.drifted_count }} barang)
                        </span>
                    </div>
                    <span v-if="preview.late_sync_count > 0" class="badge badge-info text-[10px]">
                        {{ preview.late_sync_count }} item terdampak POS offline terlambat
                    </span>
                </div>
                <p class="text-[11px] text-slate-500">
                    Sistem otomatis memisahkan mutasi <strong>pasca-hitung</strong> dan
                    <strong>POS offline terlambat (pra-hitung)</strong> agar tidak terjadi
                    pemotongan ganda.
                </p>

                <div class="max-h-60 overflow-auto border border-slate-200 rounded-lg">
                    <table class="w-full text-[11px] text-left border-collapse min-w-[660px]">
                        <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold sticky top-0">
                            <tr>
                                <th class="px-2.5 py-2">Barang</th>
                                <th class="px-2 py-2 text-right">Saat Hitung</th>
                                <th class="px-2 py-2 text-right">Fisik</th>
                                <th class="px-2 py-2">Rincian Mutasi</th>
                                <th class="px-2 py-2 text-right">Sistem Kini</th>
                                <th class="px-2 py-2 text-right">Selisih Bersih</th>
                                <th class="px-2 py-2 text-right">Proyeksi Akhir</th>
                                <th v-if="allowRecount" class="px-2 py-2 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr v-for="item in preview.drifted_items" :key="item.inventory_item_id">
                                <td class="px-2.5 py-2">
                                    <div class="font-semibold text-slate-800 max-w-[160px] truncate">
                                        {{ item.name }}
                                    </div>
                                    <div class="text-[10px] text-slate-400">
                                        {{ item.sku || '-' }}
                                    </div>
                                </td>
                                <td class="px-2 py-2 text-right tabular-nums">
                                    {{ formatQty(item.system_qty_at_count) }}
                                </td>
                                <td class="px-2 py-2 text-right font-semibold tabular-nums">
                                    {{ formatQty(item.actual_qty) }}
                                </td>
                                <td class="px-2 py-2 space-y-0.5">
                                    <div
                                        v-for="(mv, i) in item.movements_breakdown"
                                        :key="i"
                                        class="flex items-center gap-1"
                                    >
                                        <span
                                            class="px-1.5 py-0.5 rounded text-[10px] font-medium"
                                            :class="
                                                mv.is_late_pre
                                                    ? 'bg-sky-100 text-sky-800'
                                                    : 'bg-amber-100 text-amber-800'
                                            "
                                        >
                                            {{ mv.is_late_pre ? 'Pra-Hitung (POS)' : 'Pasca-Hitung' }}
                                        </span>
                                        <span class="text-slate-600 tabular-nums">
                                            {{ mv.label }}:
                                            {{ mv.qty > 0 ? `+${formatQty(mv.qty)}` : formatQty(mv.qty) }}
                                        </span>
                                    </div>
                                    <div
                                        v-if="item.movements_breakdown.length === 0"
                                        class="text-slate-400"
                                    >
                                        {{ formatDifference(item.concurrent_movement_delta) }}
                                    </div>
                                </td>
                                <td class="px-2 py-2 text-right tabular-nums">
                                    {{ formatQty(item.live_system_qty) }}
                                </td>
                                <td
                                    class="px-2 py-2 text-right font-bold tabular-nums"
                                    :class="differenceColor(item.effective_diff)"
                                >
                                    {{ formatDifference(item.effective_diff) }}
                                </td>
                                <td class="px-2 py-2 text-right font-bold text-slate-800 tabular-nums">
                                    {{ formatQty(item.projected_final_stock) }}
                                </td>
                                <td v-if="allowRecount" class="px-2 py-2 text-center">
                                    <button
                                        type="button"
                                        class="btn btn-outline-secondary btn-sm !h-[26px] !px-2 text-[10px] cursor-pointer"
                                        @click="emit('recount', item)"
                                    >
                                        Hitung Ulang
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div
                v-else-if="preview.can_finalize"
                class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-emerald-800 text-[11px] flex items-center gap-2"
            >
                <FontAwesomeIcon :icon="faCircleCheck" class="text-emerald-600 shrink-0" />
                <span>
                    Tidak ada mutasi stok berjalan sejak barang dihitung. Saldo siap disesuaikan
                    secara eksak.
                </span>
            </div>
        </div>

        <template #footer>
            <div class="flex items-center justify-end gap-2 w-full">
                <button
                    type="button"
                    class="btn btn-flat cursor-pointer"
                    :disabled="submitting"
                    @click="emit('close')"
                >
                    Kembali
                </button>
                <button
                    type="button"
                    class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                    :disabled="isLoading || submitting || !preview?.can_finalize"
                    @click="emit('confirm')"
                >
                    <FontAwesomeIcon v-if="submitting" :icon="faSpinner" class="animate-spin" />
                    <span>{{ confirmLabel }}</span>
                </button>
            </div>
        </template>
    </Modal>
</template>

<script setup>
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faSpinner,
    faTriangleExclamation,
    faCircleInfo,
    faCircleCheck,
    faArrowsRotate,
} from '@fortawesome/free-solid-svg-icons'
import Modal from '@/Components/Notifications/Modal.vue'
import { useStockOpname } from '@/Composable/useStockOpname'
import { formatIDR } from '@/Composable/currency-format'

defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: 'Pratinjau Rekonsiliasi Live Opname' },
    preview: { type: Object, default: null },
    isLoading: { type: Boolean, default: false },
    submitting: { type: Boolean, default: false },
    allowRecount: { type: Boolean, default: false },
    confirmLabel: { type: String, default: 'Konfirmasi & Posting' },
})

const emit = defineEmits(['close', 'confirm', 'recount'])

const { formatQty, formatDifference, differenceColor } = useStockOpname()
</script>
