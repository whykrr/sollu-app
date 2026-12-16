<template>
    <div ref="dropdownRef" class="relative inline-block text-left select-none shrink-0">
        <button
            ref="triggerRef"
            type="button"
            role="combobox"
            :aria-expanded="isOpen ? 'true' : 'false'"
            aria-haspopup="listbox"
            :aria-activedescendant="activeDescendantId"
            class="btn btn-sm h-[30px] bg-white border border-gray-200 hover:border-gray-300 rounded-lg inline-flex items-center gap-1.5 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer"
            :class="
                hasActiveValue
                    ? 'border-primary-300 bg-primary-50/40 text-primary-800 font-semibold'
                    : 'text-neutral-700 font-medium'
            "
            @click="toggle"
            @keydown="onTriggerKeydown"
        >
            <FontAwesomeIcon v-if="icon" :icon="icon" class="text-xs text-neutral-400" />
            <span class="text-xs leading-4">{{ triggerLabel }}</span>
            <FontAwesomeIcon
                :icon="faChevronDown"
                class="text-[10px] text-neutral-400 transition-transform duration-200"
                :class="{ 'rotate-180': isOpen }"
            />
        </button>

        <DropdownOverlay
            :is-open="isOpen"
            :is-mobile="isMobile"
            :floating-style="floatingStyle"
            :mobile-sheet-style="mobileSheetStyle"
            :register-menu="registerMenu"
            :title="label"
            @close="close({ restoreFocus: true })"
        >
            <!-- Search within dropdown if options > 6 -->
            <template v-if="isSearchable" #search>
                <input
                    ref="searchInputRef"
                    v-model="searchQuery"
                    type="text"
                    class="form w-full text-base sm:text-xs sm:h-[30px]"
                    :placeholder="`Cari ${label.toLowerCase()}...`"
                    :aria-activedescendant="activeDescendantId"
                    autocomplete="off"
                    @keydown="onSearchKeydown"
                />
            </template>

            <div role="listbox" class="space-y-0.5">
                <!-- Default / Reset Option -->
                <button
                    v-if="showAllOption"
                    :id="getOptionId(0)"
                    type="button"
                    role="option"
                    data-option-index="0"
                    :aria-selected="!hasActiveValue ? 'true' : 'false'"
                    class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors duration-150 cursor-pointer"
                    :class="[
                        !hasActiveValue
                            ? 'bg-primary-50 text-primary-700 font-semibold'
                            : activeIndex === 0
                              ? 'bg-slate-100 text-slate-900'
                              : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100',
                        {
                            'bg-main/10 text-primary-700 font-semibold':
                                activeIndex === 0 && !hasActiveValue,
                        },
                    ]"
                    @mouseenter="setActiveIndex(0)"
                    @click="selectOption('', { viaKeyboard: false })"
                >
                    <span>{{ allOptionLabel }}</span>
                    <FontAwesomeIcon
                        v-if="!hasActiveValue"
                        :icon="faCheck"
                        class="text-xs text-primary-600"
                    />
                </button>

                <!-- Filtered Options -->
                <button
                    v-for="(option, index) in filteredOptions"
                    :id="getOptionId(index + allOptionOffset)"
                    :key="option.value"
                    type="button"
                    role="option"
                    :data-option-index="index + allOptionOffset"
                    :aria-selected="isSelected(option.value) ? 'true' : 'false'"
                    class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors duration-150 cursor-pointer"
                    :class="[
                        isSelected(option.value)
                            ? 'bg-primary-50 text-primary-700 font-semibold'
                            : activeIndex === index + allOptionOffset
                              ? 'bg-slate-100 text-slate-900'
                              : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100',
                        {
                            'ring-1 ring-inset ring-primary-200':
                                activeIndex === index + allOptionOffset && isSelected(option.value),
                        },
                    ]"
                    @mouseenter="setActiveIndex(index + allOptionOffset)"
                    @click="selectOption(option.value, { viaKeyboard: false })"
                >
                    <div class="flex items-center gap-1.5 min-w-0">
                        <FontAwesomeIcon
                            v-if="option.icon"
                            :icon="option.icon"
                            class="text-xs text-neutral-400"
                        />
                        <span class="truncate">{{ option.label }}</span>
                    </div>
                    <div class="flex items-center gap-1.5 shrink-0 ml-2">
                        <span
                            v-if="option.count !== undefined"
                            class="text-[10px] text-neutral-400 font-normal"
                        >
                            {{ option.count }}
                        </span>
                        <FontAwesomeIcon
                            v-if="isSelected(option.value)"
                            :icon="faCheck"
                            class="text-xs text-primary-600"
                        />
                    </div>
                </button>
            </div>

            <div
                v-if="filteredOptions.length === 0"
                class="px-3 py-3 text-center text-xs text-neutral-400"
            >
                Tidak ditemukan
            </div>
        </DropdownOverlay>
    </div>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faChevronDown, faCheck } from '@fortawesome/free-solid-svg-icons'
