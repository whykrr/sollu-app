<template>
    <div ref="dropdownRef" class="relative inline-block text-left select-none shrink-0">
        <button
            ref="triggerRef"
            type="button"
            class="btn btn-sm h-[30px] bg-white border border-gray-200 hover:border-gray-300 rounded-lg inline-flex items-center gap-1.5 transition cursor-pointer"
            :class="
                hasActiveValue
                    ? 'border-primary-300 bg-primary-50/40 text-primary-800 font-semibold'
                    : 'text-neutral-700 font-medium'
            "
            @click="toggle"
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
            @close="close"
        >
            <!-- Search within dropdown if options > 6 -->
            <template v-if="isSearchable" #search>
                <input
                    ref="searchInputRef"
                    v-model="searchQuery"
                    type="text"
                    class="form w-full text-base sm:text-xs sm:h-[30px]"
                    :placeholder="`Cari ${label.toLowerCase()}...`"
                />
            </template>

            <!-- Default / Reset Option -->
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

            <!-- Filtered Options -->
            <button
                v-for="option in filteredOptions"
                :key="option.value"
                type="button"
                class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors cursor-pointer"
                :class="
                    isSelected(option.value)
                        ? 'bg-primary-50 text-primary-700 font-semibold'
                        : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100'
                "
                @click="selectOption(option.value)"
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

const selectOption = val => {
    emit('update:modelValue', val)
    emit('change', val)
    close()
}
</script>
