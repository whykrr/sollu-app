<template>
    <MainPage>
        <!-- 1. Slot Header (Non-scrolling title) -->
        <template #header>
            <MainPageHeader
                title="Daftar Shift Kasir"
                description="Kelola dan pantau catatan operasional shift kasir outlet"
            />
        </template>

        <!-- 2. Slot Filter (Non-scrolling toolbar filter) -->
        <template #filter>
            <Filter :filters="filters" />
        </template>

        <!-- 3. Default Slot (Scrollable table with Single Action row click) -->
        <Table
            :headers="headers"
            :data="shifts.data"
            :sort="filters.sort || 'created_at'"
            :sort-direction="filters.direction || 'desc'"
            @row-click="openDetail"
        >
            <template #created_at="{ row }">
                <span>{{ formatDateTimeSimple(row.created_at) }}</span>
            </template>
            <template #user="{ row }">
                <span class="font-medium text-slate-800">{{ row.user?.name || '-' }}</span>
            </template>
            <template #outlet="{ row }">
                <span>{{ row.outlet?.name || '-' }}</span>
            </template>
            <template #outlet_device="{ row }">
                <span class="text-slate-700">{{ row.outlet_device?.device_name || '-' }}</span>
            </template>
            <template #status="{ row }">
                <span
                    class="badge"
                    :class="$enums.ShiftStatus._meta[row.status]?.color || 'badge-gray'"
                >
                    {{ $enums.ShiftStatus._meta[row.status]?.label || row.status }}
                </span>
            </template>
            <template #opening_cash="{ row }">
                <span class="font-medium">{{ formatCurrency(row.opening_cash) }}</span>
            </template>
            <template #closing_cash="{ row }">
                <span v-if="row.status === $enums.ShiftStatus.Closed" class="font-medium">
                    {{ formatCurrency(row.closing_cash) }}
                </span>
                <span v-else class="text-slate-400">-</span>
            </template>
            <template #deposited_cash="{ row }">
                <span
                    v-if="row.status === $enums.ShiftStatus.Closed"
                    class="font-medium text-emerald-700"
                >
                    {{ formatCurrency(row.deposited_cash ?? 0) }}
                </span>
                <span v-else class="text-slate-400">-</span>
            </template>
            <template #retained_cash="{ row }">
                <span
                    v-if="row.status === $enums.ShiftStatus.Closed"
                    class="font-medium text-sky-700"
                >
                    {{ formatCurrency(row.retained_cash ?? 0) }}
                </span>
                <span v-else class="text-slate-400">-</span>
            </template>
        </Table>

        <!-- 4. Slot Footer (Pagination) -->
        <template #footer>
            <Pagination :meta="shifts" />
        </template>
    </MainPage>
</template>

<script setup>
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import Filter from './Components/Filter.vue'
import ShiftDetailPopUp from './Components/ShiftDetailPopUp.vue'
import { formatDateTimeSimple } from '@/Composable/date.js'
import { formatIDR as formatCurrency } from '@/Composable/currency-format.js'
import { usePopUpStore } from '@/store/popup'
import axios from 'axios'

const popUpStore = usePopUpStore()

defineProps({
    shifts: {
        type: Object,
        default: () => ({ data: [], links: [] }),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
})

const headers = [
    {
        label: 'Waktu Buka',
        field: 'created_at',
        slot: 'created_at',
        sortable: true,
        nowrap: true,
    },
    { label: 'Kasir', field: 'user_id', slot: 'user', sortable: false, nowrap: true },
    { label: 'Outlet', field: 'outlet_id', slot: 'outlet', sortable: false, nowrap: true },
    { label: 'Perangkat POS', field: 'outlet_device_id', slot: 'outlet_device', sortable: false },
    { label: 'Status', field: 'status', slot: 'status', sortable: true },
    {
        label: 'Saldo Awal',
        field: 'opening_cash',
        slot: 'opening_cash',
        sortable: true,
    },
    {
        label: 'Saldo Akhir',
        field: 'closing_cash',
        slot: 'closing_cash',
        sortable: true,
    },
    {
        label: 'Disetor',
        field: 'deposited_cash',
        slot: 'deposited_cash',
        sortable: true,
    },
    {
        label: 'Ditahan (Next)',
        field: 'retained_cash',
        slot: 'retained_cash',
        sortable: true,
    },
]

const openDetail = row => {
    if (!row?.id) return
    popUpStore.open({
        title: 'Rincian Shift Kasir',
        subTitle: row.shift_number ? `Shift #${row.shift_number}` : undefined,
        component: ShiftDetailPopUp,
        size: 'lg',
        requestKey: `shift:detail:${row.id}`,
        skeleton: 'detail',
        errorTitle: 'Gagal Memuat Rincian Shift',
        props: {
            shiftId: row.id,
        },
        loader: async ({ signal }) => {
            const response = await axios.get(route('transactions.shifts.show', row.id), {
                headers: { Accept: 'application/json' },
                signal,
            })
            const data = response.data?.data || response.data?.shift || response.data
            return {
                props: { initialData: data },
                subTitle: data?.shift_number ? `Shift #${data.shift_number}` : undefined,
            }
        },
    })
}
</script>
