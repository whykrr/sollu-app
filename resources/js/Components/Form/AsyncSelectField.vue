<template>
    <div ref="containerRef" class="relative">
        <label
            v-if="label"
            :for="inputId"
            class="label"
            :class="{ '!text-xs': size === 'sm', '!text-base': size === 'lg' }"
        >
            {{ label }}
            <span v-if="required" class="text-danger ml-0.5">*</span>
        </label>

        <div class="relative">
            <button
                :id="inputId"
                ref="triggerRef"
                type="button"
                data-dropdown-trigger
                role="combobox"
                :aria-expanded="isOpen ? 'true' : 'false'"
                aria-haspopup="listbox"
                :aria-controls="isOpen ? listboxId : undefined"
                :aria-activedescendant="activeDescendantId"
                class="form w-full text-left flex items-center justify-between outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer select-none"
                :class="[
                    {
                        'sm h-[30px]': size === 'sm',
                        lg: size === 'lg',
                        adaptive: size === 'adaptive',
                    },
                    { 'is-invalid': error, 'is-valid': success },
                    { 'opacity-60 cursor-not-allowed bg-slate-50': disabled },
                    { 'text-slate-400': !hasActiveValue },
                    { 'pr-12': clearable && hasActiveValue && !disabled },
                ]"
                :disabled="disabled"
                @click="toggle"
                @keydown="onTriggerKeydown"
            >
                <!-- Display Section -->
                <div class="flex items-center gap-1.5 min-w-0 flex-1 truncate">
                    <FontAwesomeIcon
                        v-if="icon"
                        :icon="icon"
                        class="text-xs text-neutral-400 shrink-0"
                    />

                    <!-- Single Mode Display -->
                    <template v-if="!multiple">
                        <span
                            class="truncate"
                            :class="{ 'text-slate-800 font-medium': hasActiveValue }"
                        >
                            {{ displayLabel }}
                        </span>
                    </template>

                    <!-- Multiple Mode Display -->
                    <template v-else>
                        <div
                            v-if="selectedChips.length > 0"
                            class="flex items-center gap-1 flex-wrap min-w-0"
                        >
                            <span
                                v-for="chip in visibleChips"
                                :key="chip.value"
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 bg-slate-100 text-slate-800 text-[11px] font-medium rounded border border-slate-200 max-w-[130px] truncate"
                            >
                                <span class="truncate">{{ chip.label }}</span>
                                <span
                                    v-if="!disabled"
                                    role="button"
                                    tabindex="-1"
                                    class="text-neutral-400 hover:text-danger cursor-pointer shrink-0"
                                    title="Hapus item"
                                    @click.stop="removeChip(chip.value)"
                                >
                                    ✕
                                </span>
                            </span>
                            <span
                                v-if="overflowCount > 0"
                                class="inline-flex items-center px-1.5 py-0.5 bg-slate-100 text-slate-600 text-[11px] font-medium rounded border border-slate-200 shrink-0"
                            >
                                +{{ overflowCount }} lainnya
                            </span>
                        </div>
                        <span v-else class="text-slate-400 truncate">
                            {{ placeholder }}
                        </span>
                    </template>
                </div>

                <!-- Right Chevron -->
                <FontAwesomeIcon
                    :icon="faChevronDown"
                    class="text-[10px] text-neutral-400 shrink-0 transition-transform duration-200"
                    :class="{ 'rotate-180': isOpen }"
                />
            </button>

            <button
                v-if="clearable && hasActiveValue && !disabled"
                type="button"
                tabindex="-1"
                class="absolute right-7 top-1/2 -translate-y-1/2 text-neutral-400 hover:text-danger text-xs p-0.5 rounded transition-colors duration-150 cursor-pointer"
                title="Hapus pilihan"
                aria-label="Hapus pilihan"
                @click.stop="clearSelection"
            >
                ✕
            </button>
        </div>

        <span v-if="error" class="form-feedback text-danger">{{ error }}</span>
        <span v-else-if="success" class="form-feedback text-success">{{ success }}</span>
        <span v-else-if="feedbackMessage" class="form-feedback text-neutral-500">{{
            feedbackMessage
        }}</span>

        <!-- Responsive Dropdown Overlay (Desktop Floating / Mobile Bottom Sheet) -->
        <DropdownOverlay
            :is-open="isOpen"
            :is-mobile="isMobile"
            :floating-style="floatingStyle"
            :mobile-sheet-style="mobileSheetStyle"
            :register-menu="registerMenu"
            :title="label || placeholder"
            :menu-class="dropdownClass"
            :show-done-button="multiple"
            :done-label="selectedChips.length > 0 ? `Selesai (${selectedChips.length})` : 'Selesai'"
            @close="close({ restoreFocus: true })"
        >
            <template #search>
                <div class="relative flex items-center">
                    <input
                        ref="searchInputRef"
                        v-model="searchQuery"
                        type="text"
                        class="form w-full pr-8 text-base sm:text-xs sm:h-[30px]"
                        :placeholder="searchPlaceholder"
                        :aria-activedescendant="activeDescendantId"
                        autocomplete="off"
                        @input="debouncedSearch"
                        @keydown="onSearchKeydown"
                    />
                    <div
                        v-if="isLoading"
                        class="absolute right-2 text-neutral-400 flex items-center"
                    >
                        <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-xs" />
                    </div>
                    <button
                        v-else-if="searchQuery"
                        type="button"
                        tabindex="-1"
                        class="absolute right-2 text-neutral-400 hover:text-neutral-600 text-xs p-1 cursor-pointer"
                        aria-label="Hapus pencarian"
                        @click="clearSearch"
                    >
                        ✕
                    </button>
                </div>
            </template>

            <!-- Loading State for Initial Load -->
            <div
                v-if="isLoading && results.length === 0"
                class="px-3 py-6 text-center text-xs text-neutral-400 flex items-center justify-center gap-2"
            >
                <FontAwesomeIcon :icon="faSpinner" class="animate-spin text-sm" />
                <span>Memuat data...</span>
            </div>

            <!-- Results List -->
            <div v-else-if="results.length > 0" :id="listboxId" role="listbox" class="space-y-0.5">
                <button
                    v-for="(item, index) in results"
                    :id="getOptionId(index)"
                    :key="getItemKey(item, index)"
                    type="button"
                    role="option"
                    :data-option-index="index"
                    :aria-selected="isItemSelected(item) ? 'true' : 'false'"
                    class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors duration-150 cursor-pointer"
                    :class="[
                        isItemSelected(item)
                            ? 'bg-primary-50 text-primary-700 font-semibold'
                            : isItemAlreadyDisabled(item)
                              ? 'bg-slate-50 text-slate-500'
                              : activeIndex === index
                                ? 'bg-slate-100 text-slate-900'
                                : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100',
                        {
                            'ring-1 ring-inset ring-primary-200':
                                activeIndex === index &&
                                (isItemSelected(item) || isItemAlreadyDisabled(item)),
                        },
                        {
                            'opacity-60 cursor-not-allowed': isItemHardDisabled(item),
                        },
                    ]"
                    :disabled="isItemHardDisabled(item)"
                    @mouseenter="setActiveIndex(index)"
                    @click="selectItem(item, { viaKeyboard: false })"
                >
                    <div class="min-w-0 flex-1">
                        <slot
                            name="option"
                            :item="item"
                            :selected="isItemSelected(item)"
                            :disabled="isItemAlreadyDisabled(item)"
                        >
                            <div class="truncate">{{ getOptionLabel(item) }}</div>
                            <div
                                v-if="item.description"
                                class="text-[11px] text-neutral-400 truncate"
                            >
                                {{ item.description }}
                            </div>
                        </slot>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0 ml-2">
                        <span
                            v-if="isItemAlreadyDisabled(item)"
                            class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-slate-200/80 text-slate-600 whitespace-nowrap"
                        >
                            {{ disabledBadgeText }}
                        </span>
                        <FontAwesomeIcon
                            v-else-if="isItemSelected(item)"
                            :icon="faCheck"
                            class="text-xs text-primary-600"
                        />
                    </div>
                </button>
            </div>

            <!-- Empty State -->
            <div v-else-if="!isLoading" class="px-3 py-4 text-center text-xs text-neutral-400">
                Pencarian tidak ditemukan
            </div>
        </DropdownOverlay>
    </div>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount, nextTick } from 'vue'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faChevronDown, faCheck, faSpinner } from '@fortawesome/free-solid-svg-icons'
