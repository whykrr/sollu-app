<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Pengaturan Transaksi"
                description="Atur operasional kasir POS, pajak & pembulatan, desain struk, faktur penjualan, dan kas operasional per outlet."
            >
                <SettingOutletSelector
                    v-if="outlets && outlets.length > 1"
                    :outlets="outlets"
                    :model-value="selectedOutlet?.id"
                    @update:model-value="changeOutlet"
                />
            </MainPageHeader>
            <div class="flex items-center gap-1 border-b border-slate-200 mb-4 overflow-x-auto">
                <button
                    v-can="$enums.PermissionEnum?.SETTING_SALES"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'pos'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('pos')"
                >
                    <FontAwesomeIcon :icon="faCashRegister" />
                    <span>Kasir POS</span>
                </button>

                <button
                    v-can="$enums.PermissionEnum?.SETTING_TAX"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'tax'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('tax')"
                >
                    <FontAwesomeIcon :icon="faCalculator" />
                    <span>Pajak &amp; Pembulatan</span>
                </button>

                <button
                    v-can="$enums.PermissionEnum?.SETTING_RECEIPT"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'receipt'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('receipt')"
                >
                    <FontAwesomeIcon :icon="faReceipt" />
                    <span>Desain Struk &amp; Nota</span>
                </button>

                <button
                    v-can="$enums.PermissionEnum?.SETTING_SALES"
                    v-feature="$enums.FeatureEnum.SALES_INVOICE"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'invoices'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('invoices')"
                >
                    <FontAwesomeIcon :icon="faFileInvoiceDollar" />
                    <span>Faktur Penjualan</span>
                </button>

                <button
                    v-can="$enums.PermissionEnum?.SETTING_SALES"
                    v-feature="$enums.FeatureEnum.CASH_FLOW"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'cash_flow'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('cash_flow')"
                >
                    <FontAwesomeIcon :icon="faWallet" />
                    <span>Kas &amp; Arus Kas</span>
                </button>
            </div>
        </template>

        <!-- Tab 1: Kasir POS -->
        <div
            v-show="activeTab === 'pos' && can($enums.PermissionEnum?.SETTING_SALES)"
            class="pb-12"
        >
            <PosSettingsTab :outlet="selectedOutlet" :pos-settings="posSettings" />
        </div>

        <!-- Tab 2: Pajak & Pembulatan -->
        <div v-show="activeTab === 'tax' && can($enums.PermissionEnum?.SETTING_TAX)" class="pb-12">
            <TaxSettingsTab :selected-outlet="selectedOutlet" :tax-settings="taxSettings" />
        </div>

        <!-- Tab 3: Desain Struk & Nota -->
        <div
            v-show="activeTab === 'receipt' && can($enums.PermissionEnum?.SETTING_RECEIPT)"
            class="pb-12"
        >
            <ReceiptSettingsTab
                :selected-outlet="selectedOutlet"
                :receipt-setting="receiptSetting"
                :business="business"
            />
        </div>

        <!-- Tab 4: Faktur Penjualan -->
        <div
            v-show="activeTab === 'invoices' && can($enums.PermissionEnum?.SETTING_SALES)"
            v-feature="$enums.FeatureEnum.SALES_INVOICE"
            class="pb-12"
        >
            <SalesInvoiceSettingsTab
                :outlet="selectedOutlet"
                :settings="salesInvoiceSettings"
            />
        </div>

        <!-- Tab 5: Kas & Arus Kas -->
        <div
            v-show="activeTab === 'cash_flow' && can($enums.PermissionEnum?.SETTING_SALES)"
            v-feature="$enums.FeatureEnum.CASH_FLOW"
            class="pb-12"
        >
            <CashFlowSettingsTab :outlet="selectedOutlet" :settings="cashFlowSettings" />
        </div>
    </MainPage>
</template>

<script setup>
import { ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { useAuth } from '@/Composable/useAuth'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import SettingOutletSelector from '../Components/SettingOutletSelector.vue'
import PosSettingsTab from './Partials/PosSettingsTab.vue'
import TaxSettingsTab from './Partials/TaxSettingsTab.vue'
import ReceiptSettingsTab from './Partials/ReceiptSettingsTab.vue'
import SalesInvoiceSettingsTab from './Partials/SalesInvoiceSettingsTab.vue'
import CashFlowSettingsTab from './Partials/CashFlowSettingsTab.vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faCalculator,
    faCashRegister,
    faFileInvoiceDollar,
    faReceipt,
    faWallet,
} from '@fortawesome/free-solid-svg-icons'

const { can } = useAuth()

const props = defineProps({
    outlets: {
        type: Array,
        default: () => [],
    },
    selectedOutlet: {
        type: Object,
        default: null,
    },
    salesInvoiceSettings: {
        type: Object,
        default: () => ({}),
    },
    cashFlowSettings: {
        type: Object,
        default: () => ({}),
    },
    posSettings: {
        type: Object,
        default: () => ({}),
    },
    taxSettings: {
        type: Object,
        default: () => ({}),
    },
    receiptSetting: {
        type: Object,
        default: null,
    },
    business: {
        type: Object,
        default: null,
    },
    initialTab: {
        type: String,
        default: 'pos',
    },
})

const activeTab = ref(props.initialTab || 'pos')

watch(
    () => props.initialTab,
    newTab => {
        if (newTab) {
            activeTab.value = newTab
        }
    }
)

const switchTab = tab => {
    activeTab.value = tab
    const url = new URL(window.location.href)
    url.searchParams.set('tab', tab)
    window.history.replaceState({}, '', url.toString())
}

const changeOutlet = outletId => {
    router.visit(
        route('settings.transactions.index', { outlet_id: outletId, tab: activeTab.value }),
        {
            preserveScroll: true,
            preserveState: false,
        }
    )
}
</script>
