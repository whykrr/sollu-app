<template>
    <div class="flex flex-col gap-2">
        <!-- Info Bar Periode & Mode -->
        <div
            class="bg-white border border-slate-200 rounded-xl px-3 py-2 flex flex-wrap items-center justify-between gap-2 text-xs text-neutral-600"
        >
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <span>
                    Periode Aktif:
                    <strong class="text-neutral-900">
                        {{ periodInfo.current_start || '-' }} s/d
                        {{ periodInfo.current_end || '-' }}
                    </strong>
                </span>
                <span>
                    Pembanding:
                    <strong class="text-neutral-700">
                        {{ periodInfo.previous_start || '-' }} s/d
                        {{ periodInfo.previous_end || '-' }}
                    </strong>
                </span>
            </div>
            <span
                class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-medium border"
                :class="
                    includeCashFlow
                        ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                        : 'bg-amber-50 text-amber-700 border-amber-200'
                "
            >
                {{
                    includeCashFlow
                        ? 'Lengkap: Penjualan + HPP + Susut + Arus Kas'
                        : 'Gross Mode: Penjualan + HPP + Susut (Tanpa Arus Kas)'
                }}
            </span>
        </div>

        <!-- Hierarchical Multi-Step P&L Statement -->
        <div
            class="bg-white border border-slate-200 rounded-xl overflow-x-auto floating-scroll"
            role="table"
            aria-label="Laporan Laba Rugi Multi-Step"
        >
            <div class="min-w-[720px]">
                <!-- Sticky Column Header -->
                <div
                    class="grid grid-cols-12 gap-2 px-3 py-2.5 bg-slate-100 border-b border-slate-200 text-xs font-semibold text-neutral-700 sticky top-0 z-10"
                    role="row"
                >
                    <div class="col-span-5">Pos Akun / Keterangan</div>
                    <div class="col-span-2 text-right">Periode Ini</div>
                    <div class="col-span-1 text-right">% Pend.</div>
                    <div class="col-span-2 text-right">Periode Lalu</div>
                    <div class="col-span-2 text-right">Perubahan</div>
                </div>

                <!-- Sections -->
                <div
                    v-for="section in statement"
                    :key="section.id"
                    class="divide-y divide-slate-100"
                >
                    <div
                        class="px-3 py-2 bg-slate-50 border-y border-slate-200/80 text-[11px] font-bold uppercase tracking-wider text-neutral-600"
                    >
                        {{ section.title }}
                    </div>

                    <div
                        v-for="row in section.rows"
                        :key="row.code"
                        class="grid grid-cols-12 gap-2 px-3 py-2 text-xs items-center transition-colors hover:bg-slate-50/70"
                        :class="rowContainerClass(row)"
                        role="row"
                    >
                        <div
                            class="col-span-5 flex items-center gap-1.5 min-w-0"
                            :class="row.indent > 0 ? 'pl-4' : ''"
                        >
                            <span
                                v-if="row.row_type === 'deduction'"
                                class="text-danger font-semibold shrink-0"
                            >
                                (-)
                            </span>
                            <span
                                v-else-if="row.row_type === 'addition'"
                                class="text-emerald-600 font-semibold shrink-0"
                            >
                                (+)
                            </span>
                            <span class="truncate" :title="row.label">{{ row.label }}</span>
                        </div>

                        <div
                            class="col-span-2 text-right tabular-nums whitespace-nowrap"
                            :class="amountClass(row, row.current)"
                        >
                            {{ formatLineAmount(row.current, row.row_type) }}
                        </div>

                        <div
                            class="col-span-1 text-right tabular-nums text-neutral-500 whitespace-nowrap"
                        >
                            {{ formatNumber(row.common_size_pct || 0, { maxDecimals: 1 }) }}%
                        </div>

                        <div
                            class="col-span-2 text-right tabular-nums text-neutral-600 whitespace-nowrap"
                        >
                            {{ formatLineAmount(row.previous, row.row_type) }}
                        </div>

                        <div
                            class="col-span-2 text-right tabular-nums whitespace-nowrap"
                            :class="varianceClass(row)"
                        >
                            <span>{{ formatVarianceAmount(row.variance_amount) }}</span>
                            <span
                                v-if="row.variance_pct !== null && row.variance_pct !== undefined"
                                class="ml-1 text-[11px] opacity-85"
                            >
                                ({{ row.variance_pct >= 0 ? '+' : ''
                                }}{{ formatNumber(row.variance_pct, { maxDecimals: 1 }) }}%)
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Accounting Standard Note -->
        <div
            class="bg-slate-50 border border-slate-200 rounded-xl px-3 py-2 text-[11px] text-neutral-600 leading-relaxed"
        >
            <strong>Catatan Akuntansi (Standar PSAK/ERP):</strong>
            Penjualan Bersih mengecualikan Pajak/PPN yang dipungut (ditampilkan terpisah pada seksi
            Catatan Informatif).
            <span v-if="includeCashFlow">
                Transaksi Kas Masuk berkategori <em>Tambahan Modal / Kas Awal (CAPITAL)</em>
                otomatis dikecualikan karena merupakan pos Ekuitas, dan hanya Arus Kas berstatus
                <em>Tercatat (Posted)</em> yang diperhitungkan.
            </span>
        </div>
    </div>
