import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'

/**
 * Tracks active per-business product/service import or export lock state.
 * Unlocks automatically via Echo notifications and a lightweight polling fallback
 * that only runs while a background transfer is active.
 */
export function useProductTransferLock(activeTransferJobProp, reloadKeys = ['activeTransferJob']) {
    const page = usePage()
    const isLocked = ref(Boolean(activeTransferJobProp()))
    let pollTimer = null
    let isUnmounted = false

    const syncFromProp = val => {
        isLocked.value = Boolean(val)
    }

    const stopPolling = () => {
        if (pollTimer !== null) {
            clearInterval(pollTimer)
            pollTimer = null
        }
    }

    const startPolling = () => {
        if (pollTimer !== null || typeof window === 'undefined') return
        pollTimer = setInterval(() => {
            if (!isLocked.value) {
                stopPolling()
                return
            }
            router.reload({
                only: reloadKeys,
                preserveScroll: true,
                preserveState: true,
            })
        }, 10000)
    }

    watch(
        activeTransferJobProp,
        val => {
            syncFromProp(val)
            if (val) {
                startPolling()
            } else {
                stopPolling()
            }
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
                stopPolling()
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
        stopPolling()
    })

    return {
        isTransferRunning: isLocked,
    }
}
