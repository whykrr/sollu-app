import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'

const EDITABLE_SELECTOR = [
    'input:not([type="hidden"]):not([disabled]):not([tabindex="-1"])',
    'textarea:not([disabled]):not([tabindex="-1"])',
    'button[data-dropdown-trigger]:not([disabled]):not([tabindex="-1"])',
    'select:not([disabled]):not([tabindex="-1"])',
].join(', ')

const isVisibleElement = el => {
    if (!el) return false
    return el.offsetParent !== null || el.getClientRects().length > 0
}

const isCoarsePointer = () => {
    if (typeof window === 'undefined') return false
    if (window.innerWidth < 640) return true
    return Boolean(window.matchMedia?.('(pointer: coarse)')?.matches)
}

/**
 * ERP / Spreadsheet keyboard navigation & active-row context tracker
 * for DrawerTableContainer forms.
 *
 * Conventions:
 * - Data rows: <tr data-nav-row="0">, <tr data-nav-row="1">, ...
 * - Inline add row: <tr data-nav-row="add">
 * - Non-navigable helper/delete buttons: tabindex="-1"
 * - Dropdown triggers: [data-dropdown-trigger] (automatically set by DropdownField, SearchableDropdownField, AsyncSelectField)
 */
export function useTableKeyboardNav(options = {}) {
    const {
        getRowContext = null,
        onLastRowEnter = null,
        onRequestDeleteRow = null,
        autoOpenAddRowOnEnter = true,
        highlightDurationMs = 950,
    } = options

    const tableBodyRef = ref(null)
    const activeRowIndex = ref(null)
    const highlightedRowIndex = ref(null)
    let highlightTimer = null
    let focusOutTimer = null

    const activeRowContext = computed(() => {
        if (activeRowIndex.value === null || typeof getRowContext !== 'function') {
            return null
        }
        return getRowContext(activeRowIndex.value) || null
    })

    const getRowEl = rowKey => {
        if (!tableBodyRef.value) return null
        return tableBodyRef.value.querySelector(`tr[data-nav-row="${rowKey}"]`)
    }

    const getDataRows = () => {
        if (!tableBodyRef.value) return []
        return Array.from(tableBodyRef.value.querySelectorAll('tr[data-nav-row]')).filter(
            row => row.dataset.navRow !== 'add'
        )
    }

    const getRowEditables = rowEl => {
        if (!rowEl) return []
        return Array.from(rowEl.querySelectorAll(EDITABLE_SELECTOR)).filter(isVisibleElement)
    }

    const scrollCellIntoView = el => {
        if (!el || typeof el.closest !== 'function') return
        const scrollContainer = el.closest('[data-drawer-table-scroll]')
        if (!scrollContainer) return

        const containerRect = scrollContainer.getBoundingClientRect()
        const elRect = el.getBoundingClientRect()

        // Account for sticky first column on tablet/desktop (>= 640px)
        let stickyOffset = 0
        const isDesktopOrTablet = typeof window !== 'undefined' && window.innerWidth >= 640
        if (isDesktopOrTablet && !el.closest('.table-sticky-col')) {
            const row = el.closest('tr')
            const stickyCell = row?.querySelector('.table-sticky-col')
            if (stickyCell) {
                stickyOffset = stickyCell.getBoundingClientRect().width
            }
        }

        const padding = 12
        if (elRect.left < containerRect.left + stickyOffset + padding) {
            scrollContainer.scrollLeft -= containerRect.left + stickyOffset + padding - elRect.left
        } else if (elRect.right > containerRect.right - padding) {
            scrollContainer.scrollLeft += elRect.right - (containerRect.right - padding)
        }
    }

    const focusElement = (el, { selectText = false } = {}) => {
        if (!el || typeof el.focus !== 'function') return false
        el.focus({ preventScroll: true })
        scrollCellIntoView(el)
        if (typeof el.scrollIntoView === 'function') {
            el.scrollIntoView({ block: 'nearest', inline: 'nearest' })
        }
        if (selectText && el.tagName === 'INPUT' && typeof el.select === 'function') {
            try {
                el.select()
            } catch {
                // Ignore inputs that don't support select()
            }
        }
        return true
    }

    const triggerRowHighlight = rowIndex => {
        if (highlightTimer) {
            clearTimeout(highlightTimer)
        }
        highlightedRowIndex.value = rowIndex
        highlightTimer = setTimeout(() => {
            highlightedRowIndex.value = null
            highlightTimer = null
        }, highlightDurationMs)
    }

    const focusAddRow = ({ open = false } = {}) => {
        const addRowEl = getRowEl('add')
        if (!addRowEl) return false
        const editables = getRowEditables(addRowEl)
        const trigger = editables[0]
        if (!trigger) return false

        focusElement(trigger)
        if (open && autoOpenAddRowOnEnter && !isCoarsePointer()) {
            // Trigger click only if dropdown isn't already open
            if (trigger.getAttribute('aria-expanded') !== 'true') {
                trigger.click()
            }
        }
        return true
    }

    const focusRowInput = (rowIndex, fieldIndex = 0, { highlight = false } = {}) => {
        nextTick(() => {
            const rowEl = getRowEl(String(rowIndex))
            if (!rowEl) return
            const editables = getRowEditables(rowEl)
            if (editables.length === 0) return
            const safeIdx = Math.max(0, Math.min(fieldIndex, editables.length - 1))
            const target = editables[safeIdx]
            focusElement(target, { selectText: true })
            activeRowIndex.value = Number(rowIndex)
            if (highlight) {
                triggerRowHighlight(Number(rowIndex))
            }
        })
    }

    const focusRowFirstInput = (rowIndex, opts = {}) => focusRowInput(rowIndex, 0, opts)

    const focusRowByDuplicate = (rowIndex, fieldIndex = 0) => {
        focusRowInput(rowIndex, fieldIndex, { highlight: true })
    }

    const moveRelativeFromElement = (currentEl, delta = 1) => {
        const currentRow = currentEl?.closest?.('tr[data-nav-row]')
        if (!currentRow) return false

        const rowKey = currentRow.dataset.navRow
        const editables = getRowEditables(currentRow)
        const pos = editables.indexOf(currentEl)

        if (pos === -1) return false

        const nextPos = pos + delta

        // Inside same row
        if (nextPos >= 0 && nextPos < editables.length) {
            return focusElement(editables[nextPos], { selectText: true })
        }

        // Cross row navigation
        const dataRows = getDataRows()
        if (rowKey === 'add') {
            if (delta < 0 && dataRows.length > 0) {
                const prevRow = dataRows[dataRows.length - 1]
                const prevEditables = getRowEditables(prevRow)
                return focusElement(prevEditables[prevEditables.length - 1], { selectText: true })
            }
            return false
        }

        const currentRowIdx = dataRows.indexOf(currentRow)
        if (currentRowIdx === -1) return false

        if (delta > 0) {
            if (currentRowIdx < dataRows.length - 1) {
                const nextRow = dataRows[currentRowIdx + 1]
                const nextEditables = getRowEditables(nextRow)
                return focusElement(nextEditables[0], { selectText: true })
            }
            // Last editable of last data row
            if (typeof onLastRowEnter === 'function') {
                onLastRowEnter(currentRowIdx)
                return true
            }
            return focusAddRow({ open: true })
        }

        if (delta < 0 && currentRowIdx > 0) {
            const prevRow = dataRows[currentRowIdx - 1]
            const prevEditables = getRowEditables(prevRow)
            return focusElement(prevEditables[prevEditables.length - 1], { selectText: true })
        }

        return false
    }

    const moveVerticalFromElement = (currentEl, rowDelta = 1) => {
        const currentRow = currentEl?.closest?.('tr[data-nav-row]')
        if (!currentRow || currentRow.dataset.navRow === 'add') return false

        const dataRows = getDataRows()
        const currentRowIdx = dataRows.indexOf(currentRow)
        if (currentRowIdx === -1) return false

        const targetRowIdx = currentRowIdx + rowDelta
        if (targetRowIdx < 0) return false

        // ArrowDown from last data row jumps to inline add row if present
        if (targetRowIdx >= dataRows.length) {
            if (rowDelta > 0) {
                return focusAddRow({ open: false })
            }
            return false
        }

        const targetRow = dataRows[targetRowIdx]
        const currentCell = currentEl.closest('td')
        const cellIndex = currentCell ? currentCell.cellIndex : -1

        // Prefer matching by td.cellIndex for exact column alignment
        if (cellIndex >= 0 && targetRow.cells[cellIndex]) {
            const candidate = targetRow.cells[cellIndex].querySelector(EDITABLE_SELECTOR)
            if (candidate && isVisibleElement(candidate)) {
                return focusElement(candidate, { selectText: true })
            }
        }

        // Fallback: match by editable index inside row
        const currentEditables = getRowEditables(currentRow)
        const targetEditables = getRowEditables(targetRow)
        if (targetEditables.length === 0) return false
        const colPos = Math.max(0, currentEditables.indexOf(currentEl))
        const clampedPos = Math.min(colPos, targetEditables.length - 1)
        return focusElement(targetEditables[clampedPos], { selectText: true })
    }

    const onTableKeydown = event => {
        if (event.isComposing || event.defaultPrevented) return

        const target = event.target
        if (!target || typeof target.matches !== 'function') return

        // Ignore Enter on regular non-dropdown buttons
        if (target.tagName === 'BUTTON' && !target.hasAttribute('data-dropdown-trigger')) {
            return
        }

        // Alt + Backspace / Delete optional row deletion shortcut
        if (
            typeof onRequestDeleteRow === 'function' &&
            event.altKey &&
            (event.key === 'Backspace' || event.key === 'Delete')
        ) {
            const row = target.closest?.('tr[data-nav-row]')
            if (row && row.dataset.navRow !== 'add') {
                event.preventDefault()
                onRequestDeleteRow(Number(row.dataset.navRow))
            }
            return
        }

        if (event.key === 'Enter') {
            // Allow normal newline in textarea unless Ctrl/Cmd+Enter
            if (target.tagName === 'TEXTAREA' && !event.ctrlKey && !event.metaKey) {
                return
            }
            // If dropdown trigger is expanded, let dropdown handle Enter
            if (
                target.hasAttribute('data-dropdown-trigger') &&
                target.getAttribute('aria-expanded') === 'true'
            ) {
                return
            }

            if (target.matches(EDITABLE_SELECTOR)) {
                event.preventDefault()
                moveRelativeFromElement(target, event.shiftKey ? -1 : 1)
            }
            return
        }

        // Vertical arrow navigation on NumberField / inputs marked [data-nav-vertical]
        if (
            (event.key === 'ArrowDown' || event.key === 'ArrowUp') &&
            !event.ctrlKey &&
            !event.metaKey &&
            !event.altKey &&
            target.tagName === 'INPUT' &&
            target.hasAttribute('data-nav-vertical')
        ) {
            const moved = moveVerticalFromElement(target, event.key === 'ArrowDown' ? 1 : -1)
            if (moved) {
                event.preventDefault()
            }
        }
    }

    const onCellAdvance = event => {
        const delta = event?.detail?.delta ?? 1
        const sourceEl = event?.target
        if (!sourceEl) return
        event.preventDefault()
        event.stopPropagation()
        moveRelativeFromElement(sourceEl, delta)
    }

    const onTableFocusIn = event => {
        if (focusOutTimer) {
            clearTimeout(focusOutTimer)
            focusOutTimer = null
        }

        const target = event.target
        if (!target) return

        const row = target.closest?.('tr[data-nav-row]')
        if (!row) return

        if (row.dataset.navRow === 'add') {
            activeRowIndex.value = null
        } else {
            const parsed = Number(row.dataset.navRow)
            activeRowIndex.value = Number.isNaN(parsed) ? null : parsed
        }

        scrollCellIntoView(target)
    }

    const onTableFocusOut = event => {
        const related = event.relatedTarget
        // Keep active row intact when focus moves into a teleported dropdown overlay
        if (related && typeof related.closest === 'function') {
            if (related.closest('[data-dropdown-overlay]')) {
                return
            }
            if (tableBodyRef.value?.contains(related)) {
                return
            }
        }

        if (focusOutTimer) clearTimeout(focusOutTimer)
        focusOutTimer = setTimeout(() => {
            const activeEl = typeof document !== 'undefined' ? document.activeElement : null
            if (activeEl?.closest?.('[data-dropdown-overlay]')) return
            if (activeEl && tableBodyRef.value?.contains(activeEl)) return
            activeRowIndex.value = null
            focusOutTimer = null
        }, 0)
    }

    const rowNavClass = index => {
        if (highlightedRowIndex.value === index) {
            return 'is-row-highlighted bg-amber-50/90 transition-colors duration-300'
        }
        if (activeRowIndex.value === index) {
            return 'is-row-active bg-main/[0.03] transition-colors duration-150'
        }
        return 'hover:bg-slate-50/60 transition-colors duration-150'
    }

    const bindTableBody = el => {
        el.addEventListener('keydown', onTableKeydown)
        el.addEventListener('focusin', onTableFocusIn)
        el.addEventListener('focusout', onTableFocusOut)
        el.addEventListener('sollu-cell-advance', onCellAdvance)
    }

    const unbindTableBody = el => {
        el.removeEventListener('keydown', onTableKeydown)
        el.removeEventListener('focusin', onTableFocusIn)
        el.removeEventListener('focusout', onTableFocusOut)
        el.removeEventListener('sollu-cell-advance', onCellAdvance)
    }

    watch(
        tableBodyRef,
        (el, prevEl) => {
            if (prevEl) unbindTableBody(prevEl)
            if (el) bindTableBody(el)
        },
        { flush: 'post' }
    )

    onBeforeUnmount(() => {
        if (tableBodyRef.value) unbindTableBody(tableBodyRef.value)
        if (highlightTimer) clearTimeout(highlightTimer)
        if (focusOutTimer) clearTimeout(focusOutTimer)
    })

    return {
        tableBodyRef,
        activeRowIndex,
        highlightedRowIndex,
        activeRowContext,
        focusRowInput,
        focusRowFirstInput,
        focusRowByDuplicate,
        focusAddRow,
        triggerRowHighlight,
        rowNavClass,
        onTableKeydown,
        onCellAdvance,
        onTableFocusIn,
        onTableFocusOut,
    }
}
