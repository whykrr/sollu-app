import { ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { computePosition, autoUpdate, offset, flip, shift, size } from '@floating-ui/dom'

const resolveValue = val => (typeof val === 'function' ? val() : val)

export function useFloatingDropdown(options = {}) {
    const {
        placement = 'bottom-start',
        offset: offsetDistance = 4,
        matchTriggerWidth = false,
        minWidth = 0,
        maxWidth = null,
        onOpen = null,
        onClose = null,
    } = options

    const isOpen = ref(false)
    const isMobile = ref(false)
    const triggerRef = ref(null)
    const menuRef = ref(null)
    const floatingStyle = ref({
        position: 'fixed',
        top: '0px',
        left: '0px',
    })
    const mobileSheetStyle = ref({
        maxHeight: '85vh',
        bottom: '0px',
    })

    let cleanupAutoUpdate = null
    let mediaQuery = null
    let previousBodyOverflow = null

    const registerMenu = el => {
        menuRef.value = el
    }

    const shouldAutoFocusSearch = () => {
        if (isMobile.value) return false
        if (typeof window === 'undefined') return true
        if (window.matchMedia?.('(pointer: coarse)')?.matches) return false
        return true
    }

    const updateMobileFlag = () => {
        if (typeof window === 'undefined') return
        isMobile.value = window.innerWidth < 640
    }

    const updateMobileViewport = () => {
        if (typeof window === 'undefined' || !isMobile.value) return
        const vv = window.visualViewport
        if (vv) {
            const keyboardOffset = Math.max(0, window.innerHeight - vv.height - vv.offsetTop)
            const maxSheetHeight = Math.max(220, Math.floor(vv.height * 0.85))
            mobileSheetStyle.value = {
                maxHeight: `${maxSheetHeight}px`,
                bottom: `${keyboardOffset}px`,
            }
        } else {
            mobileSheetStyle.value = {
                maxHeight: '85vh',
                bottom: '0px',
            }
        }
    }

    const lockBodyScroll = () => {
        if (typeof document === 'undefined') return
        if (previousBodyOverflow === null) {
            previousBodyOverflow = document.body.style.overflow
        }
        document.body.style.overflow = 'hidden'
    }

    const unlockBodyScroll = () => {
        if (typeof document === 'undefined') return
        if (previousBodyOverflow !== null) {
            document.body.style.overflow = previousBodyOverflow
            previousBodyOverflow = null
        }
    }

    const updatePosition = async () => {
        const triggerEl = triggerRef.value
        const menuEl = menuRef.value
        if (!triggerEl || !menuEl || isMobile.value || !isOpen.value) return

        const resolvedPlacement = resolveValue(placement) || 'bottom-start'
        const resolvedOffset = resolveValue(offsetDistance) ?? 4
        const resolvedMinWidth = resolveValue(minWidth) || 0
        const resolvedMaxWidth = resolveValue(maxWidth)

        let computedWidth = null
        let computedMinWidth = null
        let computedMaxWidth = null
        let computedMaxHeight = null

        const { x, y } = await computePosition(triggerEl, menuEl, {
            strategy: 'fixed',
            placement: resolvedPlacement,
            middleware: [
                offset(resolvedOffset),
                flip({ padding: 8 }),
                shift({ padding: 8 }),
                size({
                    padding: 8,
                    apply({ rects, availableWidth, availableHeight }) {
                        if (matchTriggerWidth) {
                            const target = Math.min(
                                Math.max(rects.reference.width, resolvedMinWidth),
                                availableWidth
                            )
                            computedWidth = `${target}px`
                        } else if (resolvedMinWidth > 0) {
                            computedMinWidth = `${Math.min(resolvedMinWidth, availableWidth)}px`
                        }

                        computedMaxWidth = resolvedMaxWidth
                            ? `${Math.min(resolvedMaxWidth, availableWidth)}px`
                            : `${availableWidth}px`

                        computedMaxHeight = `${Math.max(140, Math.floor(availableHeight - 4))}px`
                    },
                }),
            ],
        })

        // Guard against stale async completion after close
        if (!isOpen.value || isMobile.value) return

        const nextStyle = {
            position: 'fixed',
            left: `${Math.round(x)}px`,
            top: `${Math.round(y)}px`,
        }
        if (computedWidth) nextStyle.width = computedWidth
        if (computedMinWidth) nextStyle.minWidth = computedMinWidth
        if (computedMaxWidth) nextStyle.maxWidth = computedMaxWidth
        if (computedMaxHeight) nextStyle.maxHeight = computedMaxHeight

        floatingStyle.value = nextStyle
    }

    const stopAutoUpdate = () => {
        if (cleanupAutoUpdate) {
            cleanupAutoUpdate()
            cleanupAutoUpdate = null
        }
    }

    const startAutoUpdate = () => {
        stopAutoUpdate()
        if (!triggerRef.value || !menuRef.value || isMobile.value || !isOpen.value) return
        cleanupAutoUpdate = autoUpdate(
            triggerRef.value,
            menuRef.value,
            () => {
                updatePosition()
            },
            { layoutShift: false }
        )
    }

    const open = () => {
        if (isOpen.value) return
        isOpen.value = true
        if (typeof onOpen === 'function') {
            onOpen()
        }
    }

    const close = (opts = {}) => {
        const restoreFocus = Boolean(opts?.restoreFocus)
        if (!isOpen.value) return
        isOpen.value = false
        stopAutoUpdate()
        unlockBodyScroll()
        if (typeof onClose === 'function') {
            onClose()
        }
        if (restoreFocus) {
            nextTick(() => {
                triggerRef.value?.focus?.({ preventScroll: true })
            })
        }
    }

    const toggle = () => {
        if (isOpen.value) {
            close()
        } else {
            open()
        }
    }

    const handleClickOutside = event => {
        if (!isOpen.value || isMobile.value) return
        const target = event.target
        if (
            triggerRef.value &&
            !triggerRef.value.contains(target) &&
            menuRef.value &&
            !menuRef.value.contains(target)
        ) {
            close()
        }
    }

    const handleKeyDown = event => {
        if (!isOpen.value) return
        if (event.key === 'Escape') {
            event.preventDefault()
            event.stopImmediatePropagation()
            close({ restoreFocus: true })
        }
    }

    watch(
        [isOpen, isMobile, triggerRef, menuRef],
        async ([openVal, mobileVal, triggerEl, menuEl]) => {
            stopAutoUpdate()
            if (!openVal) {
                unlockBodyScroll()
                return
            }

            if (mobileVal) {
                lockBodyScroll()
                updateMobileViewport()
                return
            }

            unlockBodyScroll()
            if (triggerEl && menuEl) {
                await nextTick()
                startAutoUpdate()
            }
        },
        { flush: 'post' }
    )

    onMounted(() => {
        updateMobileFlag()
        if (typeof window !== 'undefined' && window.matchMedia) {
            mediaQuery = window.matchMedia('(max-width: 639px)')
            mediaQuery.addEventListener?.('change', updateMobileFlag)
        }
        window.addEventListener('resize', updateMobileFlag)
        window.visualViewport?.addEventListener('resize', updateMobileViewport)
        window.visualViewport?.addEventListener('scroll', updateMobileViewport)
        document.addEventListener('click', handleClickOutside)
        window.addEventListener('keydown', handleKeyDown, { capture: true })
    })

    onBeforeUnmount(() => {
        stopAutoUpdate()
        unlockBodyScroll()
        mediaQuery?.removeEventListener?.('change', updateMobileFlag)
        window.removeEventListener('resize', updateMobileFlag)
        window.visualViewport?.removeEventListener('resize', updateMobileViewport)
        window.visualViewport?.removeEventListener('scroll', updateMobileViewport)
        document.removeEventListener('click', handleClickOutside)
        window.removeEventListener('keydown', handleKeyDown, { capture: true })
    })

    return {
        isOpen,
        isMobile,
        triggerRef,
        menuRef,
        registerMenu,
        floatingStyle,
        mobileSheetStyle,
        shouldAutoFocusSearch,
        updatePosition,
        open,
        close,
        toggle,
    }
}
