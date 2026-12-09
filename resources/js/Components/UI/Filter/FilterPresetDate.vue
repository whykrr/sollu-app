<template>
    <div class="flex items-center gap-1.5 select-none shrink-0">
        <!-- Preset Selector Dropdown -->
        <div ref="presetDropdownRef" class="relative inline-block text-left">
            <button
                ref="presetTriggerRef"
                type="button"
                class="btn btn-sm h-[30px] bg-white border border-gray-200 hover:border-gray-300 text-neutral-700 font-medium rounded-lg inline-flex items-center gap-1.5 transition cursor-pointer"
                @click="togglePresetDropdown"
            >
                <span class="text-xs leading-4">{{ activePresetLabel }}</span>
                <FontAwesomeIcon
                    :icon="faChevronDown"
                    class="text-[10px] text-neutral-400 transition-transform duration-200"
                    :class="{ 'rotate-180': isPresetOpen }"
                />
            </button>

            <DropdownOverlay
                :is-open="isPresetOpen"
                :is-mobile="isMobilePreset"
                :floating-style="presetFloatingStyle"
                :mobile-sheet-style="presetMobileSheetStyle"
                :register-menu="registerPresetMenu"
                title="Periode Tanggal"
                @close="closePreset"
            >
                <button
                    v-for="preset in presetOptions"
                    :key="preset.value"
                    type="button"
                    class="flex w-full items-center justify-between rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors cursor-pointer"
                    :class="
                        currentPreset === preset.value
                            ? 'bg-primary-50 text-primary-700 font-semibold'
                            : 'text-neutral-700 hover:bg-gray-50 active:bg-gray-100'
                    "
                    @click="selectPreset(preset.value)"
                >
                    <span>{{ preset.label }}</span>
                    <FontAwesomeIcon
                        v-if="currentPreset === preset.value"
                        :icon="faCheck"
                        class="text-xs text-primary-600"
                    />
                </button>
            </DropdownOverlay>
        </div>

        <!-- Date Range Display & Popover Trigger -->
        <div v-if="showRangeDisplay" ref="rangeDropdownRef" class="relative inline-block text-left">
            <button
                ref="rangeTriggerRef"
                type="button"
                class="btn btn-sm h-[30px] bg-white border border-gray-200 hover:border-gray-300 text-neutral-700 font-normal rounded-lg inline-flex items-center gap-1.5 transition cursor-pointer"
                @click="toggleRangeDropdown"
            >
                <FontAwesomeIcon :icon="faCalendarAlt" class="text-xs text-neutral-400" />
                <span class="text-xs leading-4">{{ formattedRangeLabel }}</span>
                <FontAwesomeIcon
                    :icon="faChevronDown"
                    class="text-[10px] text-neutral-400 transition-transform duration-200"
                    :class="{ 'rotate-180': isRangeOpen }"
                />
            </button>

            <!-- Custom Date Range Popover / Mobile Bottom Sheet -->
            <DropdownOverlay
                :is-open="isRangeOpen"
                :is-mobile="isMobileRange"
                :floating-style="rangeFloatingStyle"
                :mobile-sheet-style="rangeMobileSheetStyle"
                :register-menu="registerRangeMenu"
                title="Pilih Rentang Tanggal"
                :menu-class="isMobileRange ? '' : 'p-3 space-y-3'"
                @close="closeRange"
            >
                <div class="space-y-3 sm:space-y-2.5 p-1 sm:p-0">
                    <div
                        v-if="!isMobileRange"
                        class="text-xs font-bold text-neutral-800 uppercase tracking-wider"
                    >
                        Pilih Rentang Tanggal
                    </div>

                    <div class="space-y-2.5 sm:space-y-2">
                        <div class="space-y-1">
                            <label
                                class="block text-xs sm:text-[11px] font-medium text-neutral-500"
                            >
                                Dari Tanggal
                            </label>
                            <input
                                v-model="tempStartDate"
                                type="date"
                                class="form w-full text-base sm:text-xs sm:h-[30px]"
                            />
                        </div>
                        <div class="space-y-1">
                            <label
                                class="block text-xs sm:text-[11px] font-medium text-neutral-500"
                            >
                                Sampai Tanggal
                            </label>
                            <input
                                v-model="tempEndDate"
                                type="date"
                                class="form w-full text-base sm:text-xs sm:h-[30px]"
                            />
                        </div>
                    </div>

                    <div
                        class="flex items-center justify-end gap-2 sm:gap-1.5 pt-2 sm:pt-1 border-t border-gray-100"
                    >
                        <button
                            type="button"
                            class="btn min-h-[44px] sm:min-h-0 sm:btn-xs border border-gray-200 hover:bg-gray-50 text-neutral-600 rounded-lg sm:rounded-md px-4 sm:px-2.5"
                            @click="closeRange"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            class="btn min-h-[44px] sm:min-h-0 sm:btn-xs btn-highlight-main rounded-lg sm:rounded-md px-4 sm:px-2.5"
                            @click="applyCustomRange"
                        >
                            Terapkan
                        </button>
                    </div>
                </div>
            </DropdownOverlay>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faCalendarAlt, faChevronDown, faCheck } from '@fortawesome/free-solid-svg-icons'
