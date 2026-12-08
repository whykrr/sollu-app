<template>
    <div class="bg-white rounded-lg border border-slate-200 p-2.5 sm:p-3 flex flex-col gap-2 h-full">
        <div class="flex items-center justify-between gap-2">
            <div class="min-w-0">
                <h3 class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate">
                    <FontAwesomeIcon :icon="faBell" class="text-amber-500 text-xs shrink-0" />
                    <span class="truncate">
                        {{ hasActionModules ? 'Pusat Tindakan & Shift Aktif' : 'Shift Kasir Aktif' }}
                    </span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    {{
                        hasActionModules
                            ? 'Antrean persetujuan lintas modul & kasir yang sedang bertugas'
                            : 'Pemantauan kasir yang sedang bertugas'
                    }}
                </p>
            </div>
            <span
                v-if="hasActionModules"
                class="text-[10px] font-bold px-2 py-0.5 rounded-full shrink-0"
                :class="
                    actionItems.length > 0
                        ? 'bg-amber-50 text-amber-700 border border-amber-200'
                        : 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                "
            >
                {{ actionItems.length > 0 ? `${totalPending} Perlu Aksi` : 'Semua Aman' }}
            </span>
        </div>

        <!-- Prioritized Action Queue -->
        <template v-if="hasActionModules">
            <div
                v-if="actionItems.length > 0"
                class="flex flex-wrap gap-1.5"
            >
                <component
                    :is="item.href ? Link : 'div'"
                    v-for="item in actionItems"
                    :key="item.key"
                    :href="item.href || undefined"
                    class="inline-flex items-center gap-1.5 px-2 py-1 rounded-md border text-[11px] font-medium transition-colors"
                    :class="[
                        item.toneClass,
                        item.href ? 'hover:opacity-90 cursor-pointer' : '',
                    ]"
                >
                    <FontAwesomeIcon :icon="item.icon" class="text-[10px] shrink-0" />
                    <span class="truncate">{{ item.label }}</span>
                    <span class="font-bold px-1.5 py-0.2 rounded-full bg-white/80 text-[10px]">
                        {{ item.count }}
                    </span>
                </component>
            </div>
            <div
                v-else
                class="rounded-md bg-emerald-50/50 border border-emerald-200/70 px-2.5 py-2 text-xs text-emerald-700 flex items-center gap-2"
            >
                <FontAwesomeIcon :icon="faCircleCheck" class="text-emerald-600 shrink-0" />
                <span>Tidak ada dokumen tertunda atau peringatan mendesak saat ini.</span>
            </div>
        </template>

        <!-- Live Open Cashier Shifts -->
        <div
            v-if="activeShifts?.enabled"
            class="flex flex-col gap-1.5"
            :class="{ 'mt-auto pt-2 border-t border-slate-100': hasActionModules }"
        >
            <div class="flex items-center justify-between gap-2">
                <div class="flex items-center gap-1.5 min-w-0">
                    <span
                        class="w-2 h-2 rounded-full shrink-0"
                        :class="(activeShifts.open_count || 0) > 0 ? 'bg-emerald-500' : 'bg-slate-300'"
                    />
                    <span class="text-xs font-semibold text-neutral-700 truncate">
                        Shift Kasir Aktif ({{ activeShifts.open_count || 0 }})
                    </span>
                    <span
                        v-if="(activeShifts.open_count || 0) > 0"
                        class="text-[11px] text-neutral-500 hidden sm:inline truncate"
                    >
                        · Penjualan live {{ formatIDR(activeShifts.total_live_sales || 0) }}
                    </span>
                </div>
                <CardSourceLink :href="links.shifts" label="Kelola Shift" />
            </div>

            <div
                v-if="(activeShifts.items?.length || 0) > 0"
                class="flex flex-col gap-1"
            >
                <div
                    v-for="shift in activeShifts.items.slice(0, 3)"
                    :key="shift.id"
                    class="flex items-center justify-between gap-2 px-2 py-1.5 rounded-md bg-slate-50 border border-slate-200/70 text-[11px]"
                >
                    <div class="min-w-0">
                        <span class="font-semibold text-neutral-800 truncate block">
                            {{ shift.cashier_name }}
                            <span class="text-neutral-400 font-normal">· {{ shift.outlet_name }}</span>
                        </span>
                        <span class="text-[10px] text-neutral-500 block truncate">
                            {{ shift.shift_number }} · Buka {{ shift.opened_time }}
                        </span>
                    </div>
                    <div class="text-right shrink-0">
                        <span class="font-bold text-neutral-800 block">
                            {{ formatIDR(shift.total_sales || 0) }}
                        </span>
                        <span class="text-[10px] text-neutral-400 block">
                            Modal {{ formatIDR(shift.opening_cash || 0) }}
                        </span>
                    </div>
                </div>
            </div>
            <div v-else class="text-[11px] text-neutral-400 italic py-1">
                Belum ada shift kasir yang sedang dibuka.
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBell,
    faCircleCheck,
    faFileInvoiceDollar,
    faMoneyBillTransfer,
    faCartShopping,
    faClipboardCheck,
    faTruck,
    faSliders,
    faArrowsRotate,
    faBoxesStacked,
} from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    actionCenter: {
        type: Object,
        default: () => ({ counts: {}, total_pending: 0 }),
    },
    activeShifts: {
        type: Object,
        default: () => ({ enabled: false, open_count: 0, total_opening_cash: 0, total_live_sales: 0, items: [] }),
    },
    links: {
        type: Object,
        default: () => ({}),
    },
    hasActionModules: {
        type: Boolean,
        default: true,
    },
})

