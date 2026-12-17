<template>
    <TopBarDropdown
        title="Akun & Pengaturan"
        width-class="sm:w-72"
        align="right"
        :show-desktop-header="false"
    >
        <template #trigger="{ toggle, isOpen }">
            <button
                type="button"
                class="flex items-center justify-center w-11 h-11 sm:w-auto sm:h-10 sm:pl-1 sm:pr-2.5 sm:gap-2 rounded-full sm:bg-white sm:border sm:border-slate-200 sm:hover:bg-slate-50 sm:hover:border-slate-300 transition-colors duration-150 cursor-pointer touch-manipulation outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20"
                :title="triggerLabel"
                :aria-label="triggerLabel"
                :aria-expanded="isOpen"
                @click="toggle"
            >
                <img
                    v-if="avatarUrl"
                    :src="avatarUrl"
                    alt="Foto profil"
                    class="rounded-full w-9 h-9 sm:w-8 sm:h-8 object-cover border border-slate-200 shrink-0"
                />
                <span
                    v-else
                    class="rounded-full w-9 h-9 sm:w-8 sm:h-8 bg-slate-100 sm:bg-main/10 flex items-center justify-center border border-slate-200 sm:border-main/10 text-xs font-semibold text-slate-700 sm:text-main shrink-0"
                >
                    {{ userInitials }}
                </span>

                <span
                    class="hidden sm:inline max-w-[110px] lg:max-w-[180px] truncate text-sm font-medium text-slate-800"
                >
                    {{ triggerLabel }}
                </span>

                <!-- Wrap FontAwesomeIcon because FontAwesome injects unlayered display:inline-block which overrides Tailwind hidden -->
                <span
                    class="hidden sm:inline-flex items-center shrink-0 text-[10px] text-slate-400 transition-transform duration-200"
                    :class="{ 'rotate-180': isOpen }"
                    aria-hidden="true"
                >
                    <FontAwesomeIcon :icon="faChevronDown" />
                </span>
            </button>
        </template>

        <template #default="{ close }">
            <div class="space-y-3">
                <!-- Compact User & Business Identity Card -->
                <div class="bg-slate-50 border border-slate-200/80 rounded-xl p-3">
                    <div class="flex items-center gap-3 min-w-0">
                        <img
                            v-if="avatarUrl"
                            :src="avatarUrl"
                            alt="Foto profil"
                            class="rounded-full w-10 h-10 object-cover border border-slate-200 shrink-0"
                        />
                        <div
                            v-else
                            class="rounded-full w-10 h-10 text-sm font-semibold bg-white flex items-center justify-center border border-slate-200 text-slate-700 shrink-0"
                        >
                            {{ userInitials }}
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="text-sm font-semibold text-slate-900 leading-tight truncate">
                                {{ user?.name }}
                            </div>
                            <div class="text-xs text-slate-500 truncate mt-0.5">
                                {{ user?.email }}
                            </div>
                        </div>
                    </div>

                    <div
                        v-if="business?.name"
                        class="mt-2.5 pt-2.5 border-t border-slate-200/70 flex items-center justify-between gap-2 min-w-0"
                    >
                        <span class="text-xs font-medium text-slate-700 truncate">
                            {{ business.name }}
                        </span>
                        <span
                            v-if="planLabel"
                            class="bg-main/10 text-main text-[10px] font-semibold px-1.5 py-0.5 rounded-md shrink-0"
                        >
                            {{ planLabel }}
                        </span>
                    </div>
                </div>

                <!-- Card-Grouped Iconless Menu Ordered Identically to Setting Sidebar -->
                <nav aria-label="Menu Akun dan Pengaturan" class="space-y-3">
                    <div
                        v-if="settingNavGroups.topItems.length > 0"
                        class="bg-neutral-50 border border-neutral-100 rounded-xl overflow-hidden divide-y divide-neutral-100"
                    >
                        <Link
                            v-for="item in settingNavGroups.topItems"
                            :key="item.url"
                            :href="item.url"
                            :class="getMenuItemClass(item)"
                            @click="close"
                        >
                            <span class="truncate">{{ item.label }}</span>
                        </Link>
                    </div>

                    <div
                        v-for="section in settingNavGroups.sections"
                        :key="section.label"
                        class="space-y-1.5"
                    >
                        <div
                            class="px-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 select-none"
                        >
                            {{ section.label }}
                        </div>
                        <div
                            class="bg-neutral-50 border border-neutral-100 rounded-xl overflow-hidden divide-y divide-neutral-100"
                        >
                            <Link
                                v-for="item in section.items"
                                :key="item.url"
                                :href="item.url"
                                :class="getMenuItemClass(item)"
                                @click="close"
                            >
                                <span class="truncate">{{ item.label }}</span>
                            </Link>
                        </div>
                    </div>
                </nav>

                <!-- Standalone Logout Action -->
                <Link
                    :href="route('logout')"
                    method="delete"
                    as="button"
                    class="flex items-center justify-center w-full px-3.5 py-3 min-h-[44px] sm:py-2.5 sm:min-h-0 rounded-xl border border-red-200/80 bg-red-50/40 hover:bg-red-50 active:bg-red-100/70 text-sm sm:text-[13px] text-danger font-semibold transition-colors duration-150 cursor-pointer touch-manipulation"
                    @click="close"
                >
                    Keluar
                </Link>
            </div>
        </template>
    </TopBarDropdown>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faChevronDown } from '@fortawesome/free-solid-svg-icons'
import TopBarDropdown from '@/Components/Layout/Header/TopBarDropdown.vue'
import { useAuth } from '@/Composable/useAuth'
import {
    isNavItemActive,
    useActiveRouteName,
    useGroupedSettingNavigation,
} from '@/Composable/Sidebar/useSidebar'

const { user, business, subscription } = useAuth()
const { settingNavGroups } = useGroupedSettingNavigation()
const activeRouteName = useActiveRouteName()

const avatarUrl = computed(() => user.value?.photo_url || user.value?.profile_photo_url || '')

const userInitials = computed(() => {
    const name = user.value?.name || ''
    return name
        .split(' ')
        .filter(Boolean)
        .map(word => word[0])
        .join('')
        .substring(0, 2)
        .toUpperCase()
})

const triggerLabel = computed(() => business.value?.name || user.value?.name || 'Akun')

const planLabel = computed(() => {
    const plan = subscription.value?.plan
    if (!plan?.name) return ''
    return subscription.value?.is_trial ? `${plan.name} (Trial)` : plan.name
})

const getMenuItemClass = item => [
    'flex items-center w-full px-3.5 py-3 min-h-[44px] sm:py-2.5 sm:min-h-0 text-sm sm:text-[13px] transition-colors duration-150 touch-manipulation',
    isNavItemActive(item, activeRouteName.value)
        ? 'bg-main/10 text-main font-semibold'
        : 'text-slate-700 font-medium hover:bg-white hover:text-slate-900 active:bg-neutral-100',
]
</script>