import DropdownOverlay from '@/Components/UI/DropdownOverlay.vue'
import { useFloatingDropdown } from '@/Composable/useFloatingDropdown.js'
import { useDropdownKeyboard } from '@/Composable/useDropdownKeyboard.js'

const props = defineProps({
    modelValue: {
        type: [String, Number, Boolean],
        default: '',
    },
    label: {
        type: String,
        required: true,
    },
    placeholder: {
        type: String,
        default: '',
    },
    options: {
        type: Array,
        default: () => [],
    },
    icon: {
        type: Object,
        default: null,
    },
    align: {
        type: String,
        default: 'left',
    },
    showAllOption: {
        type: Boolean,
        default: true,
    },
    allOptionLabel: {
        type: String,
        default: 'Semua',
    },
    searchable: {
        type: Boolean,
        default: null,
    },
})

const emit = defineEmits(['update:modelValue', 'change'])

const searchQuery = ref('')
const dropdownRef = ref(null)
const searchInputRef = ref(null)

const {
    isOpen,
    isMobile,
    triggerRef,
    menuRef,
    registerMenu,
    floatingStyle,
    mobileSheetStyle,
    shouldAutoFocusSearch,
    toggle: toggleFloating,
    close,
} = useFloatingDropdown({
    placement: () => (props.align === 'right' ? 'bottom-end' : 'bottom-start'),
    offset: 6,
    minWidth: 220,
    maxWidth: 280,
})

const isSearchable = computed(() => {
    if (props.searchable !== null) return props.searchable
    return props.options.length > 6
})

const hasActiveValue = computed(() => {
    return props.modelValue !== '' && props.modelValue !== null && props.modelValue !== undefined
})

const selectedOption = computed(() => {
    return props.options.find(o => String(o.value) === String(props.modelValue))
})

const triggerLabel = computed(() => {
    if (!hasActiveValue.value) {
        return props.placeholder || props.label
    }
    const optLabel = selectedOption.value?.label || props.modelValue
    return `${props.label}: ${optLabel}`
})

const filteredOptions = computed(() => {
    if (!searchQuery.value) return props.options
    const query = searchQuery.value.toLowerCase()
    return props.options.filter(opt => String(opt.label).toLowerCase().includes(query))
})

const isSelected = val => {
    return String(props.modelValue ?? '') === String(val ?? '')
}

const allOptionOffset = computed(() => (props.showAllOption ? 1 : 0))

const keyboardItems = computed(() => {
    const items = filteredOptions.value.map(opt => ({
        value: opt.value,
        label: opt.label,
        disabled: Boolean(opt.disabled),
    }))
    if (props.showAllOption) {
        items.unshift({ value: '', label: props.allOptionLabel, disabled: false })
    }
    return items
})

const selectOption = (val, { viaKeyboard = false } = {}) => {
    emit('update:modelValue', val)
    emit('change', val)
    close({ restoreFocus: viaKeyboard })
}

const {
    activeIndex,
    activeDescendantId,
    getOptionId,
    setActiveIndex,
    handleKeydown: handleKeyboardNav,
} = useDropdownKeyboard({
    isOpen,
    items: keyboardItems,
    getMenuEl: () => menuRef.value,
    isItemDisabled: opt => Boolean(opt.disabled),
    isItemSelected: opt => (opt.value === '' ? !hasActiveValue.value : isSelected(opt.value)),
    getItemLabel: opt => opt.label,
    idPrefix: `filter-dd-${props.label.replace(/\s+/g, '-').toLowerCase()}`,
    typeahead: !isSearchable.value,
    onSelect: (opt, _idx, meta) => selectOption(opt.value, meta),
    onClose: opts => close(opts),
})

const toggle = () => {
    toggleFloating()
    if (isOpen.value) {
        searchQuery.value = ''
        nextTick(() => {
            if (isSearchable.value && shouldAutoFocusSearch() && searchInputRef.value) {
                searchInputRef.value.focus()
            }
        })
    }
}

const onTriggerKeydown = event => {
    if (!isOpen.value) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === ' ') {
            event.preventDefault()
            toggle()
        }
        return
    }
    handleKeyboardNav(event)
}

const onSearchKeydown = event => {
    if (event.key === 'Tab') {
        event.preventDefault()
        close({ restoreFocus: true })
        return
    }
    handleKeyboardNav(event)
}
</script>
