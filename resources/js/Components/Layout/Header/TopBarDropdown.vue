<template>
    <div ref="dropdownRef" class="relative">
        <slot name="trigger" :is-open="isOpen" :toggle="toggle" :close="close" :open="open" />

        <!-- Single Content Tree: Fullscreen Dialog on Mobile (< sm), Floating Popover on Desktop (>= sm) -->
        <Teleport to="body" :disabled="!isMobile">
            <Transition
                :enter-active-class="
                    isMobile
                        ? 'transition-transform duration-250 ease-out'
                        : 'transition-[opacity,transform] duration-150 ease-out'
                "
                :enter-from-class="isMobile ? 'translate-y-full' : 'opacity-0 -translate-y-1 scale-95'"
                :enter-to-class="isMobile ? 'translate-y-0' : 'opacity-100 translate-y-0 scale-100'"
                :leave-active-class="
                    isMobile
                        ? 'transition-transform duration-200 ease-in'
                        : 'transition-[opacity,transform] duration-100 ease-in'
                "
                :leave-from-class="isMobile ? 'translate-y-0' : 'opacity-100 translate-y-0 scale-100'"
                :leave-to-class="isMobile ? 'translate-y-full' : 'opacity-0 -translate-y-1 scale-95'"
            >
                <div
                    v-if="isOpen"
                    ref="panelRef"
                    :role="isMobile ? 'dialog' : undefined"
                    :aria-modal="isMobile ? 'true' : undefined"
                    :aria-label="ariaLabel || title || undefined"
                    :class="[
                        isMobile
                            ? 'fixed inset-0 z-[100] w-full h-[100dvh] bg-white flex flex-col overflow-hidden'
                            : [
                                  'absolute top-full mt-2 z-50 bg-white border border-slate-200/90 rounded-xl shadow-2xl ring-1 ring-black/5 flex flex-col overflow-hidden max-h-[min(36rem,calc(100vh-5rem))]',
                                  align === 'left'
                                      ? 'left-0 origin-top-left'
                                      : 'right-0 origin-top-right',
                                  widthClass,
                              ],
                        panelClass,
                    ]"
                >
                    <!-- Unified Header -->
                    <slot
                        v-if="shouldRenderHeader"
                        name="header"
                        :close="close"
                        :is-mobile="isMobile"
                    >
                        <div
                            :class="
                                isMobile
                                    ? 'sticky top-0 z-20 bg-white border-b border-neutral-200 px-3 py-2 pt-[max(0.5rem,env(safe-area-inset-top,0px))] flex items-center justify-between gap-2 shrink-0'
                                    : 'shrink-0 px-4 pt-3 pb-2.5 border-b border-slate-100 flex items-center justify-between gap-2'
                            "
                        >
                            <div class="flex items-center gap-1.5 min-w-0">
                                <button
                                    v-if="isMobile"
                                    type="button"
                                    class="w-11 h-11 -ml-1 flex items-center justify-center rounded-xl text-neutral-600 hover:text-neutral-900 active:bg-neutral-100 transition-colors touch-manipulation cursor-pointer shrink-0 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20"
                                    aria-label="Tutup"
                                    @click="close"
                                >
                                    <FontAwesomeIcon :icon="faClose" class="text-lg" />
                                </button>
                                <h2
                                    v-if="title"
                                    class="truncate"
                                    :class="
                                        isMobile
                                            ? 'text-lg font-bold text-neutral-900'
                                            : 'text-sm font-semibold text-neutral-900'
                                    "
                                >
                                    {{ title }}
                                </h2>
                                <slot name="header-badge" :is-mobile="isMobile" />
                            </div>

                            <div class="flex items-center gap-1.5 shrink-0">
                                <slot name="header-actions" :close="close" :is-mobile="isMobile" />
                                <button
                                    v-if="!isMobile && showCloseButton"
                                    type="button"
                                    class="w-7 h-7 flex items-center justify-center rounded-lg text-neutral-400 hover:text-neutral-600 hover:bg-neutral-100 active:bg-neutral-200 transition-colors cursor-pointer outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20"
                                    aria-label="Tutup"
                                    @click="close"
                                >
                                    <FontAwesomeIcon :icon="faClose" class="text-sm" />
                                </button>
                            </div>
                        </div>
                    </slot>

                    <!-- Optional Sticky Subheader -->
                    <div v-if="$slots.subheader" class="shrink-0">
                        <slot name="subheader" :close="close" :is-mobile="isMobile" />
                    </div>

                    <!-- Scrollable Main Body -->
                    <div
                        class="flex-1 min-h-0 overflow-y-auto overscroll-y-contain floating-scroll"
                        :class="[
                            bodyClass,
                            isMobile && !$slots.footer
                                ? 'pb-[max(1rem,env(safe-area-inset-bottom,0px))]'
                                : '',
                        ]"
                    >
                        <slot :close="close" :is-open="isOpen" :is-mobile="isMobile" />
                    </div>

                    <!-- Optional Sticky Footer -->
                    <div
                        v-if="$slots.footer"
                        class="shrink-0"
                        :class="isMobile ? 'pb-[env(safe-area-inset-bottom,0px)]' : ''"
                    >
                        <slot name="footer" :close="close" :is-mobile="isMobile" />
                    </div>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faClose } from '@fortawesome/free-solid-svg-icons'
