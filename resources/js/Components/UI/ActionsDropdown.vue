<template>
    <div ref="dropdownRef" class="relative inline-block text-left shrink-0 select-none">
        <button
            ref="triggerRef"
            type="button"
            :class="[
                buttonClass ||
                    (iconOnly
                        ? 'btn btn-flat btn-sm w-[30px] h-[30px] !p-0 inline-flex items-center justify-center text-xs'
                        : 'btn btn-flat btn-sm h-[30px] inline-flex items-center gap-1.5 text-xs leading-4'),
                'cursor-pointer transition-all duration-150',
                { '!border-main/40 !bg-main/5': isOpen && !buttonClass },
            ]"
            :title="title || label"
            :aria-label="label"
            :aria-expanded="isOpen"
            @click="toggleDropdown"
        >
            <FontAwesomeIcon
                :icon="icon || (iconOnly ? faEllipsisVertical : faFolderOpen)"
                :class="[iconOnly ? 'text-sm' : 'text-xs', buttonClass ? '' : 'text-neutral-500']"
            />
            <span
                v-if="!iconOnly"
                class="text-xs leading-4 font-medium"
                :class="buttonClass ? '' : 'text-neutral-700'"
            >
                {{ label }}
            </span>
            <FontAwesomeIcon
                v-if="!iconOnly && showCaret"
                :icon="faChevronDown"
                class="text-[10px] transition-transform duration-200"
                :class="[buttonClass ? 'opacity-80' : 'text-neutral-400', { 'rotate-180': isOpen }]"
            />
        </button>

        <DropdownOverlay
            :is-open="isOpen"
            :is-mobile="isMobile"
            :floating-style="floatingStyle"
            :mobile-sheet-style="mobileSheetStyle"
            :register-menu="registerMenu"
            :title="menuTitle || label"
            menu-class="text-xs"
            @close="close"
        >
            <!-- Optional Header Slot -->
            <template v-if="$slots.header || menuTitle" #header>
                <div class="px-2.5 py-1.5 border-b border-gray-100 mb-1">
                    <slot name="header">
                        <span
                            class="text-[11px] font-bold text-neutral-400 uppercase tracking-wider"
                        >
                            {{ menuTitle }}
                        </span>
                    </slot>
                </div>
            </template>

            <!-- Custom Slot or Declarative Items -->
            <slot :close="close">
                <template v-for="(item, index) in items" :key="index">
                    <!-- Divider -->
                    <div
                        v-if="item.divider"
                        class="my-1 border-t border-gray-100 -mx-1"
                        role="separator"
                    />

                    <!-- Action Item Button -->
                    <button
                        type="button"
                        class="flex w-full items-center gap-2.5 rounded-lg px-3 py-2.5 min-h-[44px] sm:min-h-0 sm:px-2.5 sm:py-1.5 text-left transition-colors cursor-pointer group"
                        :class="[
                            item.disabled
                                ? 'opacity-40 cursor-not-allowed bg-transparent'
                                : item.danger
                                  ? 'text-rose-600 hover:bg-rose-50 hover:text-rose-700 active:bg-rose-100'
                                  : 'text-neutral-700 hover:bg-gray-50 hover:text-neutral-900 active:bg-gray-100',
                            item.class,
                        ]"
                        :disabled="item.disabled"
                        @click="handleItemClick(item)"
                    >
                        <!-- Icon -->
                        <div v-if="item.icon" class="w-4 flex items-center justify-center shrink-0">
                            <FontAwesomeIcon
                                :icon="item.icon"
                                class="text-xs transition-colors"
                                :class="
                                    item.iconClass ||
                                    (item.danger
                                        ? 'text-rose-500'
                                        : 'text-neutral-400 group-hover:text-neutral-700')
                                "
                            />
                        </div>

                        <!-- Label & Description -->
                        <div class="min-w-0 flex-1">
                            <div class="font-medium text-sm sm:text-xs leading-tight">
                                {{ item.label }}
                            </div>
                            <div
                                v-if="item.description"
                                class="text-[11px] sm:text-[10px] text-neutral-400 leading-tight mt-0.5"
                            >
                                {{ item.description }}
                            </div>
                        </div>

                        <!-- Optional Badge / Tag -->
                        <div v-if="item.badge" class="shrink-0 ml-auto">
                            <span
                                class="px-1.5 py-0.5 rounded text-[10px] font-semibold"
                                :class="item.badgeClass || 'bg-slate-100 text-slate-600'"
                            >
                                {{ item.badge }}
                            </span>
                        </div>
                    </button>
                </template>

                <div
                    v-if="items.length === 0 && !$slots.default"
                    class="px-3 py-3 text-center text-xs text-neutral-400"
                >
                    Tidak ada aksi
                </div>
            </slot>
        </DropdownOverlay>
    </div>
</template>

<script setup>
import { ref } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faEllipsisVertical, faChevronDown, faFolderOpen } from '@fortawesome/free-solid-svg-icons'
import DropdownOverlay from '@/Components/UI/DropdownOverlay.vue'
import { useFloatingDropdown } from '@/Composable/useFloatingDropdown.js'

const props = defineProps({
    label: {
        type: String,
        default: 'Opsi Data',
    },
    icon: {
        type: Object,
        default: null,
    },
    iconOnly: {
        type: Boolean,
        default: false,
    },
    showCaret: {
        type: Boolean,
        default: true,
    },
    menuTitle: {
        type: String,
        default: '',
    },
    buttonClass: {
        type: String,
        default: '',
    },
    align: {
        type: String,
        default: 'right',
        validator: value => ['left', 'right'].includes(value),
    },
    menuWidth: {
        type: Number,
        default: 190,
    },
    title: {
        type: String,
        default: '',
    },
    items: {
        type: Array,
        default: () => [],
    },
})

const dropdownRef = ref(null)

const {
    isOpen,
    isMobile,
    triggerRef,
    registerMenu,
    floatingStyle,
    mobileSheetStyle,
    toggle: toggleDropdown,
    close,
} = useFloatingDropdown({
    placement: () => (props.align === 'right' ? 'bottom-end' : 'bottom-start'),
    offset: 6,
    minWidth: () => props.menuWidth || 190,
})

const handleItemClick = item => {
    if (item.disabled) return
    const callback = item.action || item.handler
    if (typeof callback === 'function') {
        callback()
    }
    close()
}
</script>
