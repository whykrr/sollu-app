import { computed } from 'vue'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'

const REPORT_PRESETS = new Set([
    'today',
    'yesterday',
    'last_7_days',
    'last_30_days',
    'this_month',
    'last_month',
    'this_year',
    'custom',
])

export function useOverviewLinks(filtersSource) {
    const { can, hasFeature } = useAuth()
    const { enums } = useEnum()

    const FeatureEnum = computed(() => enums.value?.FeatureEnum || {})
    const PermissionEnum = computed(() => enums.value?.PermissionEnum || {})

    const activeFilters = computed(() => {
        const raw = typeof filtersSource === 'function' ? filtersSource() : filtersSource?.value ?? filtersSource
        return raw || {}
    })

    const hasAccess = (feature = null, permission = null) => {
        if (feature && !hasFeature(feature)) {
            return false
        }
        if (permission) {
            if (Array.isArray(permission)) {
                return permission.some(p => can(p))
            }
            return can(permission)
        }
        return true
    }

    const resolvePeriodKey = period => {
        if (!period || period === 'all_time') return null
        return REPORT_PRESETS.has(period) ? period : null
    }

    const cleanParams = obj => {
        const result = {}
        Object.entries(obj).forEach(([k, v]) => {
            if (v !== null && v !== undefined && v !== '') {
                result[k] = v
            }
        })
        return result
    }

    /**
     * Build href to Reports pages (uses `period` + `outlet`).
     */
    const reportHref = (routeName, { feature = null, permission = null, params = {} } = {}) => {
        if (!hasAccess(feature, permission)) return null
        const f = activeFilters.value
        const periodKey = resolvePeriodKey(f.period)
        const base = {
            period: periodKey,
            outlet: f.outlet || null,
        }
        if (periodKey === 'custom') {
            base.start_date = f.start_date || null
            base.end_date = f.end_date || null
        }

        return route(routeName, cleanParams({ ...base, ...params }))
    }

    /**
     * Build href to Operational Modules (uses `preset` + `outlet_id` or custom param keys).
     */
    const moduleHref = (
        routeName,
        { feature = null, permission = null, includePreset = true, params = {} } = {}
    ) => {
        if (!hasAccess(feature, permission)) return null
        const f = activeFilters.value
        const base = {
            outlet_id: f.outlet || null,
        }

        if (includePreset) {
            const periodKey = resolvePeriodKey(f.period)
            if (periodKey) {
                base.preset = periodKey
                if (periodKey === 'custom') {
                    base.start_date = f.start_date || null
                    base.end_date = f.end_date || null
                }
            }
        }

        return route(routeName, cleanParams({ ...base, ...params }))
    }

    return {
        FeatureEnum,
        PermissionEnum,
        hasAccess,
        reportHref,
        moduleHref,
    }
}
