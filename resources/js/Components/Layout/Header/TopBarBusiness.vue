<template>
    <TopBarDropdown
        :title="canViewBusinessInfo ? 'Informasi Usaha' : 'Pengaturan'"
        width-class="sm:w-[420px]"
        align="right"
        @open="onDropdownOpen"
    >
        <template #trigger="{ toggle }">
            <a
                href="#"
                class="flex flex-row items-center justify-center gap-2 h-9 w-9 sm:w-auto sm:h-10 p-0 sm:pl-1 sm:pr-3 bg-white hover:bg-neutral-50 rounded-full border border-neutral-200 transition-all duration-150 ease-in-out active:scale-95 cursor-pointer"
                :title="canViewBusinessInfo ? 'Informasi Usaha' : 'Pengaturan'"
                @click.prevent="toggle"
            >
                <div
                    class="rounded-full w-7 h-7 sm:w-8 sm:h-8 flex items-center justify-center bg-main/10 text-main text-xs sm:text-sm shrink-0"
                >
                    <FontAwesomeIcon :icon="faShop" />
                </div>
                <span class="text-sm font-medium text-neutral-800 hidden lg:inline">{{
                    auth.business.name
                }}</span>
                <span class="text-sm font-medium text-neutral-800 hidden sm:inline lg:hidden">{{
                    initials
                }}</span>
            </a>
        </template>

        <template #default="{ close }">
            <div
                v-if="canViewBusinessInfo"
                class="bg-neutral-50 border border-neutral-100 rounded-xl overflow-hidden p-3 space-y-2.5"
            >
                <div class="flex flex-row gap-3 items-center">
                    <div
                        class="w-12 h-12 aspect-square bg-white border border-neutral-200 rounded-lg overflow-hidden p-1 shrink-0"
                    >
                        <div
                            v-if="!auth.business?.logo_url && !auth.business?.logo"
                            class="flex w-full h-full items-center justify-center bg-secondary/5 rounded"
                        >
                            <FontAwesomeIcon :icon="faShop" class="text-secondary text-lg" />
                        </div>
                        <img
                            v-else
                            :src="auth.business?.logo_url"
                            alt="Logo"
                            class="w-full h-full object-contain rounded"
                        />
                    </div>

                    <div class="min-w-0">
                        <div class="text-base font-semibold text-neutral-800 leading-tight truncate">
                            {{ auth.business.name }}
                        </div>
                    </div>
                </div>

                <div class="h-px bg-neutral-200/80 w-full" />

                <div v-if="!businessInfo" class="grid grid-cols-2 gap-2 animate-pulse">
                    <div
                        v-for="n in 4"
                        :key="n"
                        class="bg-white border border-neutral-100 rounded-lg px-2.5 py-2 space-y-1.5"
                    >
                        <div class="placeholder w-16 h-2.5 mb-0" />
                        <div class="placeholder w-24 h-3.5 mb-0" />
                    </div>
                </div>
                <div v-else class="grid grid-cols-2 gap-2 text-xs">
                    <div class="bg-white border border-neutral-100 rounded-lg px-2.5 py-2 min-w-0">
                        <div class="text-[11px] font-medium text-neutral-400">Jenis Usaha</div>
                        <div class="font-semibold text-neutral-800 truncate mt-0.5">
                            {{ businessInfo.business_type }}
                        </div>
                    </div>
                    <div class="bg-white border border-neutral-100 rounded-lg px-2.5 py-2 min-w-0">
                        <div class="text-[11px] font-medium text-neutral-400">Langganan</div>
                        <div class="font-semibold text-neutral-800 truncate mt-0.5">
                            {{ businessInfo.plan_name }}
                        </div>
                    </div>
                    <div class="bg-white border border-neutral-100 rounded-lg px-2.5 py-2 min-w-0">
                        <div class="text-[11px] font-medium text-neutral-400">Aktif Sampai</div>
                        <div class="font-semibold text-neutral-800 truncate mt-0.5">
                            <template v-if="businessInfo.expired_at">
                                {{ formatDateID(businessInfo.expired_at) }}
                            </template>
                            <template v-else>Selamanya</template>
                        </div>
                    </div>
                    <div class="bg-white border border-neutral-100 rounded-lg px-2.5 py-2 min-w-0">
                        <div class="text-[11px] font-medium text-neutral-400">Jumlah Outlet</div>
                        <div class="font-semibold text-neutral-800 truncate mt-0.5">
                            {{ businessInfo.outlet_count }} Outlet
                        </div>
                    </div>
                </div>
            </div>

            <div
                v-if="visibleSettingItems.length > 0"
                class="bg-neutral-50 border border-neutral-100 rounded-xl p-2"
                :class="{ 'mt-1': canViewBusinessInfo }"
            >
                <div
                    class="px-1.5 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-neutral-400"
                >
                    Pengaturan
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                    <Link
                        v-for="item in visibleSettingItems"
                        :key="item.url"
                        :href="item.url"
                        class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg border text-xs sm:text-[13px] font-medium transition-all duration-150 ease-in-out group min-w-0"
                        :class="
                            isActive(item)
                                ? 'bg-main/10 border-main/20 text-main'
                                : 'bg-white border-neutral-100 text-neutral-700 hover:border-main/30 hover:text-main'
                        "
                        @click="close"
                    >
                        <div
                            class="w-7 h-7 rounded-md flex items-center justify-center shrink-0 transition-colors text-xs"
                            :class="
                                isActive(item)
                                    ? 'bg-main/15 text-main'
                                    : 'bg-neutral-100 text-neutral-500 group-hover:bg-main/10 group-hover:text-main'
                            "
                        >
                            <FontAwesomeIcon :icon="item.icon" />
                        </div>
                        <span class="truncate leading-snug">{{ item.label }}</span>
                    </Link>
                </div>
            </div>
        </template>
    </TopBarDropdown>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faShop } from '@fortawesome/free-solid-svg-icons'
