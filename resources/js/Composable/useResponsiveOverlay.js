import { computed, onBeforeUnmount, ref, unref, watch } from 'vue'
import { hasOverlayAbove, pushOverlay, removeOverlay } from '@/Support/overlay-history'

const MOBILE_MEDIA_QUERY = '(max-width: 639px)'

// Singleton responsive flag backed by a single matchMedia listener
const sharedIsMobile = ref(false)
let mediaQueryList = null
let mediaQueryInitialized = false

const syncIsMobile = () => {
    if (typeof window === 'undefined') return
    if (mediaQueryList) {
        sharedIsMobile.value = mediaQueryList.matches
    } else {
        sharedIsMobile.value = window.innerWidth < 640
    }
}

const ensureMediaQuery = () => {
    if (mediaQueryInitialized || typeof window === 'undefined') return
    mediaQueryInitialized = true
    if (window.matchMedia) {
        mediaQueryList = window.matchMedia(MOBILE_MEDIA_QUERY)
        sharedIsMobile.value = mediaQueryList.matches
        if (mediaQueryList.addEventListener) {
            mediaQueryList.addEventListener('change', syncIsMobile)
        } else if (mediaQueryList.addListener) {
            mediaQueryList.addListener(syncIsMobile)
        }
    } else {
        sharedIsMobile.value = window.innerWidth < 640
        window.addEventListener('resize', syncIsMobile)
    }
}

/**
 * Shared reactive mobile breakpoint detector (`< 640px`, matching Tailwind `sm`).
 */
export function useIsMobile() {
    ensureMediaQuery()
    return sharedIsMobile
}

// Reference-counted body scroll lock so nested overlays (e.g. outlet bottom sheet
// opened above the mobile sidebar) do not prematurely unlock scrolling on close.
let scrollLockCount = 0
let previousBodyOverflow = null

export function acquireBodyScrollLock() {
    if (typeof document === 'undefined') return
    if (scrollLockCount === 0) {
        previousBodyOverflow = document.body.style.overflow
        document.body.style.overflow = 'hidden'
    }
    scrollLockCount += 1
}

export function releaseBodyScrollLock() {
    if (typeof document === 'undefined' || scrollLockCount === 0) return
    scrollLockCount -= 1
    if (scrollLockCount === 0) {
        document.body.style.overflow = previousBodyOverflow ?? ''
        previousBodyOverflow = null
    }
}

/**
 * Coordinates ref-counted scroll lock, overlay-history Back interception, and
 * capture-phase Escape dismissal for sidebars and responsive top-bar dialogs.
 */
export function useOverlayLifecycle(options = {}) {
    const {
        id = Symbol('responsive-overlay'),
        isOpen,
        enabled = true,
        lockScroll = null,
        historyEnabled = null,
        escapeEnabled = null,
        onClose = () => {},
        restoreFocus = null,
    } = options

    const isOpenRef = computed(() => Boolean(unref(isOpen)))
    const isScrollLockedRef = computed(() =>
        isOpenRef.value && Boolean(unref(lockScroll === null ? enabled : lockScroll))
    )
    const isHistoryActiveRef = computed(() =>
        isOpenRef.value && Boolean(unref(historyEnabled === null ? enabled : historyEnabled))
    )
    const isEscapeActiveRef = computed(() =>
        isOpenRef.value && Boolean(unref(escapeEnabled === null ? enabled : escapeEnabled))
    )

    let holdingScrollLock = false
    let registeredInHistory = false
    let listeningKeydown = false

    const setScrollLock = active => {
        if (active && !holdingScrollLock) {
            holdingScrollLock = true
            acquireBodyScrollLock()
        } else if (!active && holdingScrollLock) {
            holdingScrollLock = false
            releaseBodyScrollLock()
        }
    }

    const setHistoryRegistration = active => {
        if (active && !registeredInHistory) {
            registeredInHistory = true
            pushOverlay({
                id,
                onBack: () => {
                    onClose({ restoreFocus: false, fromHistory: true })
                    return true
                },
                onForceReset: () => {
                    registeredInHistory = false
                    onClose({ restoreFocus: false, fromHistory: true })
                },
            })
        } else if (!active && registeredInHistory) {
            registeredInHistory = false
            removeOverlay(id)
        }
    }

    const handleKeyDown = event => {
        if (!isEscapeActiveRef.value || event.key !== 'Escape') return
        if (registeredInHistory && hasOverlayAbove(id)) return

        event.preventDefault()
        event.stopImmediatePropagation()
        onClose({ restoreFocus: true, fromEscape: true })
        if (typeof restoreFocus === 'function') {
            restoreFocus()
        }
    }

    const setKeydownListener = active => {
        if (typeof window === 'undefined') return
        if (active && !listeningKeydown) {
            listeningKeydown = true
            window.addEventListener('keydown', handleKeyDown, true)
        } else if (!active && listeningKeydown) {
            listeningKeydown = false
            window.removeEventListener('keydown', handleKeyDown, true)
        }
    }

    watch(isScrollLockedRef, setScrollLock, { immediate: true })
    watch(isHistoryActiveRef, setHistoryRegistration, { immediate: true })
    watch(isEscapeActiveRef, setKeydownListener, { immediate: true })

    onBeforeUnmount(() => {
        setScrollLock(false)
        setHistoryRegistration(false)
        setKeydownListener(false)
    })

    return {
        overlayId: id,
    }
}
