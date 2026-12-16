import { router } from '@inertiajs/vue3'

const MARKER_KEY = '__solluOverlayDepth'

let initialized = false
/** @type {Array<{ id: symbol | string, onBack: () => boolean | void, onForceReset?: () => void }>} */
let stack = []
let syntheticDepth = 0
let pendingPopDelta = 0
let flushTimer = null
let absorbingPop = false
let savedFreshState = null
let baseHref = null

const isBrowser = () => typeof window !== 'undefined'

const cloneSerializableState = state => {
    if (!state || typeof state !== 'object') {
        return {}
    }

    try {
        return { ...state }
    } catch {
        return {}
    }
}

const stripOverlayMeta = state => {
    const clean = cloneSerializableState(state)
    delete clean[MARKER_KEY]
    return clean
}

const writeState = (method, state, url) => {
    if (!isBrowser()) return false
    try {
        window.history[method](state, '', url ?? window.location.href)
        return true
    } catch {
        return false
    }
}

const pushSyntheticEntry = depth => {
    const nextState = {
        ...stripOverlayMeta(window.history.state),
        [MARKER_KEY]: depth,
    }
    writeState('pushState', nextState, window.location.href)
}

const stampCurrentEntry = depth => {
    const base = stripOverlayMeta(window.history.state)
    const nextState = depth > 0 ? { ...base, [MARKER_KEY]: depth } : base
    writeState('replaceState', nextState, window.location.href)
}

const clearFlushTimer = () => {
    if (flushTimer !== null) {
        window.clearTimeout(flushTimer)
        flushTimer = null
    }
}

const flushPendingHistory = () => {
    flushTimer = null
    if (!isBrowser() || pendingPopDelta <= 0) {
        pendingPopDelta = 0
        return
    }

    const delta = Math.min(pendingPopDelta, syntheticDepth)
    pendingPopDelta = 0

    if (delta <= 0) {
        return
    }

    // Preserve the latest Inertia state so popping back to an older base entry
    // does not leave stale page props in window.history.state.
    savedFreshState = stripOverlayMeta(window.history.state)
    syntheticDepth = Math.max(0, syntheticDepth - delta)
    if (stack.length === 0) {
        baseHref = null
    }

    absorbingPop = true
    window.history.go(-delta)
}

const scheduleFlush = () => {
    if (!isBrowser() || flushTimer !== null) return
    // Wait one macrotask so sibling Vue watchers (e.g. closing drawer + opening modal
    // in the same tick) coalesce into a single net history operation.
    flushTimer = window.setTimeout(flushPendingHistory, 0)
}

const resetAllOverlaysForNavigation = () => {
    clearFlushTimer()
    pendingPopDelta = 0
    absorbingPop = false
    savedFreshState = null
    syntheticDepth = 0
    baseHref = null

    if (stack.length === 0) return

    const toReset = [...stack].reverse()
    stack = []
    for (const layer of toReset) {
        if (typeof layer.onForceReset === 'function') {
            layer.onForceReset()
        }
    }
}

