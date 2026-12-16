import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'

/**
 * Shared keyboard navigation & ARIA active-descendant controller for
 * Floating UI / Bottom Sheet dropdowns (DropdownField, SearchableDropdownField,
 * AsyncSelectField, FilterDropdown).
 */
export function useDropdownKeyboard(options = {}) {
    const {
        isOpen,
        items,
        getMenuEl = () => null,
        isItemDisabled = item => Boolean(item?.disabled),
        isItemSelected = () => false,
        getItemLabel = item => String(item?.label ?? item?.name ?? ''),
        onSelect = () => {},
        onClose = () => {},
        onEnterFallback = null,
        idPrefix = 'dd-opt',
        typeahead = false,
        defaultToFirstEnabled = true,
        allowSelectDisabled = false,
    } = options

    const activeIndex = ref(-1)
    let typeaheadBuffer = ''
    let typeaheadTimer = null

    const getItems = () => {
        const list = typeof items === 'function' ? items() : items?.value
        return Array.isArray(list) ? list : []
    }

    const canHighlight = (item, idx) => {
        if (!item) return false
        if (allowSelectDisabled) return true
        return !isItemDisabled(item, idx)
    }

    const findFirstEnabledIndex = () => {
        const list = getItems()
        return list.findIndex((item, idx) => canHighlight(item, idx))
    }

    const findLastEnabledIndex = () => {
        const list = getItems()
        for (let i = list.length - 1; i >= 0; i--) {
            if (canHighlight(list[i], i)) return i
        }
        return -1
    }

    const findSelectedEnabledIndex = () => {
        const list = getItems()
        return list.findIndex((item, idx) => canHighlight(item, idx) && isItemSelected(item, idx))
    }

    const resetActiveIndex = (preferSelected = true) => {
        if (preferSelected) {
            const selectedIdx = findSelectedEnabledIndex()
            if (selectedIdx >= 0) {
                activeIndex.value = selectedIdx
                return
            }
        }
        activeIndex.value = defaultToFirstEnabled ? findFirstEnabledIndex() : -1
    }

    const scrollActiveIntoView = () => {
        nextTick(() => {
            if (activeIndex.value < 0) return
            const menuEl = getMenuEl?.()
            if (!menuEl) return
            const optionEl = menuEl.querySelector(`[data-option-index="${activeIndex.value}"]`)
            if (optionEl && typeof optionEl.scrollIntoView === 'function') {
                optionEl.scrollIntoView({ block: 'nearest' })
            }
        })
    }

    const moveActive = step => {
        const list = getItems()
        if (list.length === 0) {
            activeIndex.value = -1
            return
        }

        const total = list.length
        let cursor = activeIndex.value

        if (cursor < 0 || cursor >= total) {
            cursor = step > 0 ? -1 : total
        }

        for (let i = 0; i < total; i++) {
            cursor = (cursor + step + total) % total
            if (canHighlight(list[cursor], cursor)) {
                activeIndex.value = cursor
                scrollActiveIntoView()
                return
            }
        }

        activeIndex.value = -1
    }

    const setActiveIndex = index => {
        const list = getItems()
        if (index < 0 || index >= list.length) {
            activeIndex.value = -1
            return
        }
        if (canHighlight(list[index], index)) {
            activeIndex.value = index
        }
    }

    const selectActive = (viaKeyboard = true) => {
        const list = getItems()
        if (activeIndex.value >= 0 && activeIndex.value < list.length) {
            const item = list[activeIndex.value]
            if (item && (allowSelectDisabled || !isItemDisabled(item, activeIndex.value))) {
                onSelect(item, activeIndex.value, { viaKeyboard })
                return true
            }
        }
        if (typeof onEnterFallback === 'function') {
            return Boolean(onEnterFallback())
        }
        return false
    }

    const clearTypeahead = () => {
        if (typeaheadTimer) {
            clearTimeout(typeaheadTimer)
            typeaheadTimer = null
        }
        typeaheadBuffer = ''
    }

    const handleTypeahead = char => {
        const list = getItems()
        if (list.length === 0) return

        typeaheadBuffer += char.toLowerCase()
        if (typeaheadTimer) clearTimeout(typeaheadTimer)
        typeaheadTimer = setTimeout(() => {
            typeaheadBuffer = ''
            typeaheadTimer = null
        }, 500)

        const startIdx = Math.max(0, activeIndex.value)
        for (let offset = 0; offset < list.length; offset++) {
            const idx = (startIdx + offset) % list.length
            const item = list[idx]
            if (!canHighlight(item, idx)) continue
            const label = String(getItemLabel(item) || '').toLowerCase()
            if (label.startsWith(typeaheadBuffer)) {
                activeIndex.value = idx
                scrollActiveIntoView()
                return
            }
        }
    }

    const getOptionId = index => `${idPrefix}-opt-${index}`

    const activeDescendantId = computed(() => {
        if (!isOpen?.value || activeIndex.value < 0) return undefined
        return getOptionId(activeIndex.value)
    })

    const handleKeydown = event => {
        if (!isOpen?.value || event.isComposing) return false

        const key = event.key

        if (key === 'ArrowDown') {
            event.preventDefault()
            event.stopPropagation()
            moveActive(1)
            return true
        }

        if (key === 'ArrowUp') {
            event.preventDefault()
            event.stopPropagation()
            moveActive(-1)
            return true
        }

        if (key === 'Home') {
            const isTextInput = event.target?.tagName === 'INPUT'
            if (!isTextInput) {
                event.preventDefault()
                event.stopPropagation()
                const firstIdx = findFirstEnabledIndex()
                if (firstIdx >= 0) {
                    activeIndex.value = firstIdx
                    scrollActiveIntoView()
                }
                return true
            }
            return false
        }

        if (key === 'End') {
            const isTextInput = event.target?.tagName === 'INPUT'
            if (!isTextInput) {
                event.preventDefault()
                event.stopPropagation()
                const lastIdx = findLastEnabledIndex()
                if (lastIdx >= 0) {
                    activeIndex.value = lastIdx
                    scrollActiveIntoView()
                }
                return true
            }
            return false
        }

        if (key === 'Enter') {
            event.preventDefault()
            event.stopPropagation()
            selectActive(true)
            return true
        }

        if (key === 'Escape') {
            event.preventDefault()
            event.stopImmediatePropagation()
            onClose({ restoreFocus: true })
            return true
        }

        if (
            typeahead &&
            key.length === 1 &&
            !event.ctrlKey &&
            !event.metaKey &&
            !event.altKey &&
            event.target?.tagName !== 'INPUT'
        ) {
            handleTypeahead(key)
            return true
        }

        return false
    }

    // Reset activeIndex whenever dropdown opens or closes
    if (isOpen) {
        watch(
            isOpen,
            openVal => {
                if (openVal) {
                    resetActiveIndex(true)
                    scrollActiveIntoView()
                } else {
                    activeIndex.value = -1
                    clearTypeahead()
                }
            },
            { flush: 'post' }
        )
    }

    // Keep activeIndex valid when filtered/async options change while open
    watch(
        () => getItems(),
        () => {
            if (!isOpen?.value) return
            resetActiveIndex(false)
        }
    )

    onBeforeUnmount(() => {
        clearTypeahead()
    })

    return {
        activeIndex,
        activeDescendantId,
        getOptionId,
        setActiveIndex,
        resetActiveIndex,
        moveActive,
        selectActive,
        handleKeydown,
    }
}
