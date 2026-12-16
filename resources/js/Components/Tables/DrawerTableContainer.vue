<template>
    <div
        class="border border-slate-200 rounded-lg overflow-hidden bg-white"
        :class="{ 'ring-2 ring-inset ring-main/10': Boolean(activeRowContext) }"
    >
        <!-- Mobile (< 640px) Active-Row Context Bar: keeps item identity visible while scrolling wide tables -->
        <div
            v-if="hasMobileContext"
            class="sm:hidden flex items-center justify-between gap-2 px-2.5 py-1.5 bg-slate-50 border-b border-slate-200 text-xs"
            aria-live="polite"
        >
            <slot name="mobile-context" :context="activeRowContext">
                <div class="min-w-0 flex items-center gap-1.5 truncate">
                    <span
                        v-if="
                            activeRowContext.index !== undefined && activeRowContext.index !== null
                        "
                        class="inline-flex items-center justify-center px-1.5 py-0.5 rounded bg-main/10 text-main text-[10px] font-bold shrink-0 tabular-nums"
                    >
                        #{{ activeRowContext.index + 1 }}
                    </span>
                    <span class="font-semibold text-slate-800 truncate">
                        {{ activeRowContext.title }}
                    </span>
                    <span
                        v-if="activeRowContext.subtitle"
                        class="text-[11px] text-slate-500 truncate shrink-0"
                    >
                        • {{ activeRowContext.subtitle }}
                    </span>
                </div>
            </slot>
        </div>

        <!-- Horizontal Scroll Container (Zero nested vertical scroll) -->
        <div class="relative">
            <!-- Left scroll cue -->
            <div
                v-if="canScrollLeft"
                aria-hidden="true"
                class="pointer-events-none absolute inset-y-0 left-0 w-3 bg-gradient-to-r from-slate-900/[0.06] to-transparent z-20 sm:hidden"
            />
            <!-- Right scroll cue -->
            <div
                v-if="canScrollRight"
                aria-hidden="true"
                class="pointer-events-none absolute inset-y-0 right-0 w-4 bg-gradient-to-l from-slate-900/[0.08] to-transparent z-20"
            />

            <div
                ref="scrollContainerRef"
                role="region"
                :aria-label="ariaLabel"
                data-drawer-table-scroll
                :data-scrolled-x="canScrollLeft ? 'true' : 'false'"
                class="overflow-x-auto overflow-y-hidden floating-scroll"
                @scroll.passive="updateScrollHints"
            >
                <slot />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, nextTick, useSlots } from 'vue'

const props = defineProps({
    ariaLabel: {
        type: String,
        default: 'Tabel data',
    },
    activeRowContext: {
        type: Object,
        default: null,
    },
})

const slots = useSlots()
const scrollContainerRef = ref(null)
const canScrollLeft = ref(false)
const canScrollRight = ref(false)

let resizeObserver = null
let mutationObserver = null

const hasMobileContext = computed(() => {
    return Boolean(props.activeRowContext || slots['mobile-context'])
})

const updateScrollHints = () => {
    const el = scrollContainerRef.value
    if (!el) return
    canScrollLeft.value = el.scrollLeft > 1
    canScrollRight.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 1
}

onMounted(() => {
    nextTick(updateScrollHints)
    if (typeof ResizeObserver !== 'undefined' && scrollContainerRef.value) {
        resizeObserver = new ResizeObserver(updateScrollHints)
        resizeObserver.observe(scrollContainerRef.value)
        const tableEl = scrollContainerRef.value.querySelector('table')
        if (tableEl) resizeObserver.observe(tableEl)
    }
    if (typeof MutationObserver !== 'undefined' && scrollContainerRef.value) {
        mutationObserver = new MutationObserver(() => {
            nextTick(updateScrollHints)
        })
        mutationObserver.observe(scrollContainerRef.value, {
            childList: true,
            subtree: true,
        })
    }
})

onBeforeUnmount(() => {
    resizeObserver?.disconnect()
    mutationObserver?.disconnect()
})

defineExpose({ scrollContainerRef, updateScrollHints })
</script>
