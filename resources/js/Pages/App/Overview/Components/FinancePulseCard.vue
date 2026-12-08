<template>
    <div
        v-if="showCashFlow || showReceivables"
        class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col gap-2 h-full"
    >
        <div class="flex items-center justify-between gap-2">
            <div class="min-w-0">
                <h3 class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate">
                    <FontAwesomeIcon :icon="faWallet" class="text-main text-xs shrink-0" />
                    <span class="truncate">Keuangan & Piutang Operasional</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    Arus kas operasional ({{ periodLabel }}) & posisi piutang faktur B2B aktif
                </p>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 flex-1">
            <!-- Arus Kas -->
            <div
                v-if="showCashFlow"
                class="rounded-md border border-slate-200 bg-slate-50/70 p-2.5 flex flex-col justify-between gap-2"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-semibold text-neutral-700 inline-flex items-center gap-1.5">
                        <FontAwesomeIcon :icon="faMoneyBillTransfer" class="text-emerald-600 text-xs" />
                        Kas & Arus Kas
                    </span>
                    <CardSourceLink :href="cashFlowLink" label="Buku Kas" />
                </div>

                <div>
                    <span class="text-[11px] text-neutral-500 block">Saldo Arus Kas Bersih</span>
                    <span
                        class="text-sm sm:text-base font-bold block truncate"
                        :class="
                            (cashFlow.net_cash_flow || 0) >= 0 ? 'text-emerald-700' : 'text-rose-600'
                        "
                    >
                        {{ formatIDR(cashFlow.net_cash_flow || 0) }}
                    </span>
                </div>

                <div class="grid grid-cols-2 gap-1.5 pt-1.5 border-t border-slate-200/80 text-[11px]">
                    <div class="min-w-0">
                        <span class="text-neutral-500 block truncate">Kas Masuk</span>
                        <span class="font-semibold text-emerald-700 block truncate">
                            +{{ formatIDR(cashFlow.total_cash_in || 0) }}
                        </span>
                    </div>
                    <div class="min-w-0 text-right">
                        <span class="text-neutral-500 block truncate">Kas Keluar</span>
                        <span class="font-semibold text-rose-600 block truncate">
                            -{{ formatIDR(cashFlow.total_cash_out || 0) }}
                        </span>
                    </div>
                </div>
            </div>

            <!-- Piutang Faktur B2B -->
            <div
                v-if="showReceivables"
                class="rounded-md border border-slate-200 bg-slate-50/70 p-2.5 flex flex-col justify-between gap-2"
                :class="{ 'sm:col-span-2': !showCashFlow }"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-semibold text-neutral-700 inline-flex items-center gap-1.5">
                        <FontAwesomeIcon :icon="faFileInvoiceDollar" class="text-violet-600 text-xs" />
                        Piutang Faktur B2B
                    </span>
                    <CardSourceLink :href="invoiceLink" label="Faktur" />
                </div>

                <div>
                    <div class="flex items-center justify-between gap-1">
                        <span class="text-[11px] text-neutral-500 truncate">Total Belum Lunas</span>
                        <span class="text-[10px] font-medium text-neutral-500 shrink-0">
                            {{ receivables.unpaid_count || 0 }} faktur
                        </span>
                    </div>
                    <span class="text-sm sm:text-base font-bold text-neutral-800 block truncate">
                        {{ formatIDR(receivables.unpaid_amount || 0) }}
                    </span>
                </div>

                <div class="flex items-center justify-between gap-2 pt-1.5 border-t border-slate-200/80 text-[11px]">
                    <div class="min-w-0">
                        <span class="text-neutral-500 block truncate">Jatuh Tempo (Overdue)</span>
                        <span
                            class="font-bold block truncate"
                            :class="
                                (receivables.overdue_amount || 0) > 0
                                    ? 'text-rose-600'
                                    : 'text-emerald-600'
                            "
                        >
                            {{ formatIDR(receivables.overdue_amount || 0) }}
                        </span>
                    </div>
                    <Link
                        v-if="overdueInvoiceLink && (receivables.overdue_count || 0) > 0"
                        :href="overdueInvoiceLink"
                        class="px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200 text-[10px] font-semibold hover:bg-rose-100 shrink-0 whitespace-nowrap"
                    >
                        {{ receivables.overdue_count }} Terlambat →
                    </Link>
                    <span v-else class="text-[10px] text-emerald-600 font-medium shrink-0">
                        Terkendali
                    </span>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faWallet,
    faMoneyBillTransfer,
    faFileInvoiceDollar,
} from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    financePulse: {
        type: Object,
        default: () => ({
            cash_flow: { enabled: false, total_cash_in: 0, total_cash_out: 0, net_cash_flow: 0, pending_count: 0 },
            receivables: { enabled: false, unpaid_amount: 0, unpaid_count: 0, overdue_amount: 0, overdue_count: 0, pending_approval_count: 0 },
        }),
    },
    periodLabel: {
        type: String,
        default: 'Hari Ini',
    },
    cashFlowLink: {
        type: String,
        default: null,
    },
    invoiceLink: {
        type: String,
        default: null,
    },
    overdueInvoiceLink: {
        type: String,
        default: null,
    },
})

const cashFlow = computed(() => props.financePulse?.cash_flow || {})
const receivables = computed(() => props.financePulse?.receivables || {})

const showCashFlow = computed(() => Boolean(cashFlow.value?.enabled))
const showReceivables = computed(() => Boolean(receivables.value?.enabled))
</script>
