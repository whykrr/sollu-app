<template>
    <div class="space-y-2.5">
        <!-- Loading Skeleton -->
        <div
            v-if="loading"
            class="border border-neutral-200 rounded-xl bg-white p-3 space-y-2.5 animate-pulse"
        >
            <div v-for="n in 4" :key="n" class="flex items-center justify-between gap-3 py-1">
                <div class="space-y-1.5 flex-1">
                    <div class="h-3.5 bg-neutral-200 rounded w-1/3"></div>
                    <div class="h-3 bg-neutral-200 rounded w-1/2"></div>
                </div>
                <div class="h-4 bg-neutral-200 rounded w-16"></div>
            </div>
        </div>

        <template v-else-if="rows.length > 0">
            <!-- Desktop Table -->
            <div class="hidden sm:block border border-neutral-200 rounded-xl bg-white overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="table min-w-full text-xs">
                        <thead>
                            <tr class="text-neutral-700 bg-slate-100/80 border-b border-neutral-200">
                                <th class="py-2 px-3 text-left font-semibold whitespace-nowrap">
                                    Waktu
                                </th>
                                <th class="py-2 px-3 text-left font-semibold whitespace-nowrap">
                                    Jenis
                                </th>
                                <th class="py-2 px-3 text-left font-semibold whitespace-nowrap">
                                    Sumber Dokumen
                                </th>
                                <th class="py-2 px-3 text-right font-semibold whitespace-nowrap">
                                    Perubahan
                                </th>
                                <th class="py-2 px-3 text-right font-semibold whitespace-nowrap">
                                    Stok Akhir
                                </th>
                                <th
                                    v-if="canViewCost"
                                    class="py-2 px-3 text-right font-semibold whitespace-nowrap"
                                >
                                    Biaya / HPP
                                </th>
                                <th class="py-2 px-3 text-left font-semibold whitespace-nowrap">
                                    User
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100">
                            <tr
                                v-for="row in rows"
                                :key="row.id"
                                class="hover:bg-slate-50/70 transition-colors"
                            >
                                <td class="py-2 px-3 font-mono text-neutral-600 whitespace-nowrap">
                                    <div>{{ formatDateTimeSimple(row.effective_at || row.created_at) }}</div>
                                    <div
                                        v-if="row.is_backdated"
                                        class="text-[10px] text-neutral-400 font-sans"
                                        :title="`Dicatat pada ${formatDateTimeSimple(row.created_at)}`"
                                    >
                                        Dicatat: {{ formatDateTimeSimple(row.created_at) }}
                                    </div>
                                </td>
                                <td class="py-2 px-3 whitespace-nowrap">
                                    <span
                                        class="badge text-[11px]"
                                        :class="
                                            getColor('InventoryMovementType', row.movement_type) ||
                                            'badge-gray'
                                        "
                                    >
                                        {{ getLabel('InventoryMovementType', row.movement_type) }}
                                    </span>
                                </td>
                                <td class="py-2 px-3">
                                    <Link
                                        v-if="row.source_document?.url"
                                        :href="row.source_document.url"
                                        class="inline-flex items-center gap-1 font-mono text-[11px] font-semibold text-main hover:underline whitespace-nowrap"
                                        :title="`Buka ${row.source_document.type_label}`"
                                        @click="handleDocumentClick"
                                    >
                                        <span>{{
                                            row.source_document.label ||
                                            row.source_document.type_label
                                        }}</span>
                                        <FontAwesomeIcon
                                            :icon="faArrowUpRightFromSquare"
                                            class="text-[9px] opacity-75"
                                        />
                                    </Link>
                                    <span
                                        v-else-if="row.source_document?.label"
                                        class="font-mono text-[11px] text-neutral-700 whitespace-nowrap"
                                        :title="row.source_document.type_label"
                                    >
                                        {{ row.source_document.label }}
                                    </span>
                                    <span
                                        v-else-if="row.source_document?.type_label"
                                        class="text-[11px] text-neutral-500 whitespace-nowrap"
                                    >
                                        {{ row.source_document.type_label }}
                                    </span>
                                    <span v-else class="text-neutral-400">-</span>
                                </td>
                                <td class="py-2 px-3 text-right whitespace-nowrap">
                                    <span
                                        class="font-semibold"
                                        :class="row.qty_change > 0 ? 'text-success' : 'text-danger'"
                                    >
                                        {{ row.qty_change > 0 ? '+' : ''
                                        }}{{ row.qty_change_formatted }}
                                    </span>
                                </td>
                                <td
                                    class="py-2 px-3 text-right font-medium text-neutral-800 whitespace-nowrap"
                                >
                                    {{ row.stock_after_formatted }}
                                    <span v-if="uom" class="text-[11px] text-neutral-400 font-normal">
                                        {{ uom }}
                                    </span>
                                </td>
                                <td
                                    v-if="canViewCost"
                                    class="py-2 px-3 text-right font-medium text-neutral-700 whitespace-nowrap"
                                >
                                    {{
                                        Number(row.unit_cost || 0) > 0
                                            ? formatCurrency(row.unit_cost)
                                            : '-'
                                    }}
                                </td>
                                <td class="py-2 px-3 text-neutral-600 whitespace-nowrap">
                                    {{ row.creator?.name || '-' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Mobile Compact Card List -->
            <div class="block sm:hidden border border-neutral-200 rounded-xl bg-white divide-y divide-neutral-100">
                <div v-for="row in rows" :key="row.id" class="p-2.5 space-y-1.5">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0 flex flex-wrap items-center gap-1.5">
                            <span
                                class="badge text-[10px] py-0 px-1.5"
                                :class="
                                    getColor('InventoryMovementType', row.movement_type) ||
                                    'badge-gray'
                                "
                            >
                                {{ getLabel('InventoryMovementType', row.movement_type) }}
                            </span>
                            <span class="text-[11px] font-mono text-neutral-500">
                                {{ formatDateTimeSimple(row.effective_at || row.created_at) }}
                            </span>
                            <span
                                v-if="row.is_backdated"
                                class="text-[10px] text-neutral-400"
                            >
                                (Dicatat: {{ formatDateTimeSimple(row.created_at) }})
                            </span>
                        </div>
                        <div class="text-right shrink-0">
                            <div
                                class="text-xs font-bold leading-tight"
                                :class="row.qty_change > 0 ? 'text-success' : 'text-danger'"
                            >
                                {{ row.qty_change > 0 ? '+' : '' }}{{ row.qty_change_formatted }}
                                {{ uom }}
                            </div>
                            <div class="text-[10px] text-neutral-500">
                                Akhir: {{ row.stock_after_formatted }}
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-1.5 text-[11px]">
                        <div class="min-w-0">
                            <Link
                                v-if="row.source_document?.url"
                                :href="row.source_document.url"
                                class="inline-flex items-center gap-1 font-mono font-semibold text-main bg-main/10 px-1.5 py-0.5 rounded hover:bg-main/15"
                                @click="handleDocumentClick"
                            >
                                <span>{{
                                    row.source_document.label || row.source_document.type_label
                                }}</span>
                                <FontAwesomeIcon
                                    :icon="faArrowUpRightFromSquare"
                                    class="text-[9px]"
                                />
                            </Link>
                            <span
                                v-else-if="row.source_document?.label"
                                class="font-mono text-neutral-700 bg-neutral-100 px-1.5 py-0.5 rounded"
                            >
                                {{ row.source_document.label }}
                            </span>
                            <span v-else-if="row.description" class="text-neutral-500 truncate">
                                {{ row.description }}
                            </span>
                        </div>

                        <div class="flex items-center gap-2 text-neutral-500 shrink-0">
                            <span v-if="canViewCost && Number(row.unit_cost || 0) > 0">
                                {{ formatCurrency(row.unit_cost) }}
                            </span>
                            <span v-if="row.creator?.name" class="truncate max-w-[100px]">
                                {{ row.creator.name }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Compact Pagination Bar -->
            <div
                v-if="movements.last_page > 1"
                class="flex items-center justify-between gap-2 pt-1 text-xs text-neutral-500"
            >
                <span class="text-[11px]">
                    <span class="font-semibold text-neutral-700">
                        {{ movements.from || 0 }}-{{ movements.to || 0 }}
                    </span>
                    dari
                    <span class="font-semibold text-neutral-700">{{ movements.total || 0 }}</span>
                </span>

                <div class="flex items-center gap-1">
                    <button
                        type="button"
                        class="inline-flex items-center justify-center w-7 h-7 rounded-lg border border-neutral-200 bg-white text-neutral-600 hover:bg-neutral-50 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
                        :disabled="movements.current_page <= 1"
                        aria-label="Halaman sebelumnya"
                        @click="$emit('page-change', movements.current_page - 1)"
                    >
                        <FontAwesomeIcon :icon="faChevronLeft" class="text-[10px]" />
                    </button>
                    <span class="px-2 text-[11px] font-medium text-neutral-700">
                        {{ movements.current_page }} / {{ movements.last_page }}
                    </span>
                    <button
                        type="button"
                        class="inline-flex items-center justify-center w-7 h-7 rounded-lg border border-neutral-200 bg-white text-neutral-600 hover:bg-neutral-50 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
                        :disabled="movements.current_page >= movements.last_page"
                        aria-label="Halaman berikutnya"
                        @click="$emit('page-change', movements.current_page + 1)"
                    >
                        <FontAwesomeIcon :icon="faChevronRight" class="text-[10px]" />
                    </button>
                </div>
            </div>
        </template>

        <div
            v-else
            class="text-center text-neutral-400 py-6 text-xs sm:text-sm border border-dashed border-neutral-200 rounded-xl bg-neutral-50/40"
        >
            Tidak ada riwayat pergerakan stok pada cabang ini.
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faArrowUpRightFromSquare,
    faChevronLeft,
    faChevronRight,
} from '@fortawesome/free-solid-svg-icons'
import { formatDateTimeSimple } from '@/Composable/date'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'

const props = defineProps({
    movements: {
        type: Object,
        default: () => ({ data: [], current_page: 1, last_page: 1, total: 0 }),
    },
    loading: {
        type: Boolean,
        default: false,
    },
    canViewCost: {
        type: Boolean,
        default: false,
    },
    uom: {
        type: String,
        default: '',
    },
})

defineEmits(['page-change'])

const { getLabel, getColor } = useEnum()
const popUpStore = usePopUpStore()

const rows = computed(() => props.movements?.data || [])

const formatCurrency = value => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(value || 0)
}

const handleDocumentClick = event => {
    if (!event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
        popUpStore.close()
    }
}
</script>
