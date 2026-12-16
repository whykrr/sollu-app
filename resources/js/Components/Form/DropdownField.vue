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
                :aria-label="
                    $attrs['aria-label'] || (!label ? placeholder || undefined : undefined)
                "
                :disabled="disabled"
                class="form w-full text-left flex items-center justify-between gap-2 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer select-none"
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
                @click="toggle"
                @keydown="onTriggerKeydown"
            >
                <div class="flex items-center gap-1.5 min-w-0 flex-1 truncate">
                    <FontAwesomeIcon
                        v-if="selectedOption?.icon"
                        :icon="selectedOption.icon"
                        class="text-xs text-neutral-400 shrink-0"
                    />
                    <span
                        class="truncate"
                        :class="{ 'text-slate-800 font-medium': hasActiveValue }"
                    >
                        {{ displayLabel }}
                    </span>
                </div>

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
        <span v-else-if="feedback" class="form-feedback text-neutral-500">{{ feedback }}</span>

        <DropdownOverlay
            :is-open="isOpen"
            :is-mobile="isMobile"
            :floating-style="floatingStyle"
            :mobile-sheet-style="mobileSheetStyle"
            :register-menu="registerMenu"
            :title="label || placeholder || 'Pilih Opsi'"
            :menu-class="dropdownClass"
            @close="close({ restoreFocus: true })"
        >
            <template v-if="isSearchable" #search>
                <div class="relative flex items-center">
                    <input
                        ref="searchInputRef"
                        v-model="searchQuery"
                        type="text"
                        class="form w-full pr-8 text-base sm:text-xs sm:h-[30px]"
                        :placeholder="searchPlaceholder"
                        :aria-activedescendant="activeDescendantId"
                        autocomplete="off"
                        @keydown="onSearchKeydown"
                    />
                    <button
                        v-if="searchQuery"
                        type="button"
                        tabindex="-1"
                        class="absolute right-2 text-neutral-400 hover:text-neutral-600 text-xs p-1 cursor-pointer"
                        aria-label="Hapus pencarian"
                        @click="searchQuery = ''"
                    >
                        ✕
                    </button>
                </div>
            </template>

            <div :id="listboxId" role="listbox" class="space-y-0.5">
                <button
                    v-for="(option, index) in filteredOptions"
                    :id="getOptionId(index)"
                    :key="String(option.value) + '-' + index"
                    type="button"
                    role="option"
                    :data-option-index="index"
                    :aria-selected="isSelected(option.value) ? 'true' : 'false'"
                    :disabled="option.disabled"
                    class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors duration-150 cursor-pointer"
                    :class="[
                        isSelected(option.value)
                            ? 'bg-primary-50 text-primary-700 font-semibold'
                            : activeIndex === index
                              ? 'bg-slate-100 text-slate-900'
                              : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100',
                        {
                            'ring-1 ring-inset ring-primary-200':
                                activeIndex === index && isSelected(option.value),
                        },
                        { 'opacity-50 cursor-not-allowed': option.disabled },
                    ]"
                    @mouseenter="setActiveIndex(index)"
                    @click="selectOption(option.value, { viaKeyboard: false })"
                >
                    <div class="flex items-center gap-2 min-w-0 flex-1">
                        <FontAwesomeIcon
                            v-if="option.icon"
                            :icon="option.icon"
                            class="text-xs text-neutral-400 shrink-0"
                        />
                        <div class="min-w-0 flex-1">
                            <div class="truncate">{{ option.label }}</div>
                            <div
                                v-if="option.description"
                                class="text-[11px] text-neutral-400 truncate"
                            >
                                {{ option.description }}
                            </div>
                        </div>
                    </div>
                    <FontAwesomeIcon
                        v-if="isSelected(option.value)"
                        :icon="faCheck"
                        class="text-xs text-primary-600 shrink-0 ml-2"
                    />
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

defineOptions({
    inheritAttrs: false,
})