import DropdownOverlay from '@/Components/UI/DropdownOverlay.vue'
import { useFloatingDropdown } from '@/Composable/useFloatingDropdown.js'

const props = defineProps({
    modelValue: {
        type: String,
        default: 'this_month',
    },
    startDate: {
        type: String,
        default: '',
    },
    endDate: {
        type: String,
        default: '',
    },
    showRangeDisplay: {
        type: Boolean,
        default: true,
    },
})

const emit = defineEmits(['update:modelValue', 'update:startDate', 'update:endDate', 'change'])

const presetDropdownRef = ref(null)
const rangeDropdownRef = ref(null)

const {
    isOpen: isPresetOpen,
    isMobile: isMobilePreset,
    triggerRef: presetTriggerRef,
    registerMenu: registerPresetMenu,
    floatingStyle: presetFloatingStyle,
    mobileSheetStyle: presetMobileSheetStyle,
    open: openPreset,
    close: closePreset,
} = useFloatingDropdown({
    placement: 'bottom-start',
    offset: 6,
    minWidth: 176,
})

const {
    isOpen: isRangeOpen,
    isMobile: isMobileRange,
    triggerRef: rangeTriggerRef,
    registerMenu: registerRangeMenu,
    floatingStyle: rangeFloatingStyle,
    mobileSheetStyle: rangeMobileSheetStyle,
    open: openRange,
    close: closeRange,
} = useFloatingDropdown({
    placement: 'bottom-start',
    offset: 6,
    minWidth: 288,
})

const currentPreset = ref(props.modelValue || 'this_month')
const activeStartDate = ref(props.startDate || '')
const activeEndDate = ref(props.endDate || '')

const tempStartDate = ref('')
const tempEndDate = ref('')

const presetOptions = [
    { value: 'today', label: 'Hari Ini' },
    { value: 'yesterday', label: 'Kemarin' },
    { value: 'last_7_days', label: '7 Hari Terakhir' },
    { value: 'last_30_days', label: '30 Hari Terakhir' },
    { value: 'this_month', label: 'Bulan Ini' },
    { value: 'last_month', label: 'Bulan Lalu' },
    { value: 'this_year', label: 'Tahun Ini' },
    { value: 'custom', label: 'Kustom' },
]

const activePresetLabel = computed(() => {
    return presetOptions.find(p => p.value === currentPreset.value)?.label || 'Bulan Ini'
})

const formatDateIndo = dateStr => {
    if (!dateStr) return ''
    const parts = dateStr.split('-')
    if (parts.length !== 3) return dateStr
    const [year, month, day] = parts
    const monthNames = [
        'Jan',
        'Feb',
        'Mar',
        'Apr',
        'Mei',
        'Jun',
        'Jul',
        'Agu',
        'Sep',
        'Okt',
        'Nov',
        'Des',
    ]
    const mIdx = parseInt(month, 10) - 1
    return `${parseInt(day, 10)} ${monthNames[mIdx] || month}`
}

const formattedRangeLabel = computed(() => {
    if (activeStartDate.value && activeEndDate.value) {
        return `${formatDateIndo(activeStartDate.value)} - ${formatDateIndo(activeEndDate.value)}`
    }
    if (activeStartDate.value) {
        return `Sejak ${formatDateIndo(activeStartDate.value)}`
    }
    if (activeEndDate.value) {
        return `Hingga ${formatDateIndo(activeEndDate.value)}`
    }
    return 'Pilih Tanggal'
})