import { useIsMobile, useOverlayLifecycle } from '@/Composable/useResponsiveOverlay'

const props = defineProps({
    title: {
        type: String,
        default: '',
    },
    ariaLabel: {
        type: String,
        default: '',
    },
    widthClass: {
        type: String,
        default: 'sm:w-80',
    },
    panelClass: {
        type: String,
        default: '',
    },
    bodyClass: {
        type: String,
        default: 'p-4',
    },
    align: {
        type: String,
        default: 'right',
        validator: value => ['left', 'right'].includes(value),
    },
    showCloseButton: {
        type: Boolean,
        default: true,
    },
    showDesktopHeader: {
        type: Boolean,
        default: true,
    },
    modelValue: {
        type: Boolean,
        default: undefined,
    },
})

const emit = defineEmits(['update:modelValue', 'open', 'close', 'toggle'])

const isMobile = useIsMobile()
const dropdownRef = ref(null)
const panelRef = ref(null)
const internalIsOpen = ref(props.modelValue ?? false)

const isOpen = computed(() =>
    props.modelValue !== undefined ? props.modelValue : internalIsOpen.value
)

const shouldRenderHeader = computed(() => isMobile.value || props.showDesktopHeader)

const restoreTriggerFocus = () => {
    nextTick(() => {
        const triggerEl = dropdownRef.value?.querySelector('button, a[href]')
        triggerEl?.focus?.({ preventScroll: true })
    })
}

const open = () => {
    if (isOpen.value) return
    internalIsOpen.value = true
    emit('update:modelValue', true)
    emit('toggle', true)
    emit('open')
}

const close = (opts = {}) => {
    if (!isOpen.value) return
    internalIsOpen.value = false
    emit('update:modelValue', false)
    emit('toggle', false)
    emit('close')
    if (opts?.restoreFocus) {
        restoreTriggerFocus()
    }
}

const toggle = () => {
    if (isOpen.value) {
        close()
    } else {
        open()
    }
}

const handleClickOutside = event => {
    if (!isOpen.value || isMobile.value) return
    const target = event.target
    const insideTrigger = dropdownRef.value?.contains(target)
    const insidePanel = panelRef.value?.contains(target)
    if (!insideTrigger && !insidePanel) {
        close()
    }
}

useOverlayLifecycle({
    isOpen,
    historyEnabled: isMobile,
    lockScroll: isMobile,
    escapeEnabled: isOpen,
    onClose: opts => close(opts),
})

watch(
    () => props.modelValue,
    val => {
        if (val !== undefined) {
            internalIsOpen.value = val
        }
    }
)

onMounted(() => {
    document.addEventListener('click', handleClickOutside)
})

onBeforeUnmount(() => {
    document.removeEventListener('click', handleClickOutside)
})

defineExpose({
    isOpen,
    toggle,
    close,
    open,
    dropdownRef,
})
</script>
