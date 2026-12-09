import { reactive } from 'vue'
import { router } from '@inertiajs/vue3'

const UPDATE_CHECK_COOLDOWN_MS = 60 * 1000
const PERIODIC_CHECK_INTERVAL_MS = 15 * 60 * 1000
const RELOAD_GUARD_KEY = 'sollu_pwa_last_reload_at'
const RELOAD_GUARD_MS = 5000

const dirtySources = new Set()

let swRegistration = null
let lastCheckAt = 0
let initialized = false

export const pwaUpdateState = reactive({
    updateAvailable: false,
    isFormDirty: false,
    isReloading: false,
})

function canReloadSafely() {
    if (pwaUpdateState.isReloading) {
        return false
    }

    try {
        const lastReload = Number(sessionStorage.getItem(RELOAD_GUARD_KEY) || 0)
        if (Date.now() - lastReload < RELOAD_GUARD_MS) {
            return false
        }
    } catch {
        // Ignore storage access errors in restricted webviews
    }

    return true
}

function performReload() {
    if (!canReloadSafely()) {
        return
    }

    pwaUpdateState.isReloading = true

    try {
        sessionStorage.setItem(RELOAD_GUARD_KEY, String(Date.now()))
    } catch {
        // Ignore storage access errors
    }

    window.location.reload()
}

export function applyPwaUpdate() {
    const waitingWorker = swRegistration?.waiting

    if (waitingWorker) {
        waitingWorker.postMessage({ type: 'SKIP_WAITING' })
        return
    }

    performReload()
}

export function markFormDirty(sourceKey, dirty) {
    if (dirty) {
        dirtySources.add(sourceKey)
    } else {
        dirtySources.delete(sourceKey)
    }

    pwaUpdateState.isFormDirty = dirtySources.size > 0

    if (!pwaUpdateState.isFormDirty && pwaUpdateState.updateAvailable) {
        applyPwaUpdate()
    }
}

function handleUpdateReady(worker) {
    if (!worker) {
        return
    }

    pwaUpdateState.updateAvailable = true

    if (!pwaUpdateState.isFormDirty) {
        worker.postMessage({ type: 'SKIP_WAITING' })
    }
}

async function checkForUpdate(force = false) {
    if (!swRegistration || !navigator.onLine) {
        return
    }

    const now = Date.now()
    if (!force && now - lastCheckAt < UPDATE_CHECK_COOLDOWN_MS) {
        return
    }

    lastCheckAt = now

    try {
        await swRegistration.update()
    } catch {
        // Ignore transient network errors when checking for SW updates
    }
}

async function cleanupLegacyRegistrations() {
    try {
        const registrations = await navigator.serviceWorker.getRegistrations()
        await Promise.all(
            registrations
                .filter(reg => reg.active?.scriptURL?.endsWith('/build/sw.js'))
                .map(reg => reg.unregister())
        )
    } catch {
        // Ignore cleanup errors
    }
}

export function initPwaUpdater() {
    if (initialized || typeof window === 'undefined') {
        return
    }

    initialized = true

    // Handle Vite dynamic-import chunk errors after a new deployment
    window.addEventListener('vite:preloadError', event => {
        if (!navigator.onLine) {
            return
        }

        event.preventDefault()
        pwaUpdateState.updateAvailable = true

        if (!pwaUpdateState.isFormDirty) {
            performReload()
        }
    })

    if (import.meta.env.DEV || !('serviceWorker' in navigator)) {
        return
    }

    navigator.serviceWorker.addEventListener('controllerchange', () => {
        if (!pwaUpdateState.isFormDirty) {
            performReload()
        } else {
            pwaUpdateState.updateAvailable = true
        }
    })

    const register = async () => {
        await cleanupLegacyRegistrations()

        try {
            swRegistration = await navigator.serviceWorker.register('/sw.js', {
                scope: '/',
                updateViaCache: 'none',
            })

            if (swRegistration.waiting && navigator.serviceWorker.controller) {
                handleUpdateReady(swRegistration.waiting)
            }

            swRegistration.addEventListener('updatefound', () => {
                const newWorker = swRegistration.installing
                if (!newWorker) {
                    return
                }

                newWorker.addEventListener('statechange', () => {
                    if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                        handleUpdateReady(newWorker)
                    }
                })
            })

            // Initial check right after registration
            checkForUpdate(true)
        } catch {
            // Ignore registration errors in unsupported environments
        }
    }

    if (document.readyState === 'complete') {
        register()
    } else {
        window.addEventListener('load', register, { once: true })
    }

    // Resume from background (Android WebAPK & iOS standalone PWA)
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            checkForUpdate()
        }
    })

    // iOS Safari bfcache / standalone wake-up
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            checkForUpdate()
        }
    })

    // Reconnected to network
    window.addEventListener('online', () => {
        checkForUpdate()
    })

    // Inertia SPA navigation (throttled)
    router.on('navigate', () => {
        checkForUpdate()
    })

    // Periodic background check for long-lived tabs
    setInterval(() => {
        if (document.visibilityState === 'visible') {
            checkForUpdate()
        }
    }, PERIODIC_CHECK_INTERVAL_MS)
}