const padZero = num => String(num).padStart(2, '0')
const toYmd = date =>
    `${date.getFullYear()}-${padZero(date.getMonth() + 1)}-${padZero(date.getDate())}`

const computeRangeForPreset = presetKey => {
    const now = new Date()
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate())

    switch (presetKey) {
        case 'today':
            return {
                start: toYmd(today),
                end: toYmd(today),
            }
        case 'yesterday': {
            const yesterday = new Date(today)
            yesterday.setDate(yesterday.getDate() - 1)
            return {
                start: toYmd(yesterday),
                end: toYmd(yesterday),
            }
        }
        case 'last_7_days': {
            const past7 = new Date(today)
            past7.setDate(past7.getDate() - 6)
            return {
                start: toYmd(past7),
                end: toYmd(today),
            }
        }
        case 'last_30_days': {
            const past30 = new Date(today)
            past30.setDate(past30.getDate() - 29)
            return {
                start: toYmd(past30),
                end: toYmd(today),
            }
        }
        case 'this_month': {
            const startMonth = new Date(today.getFullYear(), today.getMonth(), 1)
            const endMonth = new Date(today.getFullYear(), today.getMonth() + 1, 0)
            return {
                start: toYmd(startMonth),
                end: toYmd(endMonth),
            }
        }
        case 'last_month': {
            const startLastMonth = new Date(today.getFullYear(), today.getMonth() - 1, 1)
            const endLastMonth = new Date(today.getFullYear(), today.getMonth(), 0)
            return {
                start: toYmd(startLastMonth),
                end: toYmd(endLastMonth),
            }
        }
        case 'this_year': {
            const startYear = new Date(today.getFullYear(), 0, 1)
            const endYear = new Date(today.getFullYear(), 11, 31)
            return {
                start: toYmd(startYear),
                end: toYmd(endYear),
            }
        }
        case 'custom':
        default:
            return {
                start: activeStartDate.value,
                end: activeEndDate.value,
            }
    }
}

// Inisialisasi awal tanggal jika belum diisi
if (!activeStartDate.value && !activeEndDate.value && currentPreset.value !== 'custom') {
    const initialRange = computeRangeForPreset(currentPreset.value)
    activeStartDate.value = initialRange.start
    activeEndDate.value = initialRange.end
}

watch(
    () => [props.modelValue, props.startDate, props.endDate],
    ([newPreset, newStart, newEnd]) => {
        if (newPreset && newPreset !== currentPreset.value) {
            currentPreset.value = newPreset
        }
        if (newStart !== undefined && newStart !== null && newStart !== '') {
            activeStartDate.value = newStart
        } else if (newPreset && newPreset !== 'custom') {
            activeStartDate.value = computeRangeForPreset(newPreset).start
        }
        if (newEnd !== undefined && newEnd !== null && newEnd !== '') {
            activeEndDate.value = newEnd
        } else if (newPreset && newPreset !== 'custom') {
            activeEndDate.value = computeRangeForPreset(newPreset).end
        }
    }
)

const togglePresetDropdown = () => {
    if (isPresetOpen.value) {
        closePreset()
    } else {
        closeRange()
        openPreset()
    }
}

const toggleRangeDropdown = () => {
    if (isRangeOpen.value) {
        closeRange()
    } else {
        closePreset()
        tempStartDate.value = activeStartDate.value
        tempEndDate.value = activeEndDate.value
        openRange()
    }
}

const selectPreset = presetVal => {
    currentPreset.value = presetVal
    closePreset()

    if (presetVal === 'custom') {
        tempStartDate.value = activeStartDate.value
        tempEndDate.value = activeEndDate.value
        openRange()
        return
    }

    const { start, end } = computeRangeForPreset(presetVal)
    activeStartDate.value = start
    activeEndDate.value = end

    emit('update:modelValue', presetVal)
    emit('update:startDate', start)
    emit('update:endDate', end)
    emit('change', { preset: presetVal, startDate: start, endDate: end })
}

const applyCustomRange = () => {
    currentPreset.value = 'custom'
    activeStartDate.value = tempStartDate.value
    activeEndDate.value = tempEndDate.value
    closeRange()

    emit('update:modelValue', 'custom')
    emit('update:startDate', activeStartDate.value)
    emit('update:endDate', activeEndDate.value)
    emit('change', {
        preset: 'custom',
        startDate: activeStartDate.value,
        endDate: activeEndDate.value,
    })
}
</script>