const totalPending = computed(() => props.actionCenter?.total_pending || 0)

const actionItems = computed(() => {
    const c = props.actionCenter?.counts || {}
    const definitions = [
        {
            key: 'overdue_invoices',
            label: 'Faktur Jatuh Tempo',
            count: c.overdue_invoices || 0,
            href: props.links.overdueInvoices,
            icon: faFileInvoiceDollar,
            toneClass: 'bg-rose-50 text-rose-700 border-rose-200',
        },
        {
            key: 'pending_invoices',
            label: 'Faktur Pending',
            count: c.pending_invoices || 0,
            href: props.links.pendingInvoices,
            icon: faFileInvoiceDollar,
            toneClass: 'bg-amber-50 text-amber-800 border-amber-200',
        },
        {
            key: 'pending_cash_flows',
            label: 'Kas Pending',
            count: c.pending_cash_flows || 0,
            href: props.links.pendingCashFlows,
            icon: faMoneyBillTransfer,
            toneClass: 'bg-amber-50 text-amber-800 border-amber-200',
        },
        {
            key: 'po_pending',
            label: 'PO Approval',
            count: c.po_pending || 0,
            href: props.links.poPending,
            icon: faCartShopping,
            toneClass: 'bg-sky-50 text-sky-700 border-sky-200',
        },
        {
            key: 'po_receivable',
            label: 'PO Siap Terima',
            count: c.po_receivable || 0,
            href: props.links.poReceivable,
            icon: faCartShopping,
            toneClass: 'bg-indigo-50 text-indigo-700 border-indigo-200',
        },
        {
            key: 'opname_pending',
            label: 'Stok Opname',
            count: c.opname_pending || 0,
            href: props.links.opnamePending,
            icon: faClipboardCheck,
            toneClass: 'bg-violet-50 text-violet-700 border-violet-200',
        },
        {
            key: 'transfer_pending',
            label: 'Mutasi Stok',
            count: c.transfer_pending || 0,
            href: props.links.transferPending,
            icon: faTruck,
            toneClass: 'bg-purple-50 text-purple-700 border-purple-200',
        },
        {
            key: 'adjustment_pending',
            label: 'Penyesuaian Stok',
            count: c.adjustment_pending || 0,
            href: props.links.adjustmentPending,
            icon: faSliders,
            toneClass: 'bg-amber-50 text-amber-800 border-amber-200',
        },
        {
            key: 'conversion_pending',
            label: 'Konversi Stok',
            count: c.conversion_pending || 0,
            href: props.links.conversionPending,
            icon: faArrowsRotate,
            toneClass: 'bg-teal-50 text-teal-700 border-teal-200',
        },
        {
            key: 'out_of_stock',
            label: 'Stok Habis',
            count: c.out_of_stock || 0,
            href: props.links.outOfStock,
            icon: faBoxesStacked,
            toneClass: 'bg-rose-50 text-rose-700 border-rose-200',
        },
        {
            key: 'low_stock',
            label: 'Stok Menipis',
            count: c.low_stock || 0,
            href: props.links.lowStock,
            icon: faBoxesStacked,
            toneClass: 'bg-amber-50 text-amber-800 border-amber-200',
        },
    ]

    return definitions.filter(item => item.count > 0)
})
</script>
