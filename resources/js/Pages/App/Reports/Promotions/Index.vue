<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Laporan Promo & Diskon"
                description="Statistik efektivitas penggunaan kupon promo, frekuensi pemakaian, dan total diskon yang diberikan"
            />
            <ReportHiddenBanner v-if="isHiddenFromMenu" />
        </template>

        <template v-if="showSummary" #widgets>
            <PromotionWidgets :summary="summary" />
        </template>

        <template #filter>
            <PromotionFilter :filters="filters" />
        </template>

        <Table
            :headers="headers"
            :data="promotions.data"
            :action="false"
            :sort="filters.sort"
            :sort-direction="filters.direction"
        >
            <template #promo_name="{ row }">
                <span class="font-medium text-xs text-neutral-900 whitespace-nowrap">{{
                    row.promo_name
                }}</span>
            </template>
            <template #promo_type="{ row }">
                <span
                    class="badge badge-neutral text-[11px] uppercase tracking-wider whitespace-nowrap"
                >
                    {{ row.promo_type || 'Diskon' }}
                </span>
            </template>
            <template #total_usage="{ row }">
                <span class="text-xs font-semibold text-neutral-800 whitespace-nowrap"
                    >{{ formatNumberID(row.total_usage) }} Kali</span
                >
            </template>
            <template #total_discount_given="{ row }">
                <span class="text-xs font-bold text-rose-600 whitespace-nowrap">{{
                    formatIDR(row.total_discount_given)
                }}</span>
            </template>
        </Table>

        <template #footer>
            <Pagination
                :links="promotions.links"
                :from="promotions.from"
                :to="promotions.to"
                :total="promotions.total"
                :per-page="promotions.per_page"
            />
        </template>
    </MainPage>
</template>

<script setup>
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import PromotionWidgets from './Components/PromotionWidgets.vue'
import PromotionFilter from './Components/PromotionFilter.vue'
import ReportHiddenBanner from '../Components/ReportHiddenBanner.vue'
import { formatIDR } from '@/Composable/currency-format'
import { formatNumberID } from '@/Composable/useNumberFormat'

defineProps({
    filters: {
        type: Object,
        default: () => ({}),
    },
    summary: {
        type: Object,
        default: () => ({}),
    },
    showSummary: {
        type: Boolean,
        default: true,
    },
    isHiddenFromMenu: {
        type: Boolean,
        default: false,
    },
    promotions: {
        type: Object,
        default: () => ({ data: [] }),
    },
})

const headers = [
    { label: 'Nama Promo', field: 'promo_name', slot: 'promo_name', sortable: true, nowrap: true },
    { label: 'Tipe', field: 'promo_type', slot: 'promo_type', sortable: true, nowrap: true },
    { label: 'Pemakaian', field: 'total_usage', slot: 'total_usage', sortable: true, nowrap: true },
    {
        label: 'Total Diskon Diberikan',
        field: 'total_discount_given',
        slot: 'total_discount_given',
        sortable: true,
        nowrap: true,
    },
]
</script>