import { formatDateID } from '@/Composable/date'
import { useSettingSidebar } from '@/Composable/Sidebar/setting'
import TopBarDropdown from '@/Components/Layout/Header/TopBarDropdown.vue'

const businessInfo = ref(null)
const page = usePage()
const auth = computed(() => page.props.auth)
const { settingSidebars } = useSettingSidebar()

const initials = computed(() => {
    const name = page.props.auth?.business?.name || ''
    return name
        .split(' ')
        .map(word => word[0])
        .join('')
        .substring(0, 2)
        .toUpperCase()
})

const checkPerm = (permissions, required) => {
    if (!required || (Array.isArray(required) && required.length === 0)) return true
    if (permissions.includes('*')) return true
    const checkSingle = req => {
        return permissions.some(perm => {
            if (perm.includes('*')) {
                const regex = new RegExp(
                    '^' + perm.replace(/\./g, '\\.').replace(/\*/g, '.*') + '$'
                )
                return regex.test(req)
            }
            return perm === req
        })
    }
    if (typeof required === 'string') return checkSingle(required)
    if (Array.isArray(required)) return required.some(p => checkSingle(p))
    return true
}

const checkFeat = (features, required) => {
    if (!required) return true
    if (typeof required === 'string') return features.includes(required)
    if (Array.isArray(required)) {
        if (required.length === 0) return true
        return required.some(f => features.includes(f))
    }
    return true
}

const canViewBusinessInfo = computed(() => {
    const userPerms = page.props.auth?.permissions || []
    return checkPerm(userPerms, 'business.view')
})

const visibleSettingItems = computed(() => {
    const userPerms = page.props.auth?.permissions || []
    const userFeats = page.props.auth?.features || []
    const activeOutletsCount = page.props.auth?.business?.active_outlets_count ?? 1

    return settingSidebars.value.filter(item => {
        if (item.type !== 'item' || item.activeRoute === 'settings.account') return false
        if (item.requiresMultiOutlet && activeOutletsCount <= 1) return false
        if (!checkPerm(userPerms, item.permissions)) return false
        if (!checkFeat(userFeats, item.feature || item.features)) return false
        return true
    })
})

const activeMenu = computed(() => {
    const _ = page.url
    return route().current()
})

const normalizeRoute = name => (name?.endsWith('.index') ? name.slice(0, -6) : name)
const normalizeActiveRoute = name => (name?.endsWith('.') ? name.slice(0, -1) : name)

const isActive = item => {
    const current = normalizeRoute(activeMenu.value)
    if (!current || !item.activeRoute) return false

    if (Array.isArray(item.activeRoute)) {
        return item.activeRoute.some(routeItem => {
            const target = normalizeActiveRoute(routeItem)
            return target && current.startsWith(target)
        })
    }

    const target = normalizeActiveRoute(item.activeRoute)
    return Boolean(target && current.startsWith(target))
}

const fetchBusinessInfo = async () => {
    try {
        const response = await axios.get(route('api.internal.business-info'))
        businessInfo.value = response.data
    } catch (error) {
        console.error('Failed to fetch business info:', error)
    }
}

const onDropdownOpen = () => {
    if (!canViewBusinessInfo.value) return
    businessInfo.value = null
    fetchBusinessInfo()
}
</script>