import DropdownOverlay from '@/Components/UI/DropdownOverlay.vue'
import { useFloatingDropdown } from '@/Composable/useFloatingDropdown.js'
import { useDropdownKeyboard } from '@/Composable/useDropdownKeyboard.js'

defineOptions({
    inheritAttrs: false,
})

const props = defineProps({
    id: {
        type: String,
        default: () => `async-select-${Math.random().toString(36).substring(2, 9)}`,
    },
    modelValue: {
        type: [String, Number, Array, Object],
        default: null,
    },
    selectedLabel: {
        type: [String, Array, Object],
        default: '',
    },
    multiple: {
        type: Boolean,
        default: false,
    },
    closeOnSelect: {
        type: Boolean,
        default: null,
    },
    label: {
        type: String,
        default: '',
    },
    placeholder: {
        type: String,
        default: 'Pilih opsi...',
    },
    searchPlaceholder: {
        type: String,
        default: 'Cari...',
    },
    icon: {
        type: [Object, Array],
        default: null,
    },
    feedback: {
        type: String,
        default: '',
    },
    error: {
        type: String,
        default: '',
    },
    success: {
        type: String,
        default: '',
    },
    required: {
        type: Boolean,
        default: false,
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    clearable: {
        type: Boolean,
        default: true,
    },
    resetOnSelect: {
        type: Boolean,
        default: false,
    },
    autoFocusTriggerOnClose: {
        type: Boolean,
        default: true,
    },
    emitCellAdvance: {
        type: Boolean,
        default: true,
    },
    disabledIds: {
        type: Array,
        default: () => [],
    },
    disabledBadgeText: {
        type: String,
        default: 'Sudah di Form',
    },
    allowSelectDisabled: {
        type: Boolean,
        default: false,
    },
    dropdownClass: {
        type: String,
        default: '',
    },
    minDropdownWidth: {
        type: Number,
        default: 240,
    },
    size: {
        type: String,
        default: 'base',
        validator: v => ['sm', 'base', 'adaptive', 'lg'].includes(v),
    },

    // API Configuration
    apiUrl: {
        type: String,
        required: true,
    },
    apiParams: {
        type: Object,
        default: () => ({}),
    },
    searchParamName: {
        type: String,
        default: 'query',
    },
    limitParamName: {
        type: String,
        default: 'limit',
    },
    limit: {
        type: Number,
        default: 10,
    },
    debounceTime: {
        type: Number,
        default: 300,
    },
    minChars: {
        type: Number,
        default: 0,
    },

    // Value & Label Resolvers
    optionValue: {
        type: [String, Function],
        default: 'value',
    },
    optionLabel: {
        type: [String, Function],
        default: 'label',
    },
})

const emit = defineEmits([
    'update:modelValue',
    'update:selectedLabel',
    'select',
    'duplicate',
    'remove',
    'change',
    'clear',
])

const inputId = computed(() => props.id)
const listboxId = computed(() => `${props.id}-listbox`)
const searchQuery = ref('')
const results = ref([])
const initialResults = ref([])
const isInitialLoaded = ref(false)
const isLoading = ref(false)

const containerRef = ref(null)
const searchInputRef = ref(null)
let searchAbortController = null

const {
    isOpen,
    isMobile,
    triggerRef,
    menuRef,
    registerMenu,
    floatingStyle,
    mobileSheetStyle,
    shouldAutoFocusSearch,
    open: openFloating,
    close: closeFloating,
} = useFloatingDropdown({
    placement: 'bottom-start',
    offset: 4,
    matchTriggerWidth: true,
    minWidth: () => props.minDropdownWidth,
    onClose: () => {
        searchQuery.value = ''
    },
})

let searchTimeout = null

// Internal tracked items for labels
const internalSelectedMap = ref(new Map())

const feedbackMessage = computed(() => props.feedback || '')

const disabledIdSet = computed(() => new Set((props.disabledIds || []).map(id => String(id))))

const getOptionValue = item => {
    if (typeof props.optionValue === 'function') {
        return props.optionValue(item)
    }
    if (typeof item === 'object' && item !== null) {
        if (item[props.optionValue] !== undefined) return item[props.optionValue]
        if (item.value !== undefined) return item.value
        if (item.id !== undefined) return item.id
        return item
    }
    return item
}

const getOptionLabel = item => {
    if (typeof props.optionLabel === 'function') {
        return props.optionLabel(item)
    }
    if (typeof item === 'object' && item !== null) {
        if (item[props.optionLabel] !== undefined) return item[props.optionLabel]
        if (item.label !== undefined) return item.label
        if (item.name !== undefined) return item.name
        return String(getOptionValue(item))
    }
    return String(item ?? '')
}

const getItemKey = (item, index) => {
    const val = getOptionValue(item)
    return val !== undefined && val !== null ? String(val) : index
}

const isItemAlreadyDisabled = item => {
    if (disabledIdSet.value.size === 0) return false
    const val = getOptionValue(item)
    return val !== undefined && val !== null && disabledIdSet.value.has(String(val))
}

const isItemHardDisabled = item => {
    if (item?.disabled) return true
    if (isItemAlreadyDisabled(item) && !props.allowSelectDisabled) return true
    return false
}

// Check whether an item is selected
const isItemSelected = item => {
    const val = getOptionValue(item)
    if (props.multiple) {
        if (!Array.isArray(props.modelValue)) return false
        return props.modelValue.some(v => String(v) === String(val))
    }
    if (props.modelValue === null || props.modelValue === undefined || props.modelValue === '') {
        return false
    }
    return String(props.modelValue) === String(val)
}

const hasActiveValue = computed(() => {
    if (props.multiple) {
        return Array.isArray(props.modelValue) && props.modelValue.length > 0
    }
    return props.modelValue !== null && props.modelValue !== undefined && props.modelValue !== ''
})

// Display label for Single Mode
const displayLabel = computed(() => {
    if (!hasActiveValue.value) return props.placeholder

    // 1. External selectedLabel prop has highest priority
    if (typeof props.selectedLabel === 'string' && props.selectedLabel.trim() !== '') {
        return props.selectedLabel
    }
    if (
        typeof props.selectedLabel === 'object' &&
        props.selectedLabel !== null &&
        !Array.isArray(props.selectedLabel)
    ) {
        return getOptionLabel(props.selectedLabel)
    }

    // 2. Tracked item in map
    const valKey = String(props.modelValue)
    if (internalSelectedMap.value.has(valKey)) {
        return internalSelectedMap.value.get(valKey)
    }

    // 3. Current results or initial results
    const found =
        results.value.find(item => String(getOptionValue(item)) === valKey) ||
        initialResults.value.find(item => String(getOptionValue(item)) === valKey)
    if (found) {
        return getOptionLabel(found)
    }

    return props.placeholder
})

// Chips list for Multiple Mode
const selectedChips = computed(() => {
    if (!props.multiple || !Array.isArray(props.modelValue)) return []

    return props.modelValue.map(val => {
        const valKey = String(val)
        let label = valKey

        if (internalSelectedMap.value.has(valKey)) {
            label = internalSelectedMap.value.get(valKey)
        } else {
            const found =
                results.value.find(item => String(getOptionValue(item)) === valKey) ||
                initialResults.value.find(item => String(getOptionValue(item)) === valKey)
            if (found) {
                label = getOptionLabel(found)
            } else if (Array.isArray(props.selectedLabel)) {
                const ext = props.selectedLabel.find(
                    s => String(typeof s === 'object' ? getOptionValue(s) : s) === valKey
                )
                if (ext) {
                    label = typeof ext === 'object' ? getOptionLabel(ext) : String(ext)
                }
            }
        }

        return { value: val, label }
    })
})

const visibleChips = computed(() => selectedChips.value.slice(0, 2))
const overflowCount = computed(() => Math.max(0, selectedChips.value.length - 2))

// Parse API response
const parseResponseData = data => {
    if (Array.isArray(data)) return data
    if (data && Array.isArray(data.data)) return data.data
    return []
}

const cancelPendingSearch = () => {
    if (searchAbortController) {
        searchAbortController.abort()
        searchAbortController = null
    }
}

// Fetch Initial Latest Items
const fetchInitial = async () => {
    cancelPendingSearch()
    const controller = new AbortController()
    searchAbortController = controller
    isLoading.value = true
    try {
        const params = {
            ...props.apiParams,
            [props.searchParamName]: '',
            [props.limitParamName]: props.limit,
        }
        const res = await axios.get(props.apiUrl, { params, signal: controller.signal })
        if (searchAbortController !== controller) return
        const parsed = parseResponseData(res.data)
        initialResults.value = parsed
        results.value = parsed
        isInitialLoaded.value = true

        parsed.forEach(item => {
            const v = String(getOptionValue(item))
            internalSelectedMap.value.set(v, getOptionLabel(item))
        })
    } catch (e) {
        if (axios.isCancel(e) || searchAbortController !== controller) return
        console.error('AsyncSelectField initial load error:', e)
        results.value = []
    } finally {
        if (searchAbortController === controller) {
            isLoading.value = false
        }
    }
}

// Fetch Search Results (Debounced + Cancellable)
const fetchSearch = async query => {
    cancelPendingSearch()
    const controller = new AbortController()
    searchAbortController = controller
    isLoading.value = true
    try {
        const params = {
            ...props.apiParams,
            [props.searchParamName]: query,
            [props.limitParamName]: props.limit,
        }
        const res = await axios.get(props.apiUrl, { params, signal: controller.signal })
        if (searchAbortController !== controller) return
        results.value = parseResponseData(res.data)

        results.value.forEach(item => {
            const v = String(getOptionValue(item))
            internalSelectedMap.value.set(v, getOptionLabel(item))
        })
    } catch (e) {
        if (axios.isCancel(e) || searchAbortController !== controller) return
        console.error('AsyncSelectField search error:', e)
        results.value = []
    } finally {
        if (searchAbortController === controller) {
            isLoading.value = false
        }
    }
}

const debouncedSearch = () => {
    clearTimeout(searchTimeout)

    const query = searchQuery.value.trim()
    if (!query) {
        cancelPendingSearch()
        results.value = initialResults.value
        isLoading.value = false
        return
    }

    isLoading.value = true
    searchTimeout = setTimeout(() => {
        fetchSearch(query)
    }, props.debounceTime)
}

const clearSearch = () => {
    cancelPendingSearch()
    searchQuery.value = ''
    results.value = initialResults.value
    isLoading.value = false
}

const dispatchCellAdvance = delta => {
    const el = triggerRef.value
    if (!el) return
    el.dispatchEvent(
        new CustomEvent('sollu-cell-advance', {
            bubbles: true,
            cancelable: true,
            detail: { delta },
        })
    )
}

const open = () => {
    if (props.disabled) return
    searchQuery.value = ''
    openFloating()

    if (!isInitialLoaded.value) {
        fetchInitial()
    } else {
        results.value = initialResults.value
    }

    nextTick(() => {
        if (shouldAutoFocusSearch() && searchInputRef.value) {
            searchInputRef.value.focus()
        }
    })
}

const close = opts => {
    closeFloating(opts)
}

const toggle = () => {
    if (isOpen.value) {
        close()
    } else {
        open()
    }
}

// Select / Deselect Items
const selectItem = (item, { viaKeyboard = false } = {}) => {
    if (item?.disabled) return

    if (isItemAlreadyDisabled(item)) {
        if (props.allowSelectDisabled) {
            close({ restoreFocus: false })
            emit('duplicate', item)
        }
        return
    }

    const val = getOptionValue(item)
    const lbl = getOptionLabel(item)

    if (val !== undefined && val !== null) {
        internalSelectedMap.value.set(String(val), lbl)
    }

    if (props.multiple) {
        const currentArr = Array.isArray(props.modelValue) ? [...props.modelValue] : []
        const existingIndex = currentArr.findIndex(v => String(v) === String(val))

        if (existingIndex > -1) {
            currentArr.splice(existingIndex, 1)
            emit('update:modelValue', currentArr)
            emit('change', currentArr)
            emit('remove', item)
        } else {
            currentArr.push(val)
            emit('update:modelValue', currentArr)
            emit('change', currentArr)
            emit('select', item)
        }

        const updatedLabels = currentArr.map(
            v => internalSelectedMap.value.get(String(v)) || String(v)
        )
        emit('update:selectedLabel', updatedLabels)

        const shouldClose = props.closeOnSelect !== null ? props.closeOnSelect : false
        if (shouldClose) {
            close({ restoreFocus: viaKeyboard && props.autoFocusTriggerOnClose })
        }
    } else {
        emit('update:modelValue', val)
        emit('update:selectedLabel', lbl)
        emit('select', item)
        emit('change', val)

        if (props.resetOnSelect) {
            emit('update:modelValue', null)
            emit('update:selectedLabel', '')
        }

        const shouldClose = props.closeOnSelect !== null ? props.closeOnSelect : true
        if (shouldClose) {
            const restoreFocus =
                viaKeyboard && props.autoFocusTriggerOnClose && !props.resetOnSelect
            close({ restoreFocus })
            if (viaKeyboard && props.emitCellAdvance && !props.resetOnSelect) {
                nextTick(() => {
                    dispatchCellAdvance(1)
                })
            }
        }
    }
}

const {
    activeIndex,
    activeDescendantId,
    getOptionId,
    setActiveIndex,
    handleKeydown: handleKeyboardNav,
} = useDropdownKeyboard({
    isOpen,
    items: results,
    getMenuEl: () => menuRef.value,
    isItemDisabled: item => isItemHardDisabled(item),
    isItemSelected: item => isItemSelected(item),
    getItemLabel: item => getOptionLabel(item),
    idPrefix: props.id,
    allowSelectDisabled: props.allowSelectDisabled,
    onSelect: (item, _idx, meta) => selectItem(item, meta),
    onClose: opts => close(opts),
})

const onTriggerKeydown = event => {
    if (props.disabled) return

    if (!isOpen.value) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === ' ') {
            event.preventDefault()
            event.stopPropagation()
            open()
        } else if (event.key === 'Enter' && !hasActiveValue.value) {
            event.preventDefault()
            event.stopPropagation()
            open()
        }
        return
    }

    if (event.key === 'Tab') {
        close()
        return
    }

    handleKeyboardNav(event)
}

