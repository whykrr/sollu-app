<template>
    <div class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col gap-2">
        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-1.5 min-w-0">
                <FontAwesomeIcon :icon="faBolt" class="text-main text-xs shrink-0" />
                <h3 class="text-xs sm:text-sm font-bold text-neutral-800 truncate">
                    Ringkasan Flash Report & Channel
                </h3>
                <span
                    class="hidden sm:inline-block text-[10px] font-medium text-neutral-500 bg-slate-100 border border-slate-200 px-2 py-0.5 rounded-full shrink-0"
                >
                    {{ periodLabel }}
                </span>
            </div>
            <CardSourceLink :href="salesReportLink" label="Laporan Penjualan" />
        </div>

        <div
            class="grid grid-cols-2 sm:grid-cols-4 gap-2"
            :class="{ 'lg:grid-cols-5': showGrossProfit }"
        >
            <div class="bg-slate-50 rounded-md border border-slate-200/80 px-2.5 py-2 min-w-0">
                <span class="text-[11px] text-neutral-500 block truncate">Omset Kotor</span>
                <span class="text-xs sm:text-sm font-semibold text-neutral-800 block truncate mt-0.5">
                    {{ formatIDR(summary?.gross_sales || 0) }}
                </span>
            </div>

            <div class="bg-slate-50 rounded-md border border-slate-200/80 px-2.5 py-2 min-w-0">
                <span class="text-[11px] text-neutral-500 block truncate">Total Diskon</span>
                <span class="text-xs sm:text-sm font-semibold text-rose-600 block truncate mt-0.5">
                    -{{ formatIDR(summary?.total_discount || 0) }}
                </span>
            </div>

            <div class="bg-slate-50 rounded-md border border-slate-200/80 px-2.5 py-2 min-w-0">
                <span class="text-[11px] text-neutral-500 block truncate">Pajak & Layanan</span>
                <span class="text-xs sm:text-sm font-semibold text-neutral-800 block truncate mt-0.5">
                    {{ formatIDR(totalTaxAndService) }}
                </span>
            </div>

            <div class="bg-slate-50 rounded-md border border-slate-200/80 px-2.5 py-2 min-w-0">
                <span class="text-[11px] text-neutral-500 block truncate">Net Omset</span>
                <span class="text-xs sm:text-sm font-bold text-main block truncate mt-0.5">
                    {{ formatIDR(summary?.net_sales || 0) }}
                </span>
            </div>

            <div
                v-if="showGrossProfit"
                class="col-span-2 sm:col-span-4 lg:col-span-1 bg-emerald-50/60 rounded-md border border-emerald-200/80 px-2.5 py-2 min-w-0"
            >
                <div class="flex items-center justify-between gap-1">
                    <span class="text-[11px] text-emerald-800 font-medium truncate">
                        Estimasi Laba Kotor
                    </span>
                    <span class="text-[10px] font-semibold text-emerald-700 shrink-0">
                        {{ summary?.gross_profit_margin ?? 0 }}%
                    </span>
                </div>
                <span class="text-xs sm:text-sm font-bold text-emerald-700 block truncate mt-0.5">
                    {{ formatIDR(summary?.gross_profit || 0) }}
                </span>
            </div>
        </div>

        <!-- Multi-Channel Mix Strip -->
        <div
            v-if="hasChannelActivity"
            class="pt-1.5 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2"
        >
            <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
                <component
                    :is="posLink ? Link : 'div'"
                    :href="posLink || undefined"
                    class="inline-flex items-center gap-1.5 px-2 py-1 rounded-md bg-slate-50 border border-slate-200 text-[11px] transition-colors"
                    :class="posLink ? 'hover:border-main/40 hover:bg-main/5 cursor-pointer' : ''"
                >
                    <span class="w-2 h-2 rounded-full bg-main shrink-0" />
                    <span class="text-neutral-600 font-medium">Kasir POS:</span>
                    <span class="font-bold text-neutral-800">
                        {{ formatIDR(channelBreakdown?.pos?.net_sales || 0) }}
                    </span>
                    <span class="text-neutral-400">
                        ({{ channelBreakdown?.pos?.count || 0 }} trx · {{ channelBreakdown?.pos?.share_pct || 0 }}%)
                    </span>
                </component>

                <component
                    :is="invoiceLink ? Link : 'div'"
                    :href="invoiceLink || undefined"
                    class="inline-flex items-center gap-1.5 px-2 py-1 rounded-md bg-slate-50 border border-slate-200 text-[11px] transition-colors"
                    :class="invoiceLink ? 'hover:border-violet-300 hover:bg-violet-50/40 cursor-pointer' : ''"
                >
                    <span class="w-2 h-2 rounded-full bg-violet-500 shrink-0" />
                    <span class="text-neutral-600 font-medium">Faktur B2B:</span>
                    <span class="font-bold text-neutral-800">
                        {{ formatIDR(channelBreakdown?.wholesale?.net_sales || 0) }}
                    </span>
                    <span class="text-neutral-400">
                        ({{ channelBreakdown?.wholesale?.count || 0 }} faktur · {{ channelBreakdown?.wholesale?.share_pct || 0 }}%)
                    </span>
                </component>

                <div
                    v-if="(channelBreakdown?.other?.count || 0) > 0"
                    class="inline-flex items-center gap-1.5 px-2 py-1 rounded-md bg-slate-50 border border-slate-200 text-[11px]"
                >
                    <span class="w-2 h-2 rounded-full bg-cyan-500 shrink-0" />
                    <span class="text-neutral-600 font-medium">Lainnya:</span>
                    <span class="font-bold text-neutral-800">
                        {{ formatIDR(channelBreakdown?.other?.net_sales || 0) }}
                    </span>
                    <span class="text-neutral-400">
                        ({{ channelBreakdown?.other?.share_pct || 0 }}%)
                    </span>
                </div>
            </div>

            <!-- Proportion bar -->
            <div class="w-full sm:w-44 h-2 rounded-full bg-slate-100 overflow-hidden flex shrink-0">
                <div
                    class="bg-main h-full transition-all duration-300"
                    :style="{ width: `${channelBreakdown?.pos?.share_pct || 0}%` }"
                />
                <div
                    class="bg-violet-500 h-full transition-all duration-300"
                    :style="{ width: `${channelBreakdown?.wholesale?.share_pct || 0}%` }"
                />
                <div
                    class="bg-cyan-500 h-full transition-all duration-300"
                    :style="{ width: `${channelBreakdown?.other?.share_pct || 0}%` }"
                />
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faBolt } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    summary: {
        type: Object,
        default: () => ({
            gross_sales: 0,
            total_discount: 0,
            total_tax: 0,
            total_service_charge: 0,
            net_sales: 0,
            can_view_cost: false,
            total_cogs: null,
            gross_profit: null,
            gross_profit_margin: null,
        }),
    },
    channelBreakdown: {
        type: Object,
        default: () => ({
            pos: { net_sales: 0, count: 0, share_pct: 0 },
            wholesale: { net_sales: 0, count: 0, share_pct: 0 },
            other: { net_sales: 0, count: 0, share_pct: 0 },
        }),
    },
    periodLabel: {
        type: String,
        default: 'Hari Ini',
    },
    salesReportLink: {
        type: String,
        default: null,
    },
    posLink: {
        type: String,
        default: null,
    },
    invoiceLink: {
        type: String,
        default: null,
    },
})

const { can } = useAuth()
const { enums } = useEnum()

const totalTaxAndService = computed(() => {
    return Number(props.summary?.total_tax || 0) + Number(props.summary?.total_service_charge || 0)
})

const showGrossProfit = computed(() => {
    if (!props.summary?.can_view_cost) return false
    const viewCostEnum = enums.value?.PermissionEnum?.INVENTORY_VIEW_COST || 'inventory.view_cost'
    return can(viewCostEnum)
})

const hasChannelActivity = computed(() => {
    const c = props.channelBreakdown || {}
    return (c.pos?.count || 0) + (c.wholesale?.count || 0) + (c.other?.count || 0) > 0
})
</script>