</template>

<script setup>
import { formatIDR } from '@/Composable/currency-format'
import { formatNumber } from '@/Composable/useNumberFormat'

defineProps({
    statement: {
        type: Array,
        default: () => [],
    },
    periodInfo: {
        type: Object,
        default: () => ({}),
    },
    includeCashFlow: {
        type: Boolean,
        default: true,
    },
})

const formatLineAmount = (amount, rowType) => {
    const num = Number(amount || 0)
    if (rowType === 'deduction' && num > 0) {
        return `-${formatIDR(num)}`
    }
    if (num < 0) {
        return `(${formatIDR(Math.abs(num))})`
    }
    return formatIDR(num)
}

const formatVarianceAmount = amount => {
    const num = Number(amount || 0)
    if (num === 0) return formatIDR(0)
    return `${num > 0 ? '+' : '-'}${formatIDR(Math.abs(num))}`
}

const rowContainerClass = row => {
    if (row.row_type === 'total') {
        if (row.code === 'net_profit') {
            return Number(row.current || 0) >= 0
                ? 'bg-emerald-50/70 font-bold text-emerald-900 border-t border-emerald-200'
                : 'bg-rose-50/70 font-bold text-rose-900 border-t border-rose-200'
        }
        return 'bg-slate-50 font-bold text-neutral-900 border-t border-slate-200'
    }
    if (row.row_type === 'subtotal') {
        return 'bg-slate-50/60 font-semibold text-neutral-900 border-t border-slate-200/70'
    }
    if (row.row_type === 'memo') {
        return 'bg-amber-50/50 text-amber-900'
    }
    return 'text-neutral-700'
}

const amountClass = (row, value) => {
    const num = Number(value || 0)
    if (row.row_type === 'deduction' && num > 0) {
        return 'text-danger font-medium'
    }
    if (row.code === 'net_profit') {
        return num >= 0 ? 'text-emerald-700 font-bold' : 'text-danger font-bold'
    }
    if (row.row_type === 'total' || row.row_type === 'subtotal') {
        return 'font-bold text-neutral-900'
    }
    return 'text-neutral-800'
}

const varianceClass = row => {
    const diff = Number(row.variance_amount || 0)
    if (diff === 0) return 'text-neutral-400'

    const isCostRow =
        row.row_type === 'deduction' ||
        row.code === 'total_cogs' ||
        row.code === 'landed_cost_variance' ||
        row.code === 'total_operating_expenses' ||
        row.code === 'waste_cost' ||
        row.code === 'internal_consumption_cost' ||
        row.code === 'sales_return_scrap_cost' ||
        row.code === 'transit_loss_cost' ||
        row.code === 'opname_deficit_cost' ||
        String(row.code || '').startsWith('opex_cat_')

    if (row.row_type === 'memo') {
        return 'text-neutral-500'
    }

    const isFavorable = isCostRow ? diff < 0 : diff > 0
    return isFavorable ? 'text-emerald-700 font-medium' : 'text-danger font-medium'
}
</script>