const onSearchKeydown = event => {
    if (event.key === 'Tab') {
        event.preventDefault()
        const delta = event.shiftKey ? -1 : 1
        close({ restoreFocus: true })
        nextTick(() => {
            dispatchCellAdvance(delta)
        })
        return
    }
    handleKeyboardNav(event)
}

const removeChip = val => {
    if (!props.multiple || !Array.isArray(props.modelValue)) return
    const updated = props.modelValue.filter(v => String(v) !== String(val))
    emit('update:modelValue', updated)
    emit('change', updated)
    const updatedLabels = updated.map(v => internalSelectedMap.value.get(String(v)) || String(v))
    emit('update:selectedLabel', updatedLabels)
    emit('remove', { value: val })
}

const clearSelection = () => {
    if (props.multiple) {
        emit('update:modelValue', [])
        emit('update:selectedLabel', [])
        emit('change', [])
    } else {
        emit('update:modelValue', null)
        emit('update:selectedLabel', '')
        emit('change', null)
    }
    emit('clear')
}

// Reset cache when apiParams change (e.g., outlet_id or exclude_id changes)
watch(
    () => JSON.stringify(props.apiParams),
    () => {
        cancelPendingSearch()
        isInitialLoaded.value = false
        initialResults.value = []
        results.value = []
        if (isOpen.value) {
            const query = searchQuery.value.trim()
            if (query) {
                fetchSearch(query)
            } else {
                fetchInitial()
            }
        }
    }
)

// Synchronize external selectedLabel updates
watch(
    () => props.selectedLabel,
    newLabel => {
        if (typeof newLabel === 'string' && newLabel && props.modelValue !== null) {
            internalSelectedMap.value.set(String(props.modelValue), newLabel)
        } else if (Array.isArray(newLabel)) {
            newLabel.forEach(item => {
                if (typeof item === 'object' && item !== null) {
                    const v = String(getOptionValue(item))
                    internalSelectedMap.value.set(v, getOptionLabel(item))
                }
            })
        }
    },
    { immediate: true }
)

onBeforeUnmount(() => {
    clearTimeout(searchTimeout)
    cancelPendingSearch()
})

const focus = () => {
    triggerRef.value?.focus?.()
}

defineExpose({ focus, open, close })
</script>
