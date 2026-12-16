<template>
    <aside
        class="fixed inset-0 z-50 flex justify-end p-0 sm:p-3 sm:pt-4 overflow-hidden transition-all duration-300"
        :class="
            show
                ? 'bg-slate-900/40 backdrop-blur-[2px] opacity-100 pointer-events-auto visible'
                : 'bg-transparent opacity-0 pointer-events-none invisible'
        "
        aria-labelledby="popUpTitle"
        role="dialog"
        aria-modal="true"
        @click.self="requestClose(false)"
    >
        <div
            class="w-full h-full h-[100dvh] max-w-full bg-white flex flex-col shadow-none border-0 rounded-none sm:h-full sm:w-full sm:shrink-0 sm:rounded-2xl sm:shadow-2xl sm:border sm:border-slate-200/90 overflow-hidden transform transition-transform duration-300 ease-out"
            :class="[show ? 'translate-x-0' : 'translate-x-full', computedSizeClass]"
            :aria-busy="status === 'loading' ? 'true' : undefined"
        >
            <!-- Modal Header -->
            <div
                class="modal-header shrink-0 sticky top-0 z-20 bg-white border-b border-slate-100 px-4 py-3 sm:px-5 sm:py-4 pt-[max(0.75rem,env(safe-area-inset-top,0px))] sm:rounded-t-2xl flex items-center justify-between gap-3"
            >
                <div class="font-bold min-w-0 flex-1">
                    <h2
                        id="popUpTitle"
                        class="text-base sm:text-lg font-bold text-slate-900 truncate"
                    >
                        {{ title }}
                        <span
                            v-if="subTitle"
                            class="text-slate-400 font-normal text-xs sm:text-sm ml-1 inline-block"
                        >
                            {{ subTitle }}
                        </span>
                    </h2>
                </div>
                <button
                    id="closeModalBtn"
                    type="button"
                    class="text-slate-400 hover:text-slate-700 hover:bg-slate-100 active:bg-slate-200 rounded-lg w-9 h-9 sm:w-8 sm:h-8 flex items-center justify-center transition cursor-pointer shrink-0 touch-target-sm"
                    aria-label="Tutup"
                    @click="requestClose(false)"
                >
                    <svg
                        xmlns="http://www.w3.org/2000/svg"
                        class="h-4 w-4 sm:h-5 sm:w-5"
                        viewBox="0 0 20 20"
                        fill="currentColor"
                    >
                        <path
                            fill-rule="evenodd"
                            d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z"
                            clip-rule="evenodd"
                        />
                    </svg>
                </button>
            </div>

            <!-- Modal Body -->
            <div
                class="modal-body p-4 sm:p-5 flex-1 min-h-0 overflow-y-auto overscroll-y-contain floating-scroll"
                @input="markDirty"
                @change="markDirty"
                @submit="onFormSubmit"
            >
                <DrawerSkeleton v-if="status === 'loading'" :variant="skeleton" />
                <DrawerErrorState
                    v-else-if="status === 'error'"
                    :title="errorTitle"
                    :message="errorMessage || undefined"
                    @retry="emit('retry')"
                />
                <!-- Dynamic Component Support -->
                <component
                    :is="component"
                    v-else-if="component"
                    :key="componentKey"
                    v-bind="componentProps"
                    v-on="componentEvents || {}"
                    @close="handleChildClose"
                />
                <!-- Default Slot Fallback -->
                <slot v-else />
            </div>

            <!-- Modal Footer Container (Teleport target & slot fallback) -->
            <div
                id="popUpFooter"
                class="modal-footer sticky bottom-0 z-20 bg-white border-t border-slate-100 px-4 py-3 sm:px-5 sm:py-3.5 shrink-0 empty:hidden flex items-center justify-end gap-2 sm:gap-2.5 pb-[max(0.75rem,env(safe-area-inset-bottom,0px))] sm:rounded-b-2xl"
            >
                <div
                    v-if="status === 'loading'"
                    class="flex items-center justify-between w-full gap-2"
                >
                    <button type="button" class="btn btn-flat" @click="requestClose(true)">
                        Tutup
                    </button>
                    <div class="h-8 w-32 bg-slate-200 rounded-lg animate-pulse"></div>
                </div>
                <div
                    v-else-if="status === 'error'"
                    class="flex items-center justify-between w-full gap-2"
                >
                    <button type="button" class="btn btn-flat" @click="requestClose(true)">
                        Tutup
                    </button>
                    <button type="button" class="btn btn-main" @click="emit('retry')">
                        <FontAwesomeIcon :icon="faRotateRight" class="mr-1.5" />
                        <span>Coba Lagi</span>
                    </button>
                </div>
                <slot v-else name="footer" />
            </div>
        </div>
    </aside>
</template>

<script setup>
import { computed, ref, watch, provide, onMounted, onUnmounted } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faRotateRight } from '@fortawesome/free-solid-svg-icons'
import DrawerSkeleton from '@/Components/UI/DrawerSkeleton.vue'
import DrawerErrorState from '@/Components/UI/DrawerErrorState.vue'
import { useModalStore } from '@/store/notification'
import { markFormDirty } from '@/Support/pwa-updater'
import { pushOverlay, removeOverlay, hasOverlayAbove } from '@/Support/overlay-history'

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    title: {
        type: String,
        default: '',
    },
    subTitle: {
        type: String,
        default: null,
    },
    size: {
        type: String,
        default: 'md',
    },
    // Dynamic Vue Component to render inside body
    component: {
        type: [Object, Function],
        default: null,
    },
    componentKey: {
        type: [Number, String],
        default: null,
    },
    // Props passed directly to dynamic component
    componentProps: {
        type: Object,
        default: () => ({}),
    },
    // Event handlers passed directly to dynamic component
    componentEvents: {
        type: Object,
        default: () => ({}),
    },
    status: {
        type: String,
        default: 'ready',
    },
    skeleton: {
        type: String,
        default: 'detail',
    },
    errorTitle: {
        type: String,
        default: 'Gagal Memuat Data',
    },
    errorMessage: {
        type: String,
        default: null,
    },
})

