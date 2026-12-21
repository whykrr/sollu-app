import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { useAuth } from '@/Composable/useAuth'
import { useMainSidebar } from './main'
import { useSettingSidebar } from './setting'

const normalizeRoute = name => (name?.endsWith('.index') ? name.slice(0, -6) : name)
const normalizeActiveRoute = name => (name?.endsWith('.') ? name.slice(0, -1) : name)

/**
 * Reactive Ziggy route name synced with Inertia page navigations.
 */
export function useActiveRouteName() {
    const page = usePage()
    return computed(() => {
        // Touch page.url so Vue tracks Inertia route changes as a reactive dependency
        const _ = page.url
        return typeof route === 'function' ? route().current() : null
    })
}

/**
 * Checks whether a navigation item matches the given Ziggy route name.
 */
export function isNavItemActive(menu, activeRouteName) {
    const current = normalizeRoute(activeRouteName)
    if (!current || !menu) return false

    if (menu.activeRoute) {
        if (Array.isArray(menu.activeRoute)) {
            if (
                menu.activeRoute.some(routeItem => {
                    const target = normalizeActiveRoute(routeItem)
                    return Boolean(target && current.startsWith(target))
                })
            ) {
                return true
            }
        } else {
            const target = normalizeActiveRoute(menu.activeRoute)
            if (target && current.startsWith(target)) return true
        }
    }

    if (Array.isArray(menu.items)) {
        return menu.items.some(child => {
            if (child.activeRoute) {
                const target = normalizeActiveRoute(child.activeRoute)
                if (target && current.startsWith(target)) return true
            }
            const childRoute = normalizeRoute(child.route)
            return Boolean(childRoute && current.startsWith(childRoute))
        })
    }

    const menuRoute = normalizeRoute(menu.route)
    return Boolean(menuRoute && current.startsWith(menuRoute))
}

/**
 * Single source of truth for sidebar/top-bar navigation access checks.
 */
export function useNavigationAccess() {
    const { auth, canAny, hasFeature, isReportVisible } = useAuth()

    const checkPermissions = required => {
        if (!required || (Array.isArray(required) && required.length === 0)) return true
        const list = Array.isArray(required) ? required : [required]
        return canAny(list)
    }

    const checkFeatures = required => {
        if (!required) return true
        if (Array.isArray(required)) {
            if (required.length === 0) return true
            return required.some(feature => hasFeature(feature))
        }
        return hasFeature(required)
    }

    const isNavItemVisible = item => {
        if (!item) return false
        const activeOutletsCount = auth.value?.business?.active_outlets_count ?? 1
        if (item.requiresMultiOutlet && activeOutletsCount <= 1) return false
        if (!checkPermissions(item.permissions)) return false
        if (!checkFeatures(item.feature || item.features)) return false
        if (item.reportVisibilityKey && !isReportVisible(item.reportVisibilityKey)) return false
        return true
    }

    return {
        isNavItemVisible,
    }
}

/**
 * Returns setting navigation items grouped exactly as defined in `setting.js`,
 * filtered by the current user's RBAC permissions, plan features, and outlet count.
 */
export function useGroupedSettingNavigation() {
    const { settingSidebars } = useSettingSidebar()
    const { isNavItemVisible } = useNavigationAccess()

    const settingNavGroups = computed(() => {
        const topItems = []
        const sections = []
        let currentSection = null

        for (const entry of settingSidebars.value) {
            if (entry.type === 'section') {
                if (!isNavItemVisible(entry)) {
                    currentSection = null
                    continue
                }
                currentSection = {
                    label: entry.label,
                    items: [],
                }
                sections.push(currentSection)
                continue
            }

            if (entry.type !== 'item' || !isNavItemVisible(entry)) {
                continue
            }

            if (currentSection) {
                currentSection.items.push(entry)
            } else {
                topItems.push(entry)
            }
        }

        return {
            topItems,
            sections: sections.filter(section => section.items.length > 0),
        }
    })

    return {
        settingNavGroups,
    }
}

export function useSidebar() {
    const page = usePage()
    const { mainSidebars } = useMainSidebar()
    const { settingSidebars } = useSettingSidebar()

    const sidebars = computed(() => {
        const url = page.url || ''
        return url.startsWith('/settings') ? settingSidebars.value : mainSidebars.value
    })

    return {
        sidebars,
        mainSidebars,
        settingSidebars,
    }
}
