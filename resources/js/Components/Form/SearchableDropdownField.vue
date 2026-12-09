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
                class="form w-full text-left flex items-center justify-between transition cursor-pointer select-none"
                :class="[
                    { sm: size === 'sm', lg: size === 'lg', adaptive: size === 'adaptive' },
                    { 'is-invalid': error, 'is-valid': success },
                    { 'opacity-60 cursor-not-allowed bg-slate-50': disabled },
                    { 'text-slate-400': !hasActiveValue },
                ]"
                :disabled="disabled"
                @click="toggle"
                @keydown.down.prevent="openAndFocus"
                @keydown.esc.prevent="close"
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

                <div class="flex items-center gap-1.5 shrink-0 ml-2">
                    <button
                        v-if="clearable && hasActiveValue && !disabled"
                        type="button"
                        class="text-neutral-400 hover:text-danger text-xs p-0.5 rounded transition cursor-pointer"
                        title="Hapus pilihan"
                        @click.stop="clearSelection"
                    >
                        ✕
                    </button>
                    <FontAwesomeIcon
                        :icon="faChevronDown"
                        class="text-[10px] text-neutral-400 transition-transform duration-200"
                        :class="{ 'rotate-180': isOpen }"
                    />
                </div>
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
            @close="close"
        >
            <template v-if="isSearchable" #search>
                <div class="relative flex items-center">
                    <input
                        ref="searchInputRef"
                        v-model="searchQuery"
                        type="text"
                        class="form w-full pr-8 text-base sm:text-xs sm:h-[30px]"
                        :placeholder="searchPlaceholder"
                        @keydown.esc.stop="close"
                        @keydown.enter.prevent="handleEnterKey"
                    />
                    <button
                        v-if="searchQuery"
                        type="button"
                        class="absolute right-2 text-neutral-400 hover:text-neutral-600 text-xs p-1 cursor-pointer"
                        @click="searchQuery = ''"
                    >
                        ✕
                    </button>
                </div>
            </template>

            <button
                v-if="showAllOption"
                type="button"
                class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors cursor-pointer"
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
                v-for="option in filteredOptions"
                :key="option.value"
                type="button"
                class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors cursor-pointer"
                :class="[
                    isSelected(option.value)
                        ? 'bg-primary-50 text-primary-700 font-semibold'
                        : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100',
                    { 'opacity-50 cursor-not-allowed': option.disabled },
                ]"
                :disabled="option.disabled"
                @click="selectOption(option.value)"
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
const searchQuery = ref('')
const containerRef = ref(null)
const searchInputRef = ref(null)

const {
    isOpen,
    isMobile,
    triggerRef,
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

const openAndFocus = () => {
    if (!isOpen.value) {
        open()
    }
}

const selectOption = val => {
    emit('update:modelValue', val)
    emit('change', val)
    close()
}

const clearSelection = () => {
    emit('update:modelValue', '')
    emit('change', '')
    emit('clear')
}

const handleCreate = () => {
    if (!canShowCreate.value || props.creating) return
    emit('create', searchQuery.value.trim())
}

const handleEnterKey = () => {
    if (canShowCreate.value) {
        handleCreate()
    }
}

watch(
    () => props.creating,
    (newVal, oldVal) => {
        if (oldVal === true && newVal === false && isOpen.value) {
            close()
        }
    }
)
</script>