const emit = defineEmits(['close', 'retry'])

const modalStore = useModalStore()
const isDirty = ref(false)
const isSubmitting = ref(false)
const registeredDraftSaver = ref(null)
const pwaDirtyKey = Symbol('PopUpPage')
const overlayId = Symbol('PopUpPageOverlay')

watch(isDirty, newVal => {
    markFormDirty(pwaDirtyKey, Boolean(newVal))
})

const markDirty = () => {
    if (props.status === 'loading' || props.status === 'error') {
        return
    }
    isDirty.value = true
}

const onFormSubmit = () => {
    isSubmitting.value = true
}

provide('popUpIsDirty', isDirty)
provide('setPopUpDirty', val => {
    isDirty.value = val
})
provide('registerPopUpDraftSaver', fn => {
    registeredDraftSaver.value = typeof fn === 'function' ? fn : null
})

const closePage = () => {
    isDirty.value = false
    isSubmitting.value = false
    registeredDraftSaver.value = null
    emit('close')
}

const closeFromNavigation = () => {
    closePage()
}

const handleOverlayBack = () => {
    // Allow immediate close while loading/error, submitting, or clean
    if (
        props.status === 'loading' ||
        props.status === 'error' ||
        isSubmitting.value ||
        !isDirty.value
    ) {
        closePage()
        return true
    }

    // Keep history entry in sync while dirty confirmation dialog is open
    requestClose(false)
    return false
}

// Reset dirty & submitting status whenever drawer opens or swaps component (Detail -> Edit)
watch(
    () => props.componentKey,
    () => {
        if (props.show) {
            isDirty.value = false
            isSubmitting.value = false
            registeredDraftSaver.value = null
        }
    }
)

// Register single history entry per drawer session (transitions inside drawer keep same entry)
watch(
    () => props.show,
    newVal => {
        if (newVal) {
            isDirty.value = false
            isSubmitting.value = false
            pushOverlay({
                id: overlayId,
                onBack: handleOverlayBack,
                onForceReset: closeFromNavigation,
            })
        } else {
            isDirty.value = false
            isSubmitting.value = false
            removeOverlay(overlayId)
        }
    },
    { immediate: true }
)

/**
 * Handle close requests with dirty validation guard
 * @param {boolean} force - If true, bypasses dirty confirmation
 */
const requestClose = (force = false) => {
    if (
        force ||
        props.status === 'loading' ||
        props.status === 'error' ||
        isSubmitting.value ||
        !isDirty.value
    ) {
        closePage()
        return
    }

    const saver = registeredDraftSaver.value
    modalStore.confirm({
        title: 'Perubahan Belum Disimpan',
        message: saver
            ? 'Kamu memiliki perubahan data yang belum disimpan. Mau simpan sebagai draf di Pusat Draf sebelum keluar?'
            : 'Kamu memiliki perubahan data yang belum disimpan. Yakin mau membatalkan dan keluar dari formulir ini?',
        type: 'warning',
        confirmText: 'Ya, Buang Perubahan',
        cancelText: 'Lanjut Mengisi',
        confirmClass: 'btn-danger bg-rose-600 hover:bg-rose-700 text-white',
        secondaryText: saver ? 'Simpan ke Draf' : null,
        secondaryClass: 'btn-outline-secondary',
        onSecondary: saver
            ? async () => {
                  const ok = await saver()
                  if (ok === false) return false
                  closePage()
                  return true
              }
            : null,
        onConfirm: () => {
            closePage()
        },
        onCancel: () => {
            // Stay on the form, keep dirty state
        },
    })
}

const handleChildClose = payload => {
    const isForce = payload === true || (typeof payload === 'object' && payload?.force === true)
    requestClose(isForce)
}

// Handle global Escape key press
const handleKeyDown = e => {
    if (e.key === 'Escape' && props.show) {
        if (!modalStore.activeModal.isVisible && !hasOverlayAbove(overlayId)) {
            e.preventDefault()
            requestClose(false)
        }
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleKeyDown)
})

onUnmounted(() => {
    markFormDirty(pwaDirtyKey, false)
    removeOverlay(overlayId)
    window.removeEventListener('keydown', handleKeyDown)
})

const sizeClasses = {
    sm: 'sm:max-w-md',
    md: 'sm:max-w-lg',
    lg: 'sm:max-w-xl lg:max-w-2xl',
    xl: 'sm:max-w-2xl lg:max-w-4xl',
    '2xl': 'sm:max-w-3xl lg:max-w-5xl',
}

const computedSizeClass = computed(() => {
    if (sizeClasses[props.size]) {
        return sizeClasses[props.size]
    }
    if (props.size && props.size.startsWith('max-w-')) {
        return `sm:${props.size}`
    }
    return props.size || 'sm:max-w-lg'
})
</script>
