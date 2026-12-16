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
                <div class="flex items-center gap-2 min-w-0 flex-1 truncate">
                    <FontAwesomeIcon
                        v-if="selectedOption?.icon || icon"
                        :icon="selectedOption?.icon || icon"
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

        <!-- Responsive Dropdown Overlay (Desktop Floating / Mobile Bottom Sheet) -->
        <DropdownOverlay
            :is-open="isOpen"
            :is-mobile="isMobile"
            :floating-style="floatingStyle"
            :mobile-sheet-style="mobileSheetStyle"
            :register-menu="registerMenu"
            :title="label || placeholder"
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
                    v-if="showAllOption"
                    type="button"
                    role="option"
                    :aria-selected="!hasActiveValue ? 'true' : 'false'"
                    class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors duration-150 cursor-pointer"
                    :class="
                        !hasActiveValue
                            ? 'bg-primary-50 text-primary-700 font-semibold'
                            : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100'
                    "
                    @click="selectOption('')"
                >
                    <span>{{ allOptionLabel }}</span>
                    <FontAwesomeIcon
                        v-if="!hasActiveValue"
                        :icon="faCheck"
                        class="text-xs text-primary-600"
                    />
                </button>

                <button
                    v-for="(option, index) in filteredOptions"
                    :id="getOptionId(index)"
                    :key="option.value"
                    type="button"
                    role="option"
                    :data-option-index="index"
                    :aria-selected="isSelected(option.value) ? 'true' : 'false'"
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
                    :disabled="option.disabled"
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
                class="px-2 py-2 text-center text-xs text-neutral-400"
            >
                <button
                    v-if="canShowCreate"
                    type="button"
                    class="flex w-full items-center gap-2 rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-2 text-left text-xs font-medium text-primary-700 bg-primary-50/70 hover:bg-primary-100 transition-colors cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed"
                    :disabled="creating"
                    @click.stop="handleCreate"
                >
                    <FontAwesomeIcon
                        :icon="creating ? faSpinner : faPlus"
                        :class="{ 'animate-spin': creating }"
                        class="text-xs shrink-0"
                    />
                    <span class="truncate"> {{ createLabel }} "{{ searchQuery.trim() }}" </span>
                </button>
                <span v-else class="block py-2">Pencarian tidak ditemukan</span>
            </div>
        </DropdownOverlay>
    </div>
</template>

<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faChevronDown, faCheck, faPlus, faSpinner } from '@fortawesome/free-solid-svg-icons'
import DropdownOverlay from '@/Components/UI/DropdownOverlay.vue'
import { useFloatingDropdown } from '@/Composable/useFloatingDropdown.js'
import { useDropdownKeyboard } from '@/Composable/useDropdownKeyboard.js'

defineOptions({
    inheritAttrs: false,
})

const props = defineProps({
    id: {
        type: String,
        default: () => `searchable-dropdown-${Math.random().toString(36).substring(2, 9)}`,
    },
    modelValue: {
        type: [String, Number, Boolean],
        default: '',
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
    options: {
        type: Array,
        default: () => [],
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
        default: false,
    },
    searchable: {
        type: Boolean,
        default: null,
    },
    showAllOption: {
        type: Boolean,
        default: false,
    },
    allOptionLabel: {
        type: String,
        default: 'Semua',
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
    creatable: {
        type: Boolean,
        default: false,
    },
    creating: {
        type: Boolean,
        default: false,
    },
    createLabel: {
        type: String,
        default: 'Tambah',
    },
})

const emit = defineEmits(['update:modelValue', 'change', 'clear', 'create'])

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
    placement: 'bottom-start',
    offset: 4,
    matchTriggerWidth: true,
    minWidth: 220,
})

const isSearchable = computed(() => {
    if (props.searchable !== null) return props.searchable
    return props.options.length >= 5
})

const hasActiveValue = computed(() => {
    return props.modelValue !== '' && props.modelValue !== null && props.modelValue !== undefined
})

const normalizedOptions = computed(() => {
    return props.options.map(opt => {
        if (typeof opt === 'object' && opt !== null) {
            return {
                value: opt.value !== undefined ? opt.value : opt.id,
                label: opt.label || opt.name || String(opt.value ?? ''),
                icon: opt.icon || null,
                description: opt.description || null,
                count: opt.count,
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

const selectedOption = computed(() => {
    return normalizedOptions.value.find(o => String(o.value) === String(props.modelValue))
})

const displayLabel = computed(() => {
    if (selectedOption.value) {
        return selectedOption.value.label
    }
    return props.placeholder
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

const canShowCreate = computed(() => {
    return props.creatable && searchQuery.value.trim() !== '' && filteredOptions.value.length === 0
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

const handleCreate = () => {
    if (!canShowCreate.value || props.creating) return
    emit('create', searchQuery.value.trim())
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
    typeahead: !isSearchable.value,
    onSelect: (opt, _idx, meta) => selectOption(opt.value, meta),
    onClose: opts => close(opts),
    onEnterFallback: () => {
        if (canShowCreate.value) {
            handleCreate()
            return true
        }
        return false
    },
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

const clearSelection = () => {
    emit('update:modelValue', '')
    emit('change', '')
    emit('clear')
}

watch(
    () => props.creating,
    (newVal, oldVal) => {
        if (oldVal === true && newVal === false && isOpen.value) {
            close({ restoreFocus: true })
        }
    }
)

const focus = () => {
    triggerRef.value?.focus?.()
}

defineExpose({ focus, open, close })
</script>
