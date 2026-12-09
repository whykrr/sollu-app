<template>
    <Transition
        enter-active-class="transition duration-200 ease-out"
        enter-from-class="translate-y-4 opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition duration-150 ease-in"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-4 opacity-0"
    >
        <div
            v-if="showBanner"
            role="status"
            aria-live="polite"
            class="fixed bottom-[max(1rem,env(safe-area-inset-bottom,0px))] right-4 left-4 sm:left-auto sm:w-auto sm:max-w-md z-50 bg-slate-900 text-white border border-slate-700 rounded-xl px-4 py-3 flex items-center justify-between gap-3"
        >
            <div class="flex items-center gap-2.5 min-w-0">
                <FontAwesomeIcon
                    :icon="faArrowsRotate"
                    class="text-indigo-400 text-sm shrink-0"
                    :class="{ 'animate-spin': pwaUpdateState.isReloading }"
                />
                <p class="text-xs sm:text-sm font-medium leading-snug">
                    Pembaruan aplikasi siap diterapkan setelah form selesai.
                </p>
            </div>
            <button
                type="button"
                :disabled="pwaUpdateState.isReloading"
                class="shrink-0 px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 disabled:opacity-60 text-white text-xs font-semibold transition-colors cursor-pointer"
                @click="applyPwaUpdate"
            >
                {{ pwaUpdateState.isReloading ? 'Memuat...' : 'Muat Ulang' }}
            </button>
        </div>
    </Transition>
</template>

<script setup>
import { computed } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faArrowsRotate } from '@fortawesome/free-solid-svg-icons'
import { applyPwaUpdate, pwaUpdateState } from '@/Support/pwa-updater'

const showBanner = computed(() => {
    return pwaUpdateState.updateAvailable && pwaUpdateState.isFormDirty
})
</script>
