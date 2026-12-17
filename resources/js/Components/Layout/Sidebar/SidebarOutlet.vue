<template>
    <div class="relative px-2 mb-2 w-full">
        <button
            ref="triggerRef"
            type="button"
            role="combobox"
            :aria-expanded="isOpen ? 'true' : 'false'"
            :aria-haspopup="canSwitch ? 'listbox' : undefined"
            :aria-activedescendant="activeDescendantId"
            :aria-disabled="!canSwitch ? 'true' : undefined"
            class="flex w-full items-center justify-between px-3 py-2 sm:py-2.5 min-h-[44px] sm:min-h-[40px] bg-white border border-slate-200 rounded-xl outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out group touch-manipulation"
            :class="{
                'ring-2 ring-inset ring-main/20 border-main': isOpen,
                'hover:border-main/50 hover:bg-slate-50 cursor-pointer': canSwitch,
                'cursor-default': !canSwitch,
            }"
            @click.prevent="onTriggerClick"
            @keydown="onTriggerKeydown"
        >
            <div class="flex items-center gap-2.5 overflow-hidden min-w-0">
                <div
                    class="shrink-0 flex items-center justify-center rounded-lg bg-main/10 text-main h-8 w-8"
                >
                    <FontAwesomeIcon :icon="faMapMarkerAlt" class="text-xs sm:text-sm" />
                </div>
                <div class="flex flex-col text-left min-w-0">
                    <span
                        class="text-[10px] font-semibold text-slate-400 uppercase tracking-wider leading-none mb-0.5"
                    >
                        Outlet
                    </span>
                    <span
                        class="font-medium text-xs sm:text-sm text-slate-800 truncate leading-tight"
                    >
                        {{ selectedOutlet ? selectedOutlet.name : 'Semua Outlet' }}
                    </span>
                </div>
            </div>
            <div
                v-if="canSwitch"
                class="flex flex-col text-slate-400 group-hover:text-main transition-colors duration-200 pl-1 shrink-0"
            >
                <FontAwesomeIcon
                    :icon="faChevronDown"
                    class="text-xs transition-transform duration-200"
                    :class="{ 'rotate-180': isOpen }"
                />
            </div>
        </button>

        <DropdownOverlay
            :is-open="isOpen"
            :is-mobile="isMobile"
            :floating-style="floatingStyle"
            :mobile-sheet-style="mobileSheetStyle"
            :register-menu="registerMenu"
            title="Pilih Outlet"
            @close="close({ restoreFocus: true })"
        >
            <template v-if="isSearchable" #search>
                <input
                    ref="searchInputRef"
                    v-model="searchQuery"
                    type="text"
                    class="form w-full text-base sm:text-xs sm:h-[30px]"
                    placeholder="Cari outlet..."
                    :aria-activedescendant="activeDescendantId"
                    autocomplete="off"
                    @keydown="onSearchKeydown"
                />
            </template>

            <div role="listbox" aria-label="Daftar outlet" class="space-y-0.5">
                <button
                    v-for="(item, index) in filteredOptions"
                    :id="getOptionId(index)"
                    :key="item.isAll ? '__all__' : item.id"
                    type="button"
                    role="option"
                    :data-option-index="index"
                    :aria-selected="isOptionSelected(item) ? 'true' : 'false'"
                    class="w-full flex items-center justify-between gap-2 px-3 py-2.5 min-h-[44px] sm:min-h-[36px] sm:px-2.5 sm:py-1.5 rounded-lg text-sm transition-colors duration-150 touch-manipulation cursor-pointer text-left"
                    :class="[
                        isOptionSelected(item)
                            ? 'bg-main/10 text-main font-semibold'
                            : activeIndex === index
                              ? 'bg-slate-100 text-slate-900'
                              : 'text-slate-700 hover:bg-slate-50 active:bg-slate-100',
                        {
                            'ring-1 ring-inset ring-main/20':
                                activeIndex === index && isOptionSelected(item),
                        },
                    ]"
                    @mouseenter="setActiveIndex(index)"
                    @click="selectOption(item)"
                >
                    <span class="truncate">{{ item.name }}</span>
                    <FontAwesomeIcon
                        v-if="isOptionSelected(item)"
                        :icon="faCheck"
                        class="text-xs text-main shrink-0"
                    />
                </button>

                <div
                    v-if="filteredOptions.length === 0"
                    class="px-3 py-4 text-center text-xs text-slate-400"
                >
                    Outlet tidak ditemukan.
                </div>
            </div>
        </DropdownOverlay>
    </div>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faCheck, faChevronDown, faMapMarkerAlt } from '@fortawesome/free-solid-svg-icons'
import DropdownOverlay from '@/Components/UI/DropdownOverlay.vue'
import { useAuth } from '@/Composable/useAuth'
import { useFloatingDropdown } from '@/Composable/useFloatingDropdown'
import { useDropdownKeyboard } from '@/Composable/useDropdownKeyboard'

const { outlets, selectedOutlet } = useAuth()

const searchQuery = ref('')
const searchInputRef = ref(null)

const canSwitch = computed(() => outlets.value.length > 1)
const isSearchable = computed(() => outlets.value.length > 6)

const allOptions = computed(() => [
    { id: null, name: 'Semua Outlet', isAll: true },
    ...outlets.value.map(outlet => ({
        id: outlet.id,
        name: outlet.name,
        isAll: false,
    })),
])

const filteredOptions = computed(() => {
    const query = searchQuery.value.trim().toLowerCase()
    if (!query) return allOptions.value
    return allOptions.value.filter(option => option.name.toLowerCase().includes(query))
})

const isOptionSelected = item => {
    if (item.isAll) return !selectedOutlet.value
    return item.id === selectedOutlet.value?.id
}

const {
    isOpen,
    isMobile,
    triggerRef,
    menuRef,
    registerMenu,
    floatingStyle,
    mobileSheetStyle,
    shouldAutoFocusSearch,
    open,
    close,
    toggle,
} = useFloatingDropdown({
    placement: 'bottom-start',
    offset: 6,
    matchTriggerWidth: true,
    onOpen: () => {
        searchQuery.value = ''
        if (isSearchable.value && shouldAutoFocusSearch()) {
            nextTick(() => {
                searchInputRef.value?.focus({ preventScroll: true })
            })
        }
    },
    onClose: () => {
        searchQuery.value = ''
    },
})

const selectOption = item => {
    const alreadySelected = isOptionSelected(item)
    close({ restoreFocus: alreadySelected })
    if (alreadySelected) return

    const url = item.isAll ? route('switch.all') : route('switch.outlet', { id: item.id })
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            preserveState: false,
        }
    )
}

const { activeIndex, activeDescendantId, getOptionId, setActiveIndex, handleKeydown } =
    useDropdownKeyboard({
        isOpen,
        items: filteredOptions,
        getMenuEl: () => menuRef.value,
        isItemSelected: isOptionSelected,
        getItemLabel: item => item.name,
        onSelect: item => selectOption(item),
        onClose: opts => close(opts),
        idPrefix: 'sidebar-outlet',
        typeahead: true,
    })

const onTriggerClick = () => {
    if (!canSwitch.value) return
    toggle()
}

const onTriggerKeydown = event => {
    if (!canSwitch.value) return

    if (!isOpen.value) {
        if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(event.key)) {
            event.preventDefault()
            open()
        }
        return
    }

    handleKeydown(event)
}

const onSearchKeydown = event => {
    if (event.key === 'Tab') {
        close({ restoreFocus: true })
        return
    }
    handleKeydown(event)
}
</script>
