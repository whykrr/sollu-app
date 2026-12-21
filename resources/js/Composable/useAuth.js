import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { evaluateFeatureState } from '@/Composable/usePlanFeature'

export function useAuth() {
    const page = usePage()
    const auth = computed(() => page.props.auth ?? {})
    const user = computed(() => auth.value)
    const business = computed(() => auth.value.business ?? null)
    const subscription = computed(() => auth.value.subscription ?? null)
    const outlets = computed(() => auth.value.outlets ?? [])
    const selectedOutlet = computed(
        () => page.props.selectedOutlet ?? auth.value.selected_outlet ?? null
    )
    const roles = computed(() => (auth.value.role ?? []).map(role => role.name))
    const permissions = computed(() => auth.value.permissions ?? [])
    const reportVisibility = computed(() => auth.value.report_visibility ?? {})

    const hasRole = role => {
        return roles.value.includes(role)
    }

    const hasAnyRole = (roleList = []) => {
        return roleList.some(role => roles.value.includes(role))
    }

    const can = permission => {
        if (!permission || typeof permission !== 'string') {
            return false
        }

        const perms = permissions.value

        if (perms.includes('*')) {
            return true
        }

        if (perms.includes(permission)) {
            return true
        }

        const segments = permission.split('.')

        if (segments.length > 1) {
            const wildcard = `${segments[0]}.*`

            if (perms.includes(wildcard)) {
                return true
            }
        }

        return false
    }

    const canAny = (permissionList = []) => {
        return permissionList.some(permission => can(permission))
    }

    const canAll = (permissionList = []) => {
        return permissionList.every(permission => can(permission))
    }

    const isRoot = computed(() => Boolean(auth.value.is_root_user))
    const isOwner = computed(() => isRoot.value || hasRole('owner'))

    const hasFeature = featureName => {
        if (!featureName) return true
        const activeFeatures = auth.value?.features || []
        return activeFeatures.includes(featureName)
    }

    const featureState = featureName => {
        return evaluateFeatureState(auth.value, featureName)
    }

    const isReportVisible = key => {
        if (!key) return true
        const map = reportVisibility.value
        if (!Object.prototype.hasOwnProperty.call(map, key)) return true
        return Boolean(map[key])
    }

    return {
        auth,

        user,
        business,
        subscription,
        outlets,
        selectedOutlet,

        roles,
        permissions,
        reportVisibility,

        isRoot,
        isOwner,

        can,
        canAny,
        canAll,

        hasRole,
        hasAnyRole,

        hasFeature,
        featureState,
        isReportVisible,
    }
}