const props = defineProps({
    id: {
        type: String,
        default: () => `dropdown-${Math.random().toString(36).substring(2, 9)}`,
    },
    label: {
        type: String,
        default: '',
    },
    modelValue: {
        type: [String, Number, Boolean],
        default: '',
    },
    placeholder: {
        type: String,
        default: '',
    },
    searchPlaceholder: {
        type: String,
        default: 'Cari...',
    },
    options: {
        type: Array,
        default: () => [],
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
    disabled: {
        type: Boolean,
        default: false,
    },
    required: {
        type: Boolean,
        default: false,
    },
    clearable: {
        type: Boolean,
        default: false,
    },
    searchable: {
        type: Boolean,
        default: null,
    },
    align: {
        type: String,
        default: 'left',
    },
    minDropdownWidth: {
        type: Number,
        default: 180,
    },
    dropdownClass: {
        type: String,
        default: '',
    },
    size: {
        type: String,
        default: 'base',
        validator: v => ['sm', 'base', 'adaptive', 'lg'].includes(v),
    },
})

const emit = defineEmits(['update:modelValue', 'change', 'clear'])

const inputId = computed(() => props.id)
const listboxId = computed(() => `${props.id}-listbox`)
const searchQuery = ref('')
const containerRef = ref(null)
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
    open: openFloating,
    close,
} = useFloatingDropdown({
    placement: () => (props.align === 'right' ? 'bottom-end' : 'bottom-start'),
    offset: 4,
    matchTriggerWidth: true,
    minWidth: () => props.minDropdownWidth,
    onClose: () => {
        searchQuery.value = ''
    },
})

const normalizedOptions = computed(() => {
    return props.options.map(opt => {
        if (typeof opt === 'object' && opt !== null) {
            return {
                value: opt.value !== undefined ? opt.value : opt.id,
                label: opt.label ?? opt.name ?? String(opt.value ?? ''),
                icon: opt.icon || null,
                description: opt.description || null,
                disabled: Boolean(opt.disabled),
            }
        }
        return {
            value: opt,
            label: String(opt),
            icon: null,
            description: null,
            disabled: false,
        }
    })
})

const isSearchable = computed(() => {
    if (props.searchable !== null) return props.searchable
    return normalizedOptions.value.length > 6
})

const hasActiveValue = computed(() => {
    return props.modelValue !== '' && props.modelValue !== null && props.modelValue !== undefined
})

const selectedOption = computed(() => {
    return normalizedOptions.value.find(
        o => String(o.value ?? '') === String(props.modelValue ?? '')
    )
})

const displayLabel = computed(() => {
    if (selectedOption.value) {
        return selectedOption.value.label
    }
    return props.placeholder || (normalizedOptions.value[0]?.label ? 'Pilih...' : '')
})

const filteredOptions = computed(() => {
    if (!searchQuery.value) return normalizedOptions.value
    const query = searchQuery.value.toLowerCase().trim()
    return normalizedOptions.value.filter(opt => {
        const matchLabel = String(opt.label).toLowerCase().includes(query)
        const matchDesc = opt.description
            ? String(opt.description).toLowerCase().includes(query)
            : false
        return matchLabel || matchDesc
    })
})

const isSelected = val => {
    return String(props.modelValue ?? '') === String(val ?? '')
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

const selectOption = (val, { viaKeyboard = false } = {}) => {
    emit('update:modelValue', val)
    emit('change', val)
    close({ restoreFocus: viaKeyboard })
    if (viaKeyboard) {
        nextTick(() => {
            dispatchCellAdvance(1)
        })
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
    items: filteredOptions,
    getMenuEl: () => menuRef.value,
    isItemDisabled: opt => Boolean(opt.disabled),
    isItemSelected: opt => isSelected(opt.value),
    getItemLabel: opt => opt.label,
    idPrefix: props.id,
    typeahead: true,
    onSelect: (opt, _idx, meta) => selectOption(opt.value, meta),
    onClose: opts => close(opts),
})

const open = () => {
    if (props.disabled) return
    searchQuery.value = ''
    openFloating()
    nextTick(() => {
        if (isSearchable.value && shouldAutoFocusSearch() && searchInputRef.value) {
            searchInputRef.value.focus()
        }
    })
}

const toggle = () => {
    if (isOpen.value) {
        close()
    } else {
        open()
    }
}

const clearSelection = () => {
    emit('update:modelValue', '')
    emit('change', '')
    emit('clear')
}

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

const focus = () => {
    triggerRef.value?.focus?.()
}

defineExpose({ focus, open, close })
</script>