const handlePopState = event => {
    if (!isBrowser()) return

    // Absorb programmatic history.go(-delta) triggered by overlay close actions
    if (absorbingPop) {
        event.stopImmediatePropagation()
        absorbingPop = false

        const restored = savedFreshState
        savedFreshState = null

        if (restored !== null) {
            if (syntheticDepth > 0) {
                writeState(
                    'replaceState',
                    { ...restored, [MARKER_KEY]: syntheticDepth },
                    window.location.href
                )
            } else {
                writeState('replaceState', restored, window.location.href)
            }
        }
        return
    }

    // If a programmatic close was scheduled but user hit Back first, consume it silently
    if (pendingPopDelta > 0) {
        event.stopImmediatePropagation()
        pendingPopDelta = Math.max(0, pendingPopDelta - 1)
        syntheticDepth = Math.max(0, syntheticDepth - 1)
        if (pendingPopDelta === 0) {
            clearFlushTimer()
        }
        if (stack.length === 0 && syntheticDepth === 0) {
            baseHref = null
        }
        return
    }

    // No active overlay -> let Inertia handle normal browser navigation
    if (stack.length === 0) {
        return
    }

    // Intercept Back before Inertia's bubble-phase popstate handler so the main page never remounts
    event.stopImmediatePropagation()
    syntheticDepth = Math.max(0, syntheticDepth - 1)

    const top = stack[stack.length - 1]
    let refused = false

    if (typeof top.onBack === 'function') {
        const result = top.onBack()
        if (result === false) {
            refused = true
        }
    }

    if (refused) {
        syntheticDepth += 1
        pushSyntheticEntry(syntheticDepth)
        return
    }

    // Remove the closed top overlay without scheduling another history.go(-1)
    const idx = stack.lastIndexOf(top)
    if (idx !== -1) {
        stack.splice(idx, 1)
    }

    if (stack.length === 0) {
        baseHref = null
    }
}

const handleInertiaSuccess = event => {
    if (!isBrowser() || stack.length === 0 || syntheticDepth <= 0) return

    const pageUrl = event?.detail?.page?.url
    if (!pageUrl) return

    let resolvedHref = ''
    try {
        resolvedHref = new URL(pageUrl, window.location.origin).href
    } catch {
        return
    }

    // Same-URL reload/redirect uses Inertia replaceState, which drops our marker.
    if (baseHref && resolvedHref === baseHref) {
        stampCurrentEntry(syntheticDepth)
    }
}

const handleInertiaNavigate = () => {
    if (!isBrowser()) return
    resetAllOverlaysForNavigation()
}

/**
 * Register global capture-phase popstate listener and Inertia navigation hooks.
 * Safe to call multiple times (idempotent).
 */
export function initOverlayHistory() {
    if (!isBrowser() || initialized) return
    initialized = true

    window.addEventListener('popstate', handlePopState, true)
    router.on('success', handleInertiaSuccess)
    router.on('navigate', handleInertiaNavigate)
}

/**
 * Push a new overlay layer (PopUpPage drawer or dismissible Modal) onto the LIFO stack.
 * @param {{ id: symbol | string, onBack: () => boolean | void, onForceReset?: () => void }} layer
 */
export function pushOverlay(layer) {
    if (!isBrowser() || !layer?.id) return
    if (!initialized) {
        initOverlayHistory()
    }

    if (stack.some(item => item.id === layer.id)) {
        return
    }

    if (stack.length === 0) {
        baseHref = window.location.href
    }

    stack.push(layer)

    // Reuse pending popped synthetic entry when swapping overlays in the same tick
    if (pendingPopDelta > 0) {
        pendingPopDelta -= 1
        if (pendingPopDelta === 0) {
            clearFlushTimer()
        }
        return
    }

    syntheticDepth += 1
    pushSyntheticEntry(syntheticDepth)
}

/**
 * Remove an overlay layer when closed programmatically (button, backdrop, Escape, submit success).
 * @param {symbol | string} id
 */
export function removeOverlay(id) {
    if (!isBrowser() || !id) return

    const idx = stack.findIndex(item => item.id === id)
    if (idx === -1) {
        return
    }

    stack.splice(idx, 1)

    if (syntheticDepth > pendingPopDelta) {
        pendingPopDelta += 1
        scheduleFlush()
    }
}

/**
 * Check whether another overlay sits above the given layer id in the LIFO stack.
 * @param {symbol | string} id
 * @returns {boolean}
 */
export function hasOverlayAbove(id) {
    const idx = stack.findIndex(item => item.id === id)
    if (idx === -1) return stack.length > 0
    return idx < stack.length - 1
}

/**
 * Check whether any overlay is currently registered in the stack.
 * @returns {boolean}
 */
export function hasAnyOverlay() {
    return stack.length > 0
}
