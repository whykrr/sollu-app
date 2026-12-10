import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'

/**
 * Tracks active per-business product/service import or export lock state.
 * Unlocks automatically via Echo notifications without periodic page reloads.
 */
export function useProductTransferLock(activeTransferJobProp, reloadKeys = ['activeTransferJob']) {
    const page = usePage()
    const isLocked = ref(Boolean(activeTransferJobProp()))
    let isUnmounted = false

    watch(
        activeTransferJobProp,
        val => {
            isLocked.value = Boolean(val)
        },
        { immediate: true }
    )

    const userId = computed(() => page.props.auth?.id || page.props.auth?.user?.id || null)

    onMounted(() => {
        if (typeof window === 'undefined' || !window.Echo || !userId.value) return

        window.Echo.private(`App.Models.User.${userId.value}`).notification(notification => {
            if (isUnmounted) return

            const moduleName = notification?.meta?.module || notification?.data?.meta?.module
            if (moduleName === 'Produk' || moduleName === 'Produk Layanan') {
                isLocked.value = false
                router.reload({
                    only: reloadKeys,
                    preserveScroll: true,
                    preserveState: true,
                })
            }
        })
    })

    onBeforeUnmount(() => {
        isUnmounted = true
    })

    return {
        isTransferRunning: isLocked,
    }
}
