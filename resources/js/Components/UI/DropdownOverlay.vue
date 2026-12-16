<template>
    <Teleport to="body">
        <!-- Mobile Backdrop (< sm) -->
        <Transition
            enter-active-class="transition-opacity duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition-opacity duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="isOpen && isMobile"
                data-dropdown-overlay
                class="fixed inset-0 z-[9998] bg-slate-900/45"
                aria-hidden="true"
                @click="emit('close')"
            />
        </Transition>

        <!-- Dropdown Panel: Bottom Sheet on Mobile (< sm), Floating Popover on Desktop/Tablet (>= sm) -->
        <Transition
            :enter-active-class="
                isMobile
                    ? 'transition-transform duration-200 ease-out'
                    : 'transition duration-100 ease-out'
            "
            :enter-from-class="
                isMobile ? 'transform translate-y-full' : 'transform scale-95 opacity-0'
            "
            :enter-to-class="
                isMobile ? 'transform translate-y-0' : 'transform scale-100 opacity-100'
            "
            :leave-active-class="
                isMobile
                    ? 'transition-transform duration-150 ease-in'
                    : 'transition duration-75 ease-in'
            "
            :leave-from-class="
                isMobile ? 'transform translate-y-0' : 'transform scale-100 opacity-100'
            "
            :leave-to-class="
                isMobile ? 'transform translate-y-full' : 'transform scale-95 opacity-0'
            "
        >
            <div
                v-if="isOpen"
                :ref="setMenuEl"
                data-dropdown-overlay
                :class="[
                    isMobile
                        ? 'fixed inset-x-0 z-[9999] bg-white rounded-t-2xl shadow-2xl border-t border-slate-200 flex flex-col overflow-hidden pb-[env(safe-area-inset-bottom,0px)] focus:outline-none'
                        : 'fixed z-[9999] rounded-xl bg-white p-1.5 shadow-xl ring-1 ring-black/5 border border-gray-200 focus:outline-none flex flex-col overflow-hidden text-xs sm:text-sm',
                    menuClass,
                ]"
                :style="isMobile ? mobileSheetStyle : floatingStyle"
            >
                <!-- Mobile Drag Handle & Header -->
                <div
                    v-if="isMobile"
                    class="shrink-0 px-4 pt-2.5 pb-2 border-b border-slate-100 bg-white"
                >
                    <div class="w-10 h-1 bg-slate-300 rounded-full mx-auto mb-2" />
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-sm font-bold text-slate-800 truncate">
                            {{ title || 'Pilih Opsi' }}
                        </span>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <button
                                v-if="showDoneButton"
                                type="button"
                                class="min-h-[36px] px-3 rounded-lg bg-primary-600 text-white text-xs font-semibold hover:bg-primary-700 active:bg-primary-800 transition-colors cursor-pointer"
                                @click="emit('close')"
                            >
                                {{ doneLabel }}
                            </button>
                            <button
                                type="button"
                                class="min-w-[44px] min-h-[44px] -mr-2 flex items-center justify-center rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 active:bg-slate-200 transition-colors cursor-pointer"
                                aria-label="Tutup"
                                @click="emit('close')"
                            >
                                <FontAwesomeIcon :icon="faXmark" class="text-base" />
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Optional Header Slot (Desktop or Custom) -->
                <div v-if="$slots.header && !isMobile" class="shrink-0">
                    <slot name="header" />
                </div>

                <!-- Optional Sticky Search Slot -->
                <div
                    v-if="$slots.search"
                    class="shrink-0"
                    :class="
                        isMobile
                            ? 'px-3 pt-2.5 pb-2 border-b border-slate-100 bg-slate-50/50'
                            : 'px-1 pt-1 pb-1.5'
                    "
                >
                    <slot name="search" />
                </div>

                <!-- Scrollable Options / Content -->
                <div
                    class="flex-1 min-h-0 overflow-y-auto overscroll-contain floating-scroll"
                    :class="isMobile ? 'p-2 space-y-1 text-sm' : 'space-y-0.5'"
                >
                    <slot />
                </div>

                <!-- Optional Sticky Footer Slot -->
                <div
                    v-if="$slots.footer"
                    class="shrink-0"
                    :class="isMobile ? 'px-3 py-2.5 border-t border-slate-100 bg-white' : 'pt-1'"
                >
                    <slot name="footer" />
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<script setup>
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faXmark } from '@fortawesome/free-solid-svg-icons'

const props = defineProps({
    isOpen: {
        type: Boolean,
        required: true,
    },
    isMobile: {
        type: Boolean,
        required: true,
    },
    floatingStyle: {
        type: Object,
        default: () => ({}),
    },
    mobileSheetStyle: {
        type: Object,
        default: () => ({}),
    },
    title: {
        type: String,
        default: '',
    },
    menuClass: {
        type: String,
        default: '',
    },
    showDoneButton: {
        type: Boolean,
        default: false,
    },
    doneLabel: {
        type: String,
        default: 'Selesai',
    },
    registerMenu: {
        type: Function,
        default: null,
    },
})

const emit = defineEmits(['close'])

const setMenuEl = el => {
    if (typeof props.registerMenu === 'function') {
        props.registerMenu(el)
    }
}
</script>
