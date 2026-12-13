<template>
    <!-- Mobile: Compact 1-Row Horizontal Scrollable Strip -->
    <div
        class="flex sm:hidden items-stretch gap-2 overflow-x-auto snap-x snap-mandatory no-scrollbar"
    >
        <div
            v-for="card in cards"
            :key="card.key"
            class="shrink-0 snap-start min-w-[144px] bg-white px-2.5 py-2 rounded-xl border border-neutral-200/70 flex items-center gap-2"
        >
            <div
                class="w-7 h-7 rounded-lg flex items-center justify-center text-xs shrink-0"
                :class="card.iconBgClass"
            >
                <FontAwesomeIcon :icon="card.icon" />
            </div>
            <div class="min-w-0">
                <div class="text-[11px] text-neutral-500 font-medium leading-tight whitespace-nowrap">
                    {{ card.title }}
                </div>
                <div
                    class="text-sm font-bold leading-tight whitespace-nowrap"
                    :class="card.valueClass || 'text-neutral-800'"
                >
                    {{ card.value }}
                    <span
                        v-if="card.unit"
                        class="text-[11px] font-normal text-neutral-500 ml-0.5"
                    >
                        {{ card.unit }}
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- Tablet & Desktop: Standard KPI Grid -->
    <div class="hidden sm:grid gap-2" :class="desktopGridClass">
        <WidgetMini
            v-for="card in cards"
            :key="card.key"
            :icon="card.icon"
            :title="card.title"
            :variant="card.variant"
            :value-class="card.valueClass"
        >
            {{ card.value }}
            <span v-if="card.unit" class="text-xs font-normal text-neutral-500 ml-1">
                {{ card.unit }}
            </span>
        </WidgetMini>
    </div>
</template>

<script setup>
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import WidgetMini from '@/Components/Widgets/WidgetMini.vue'

defineProps({
    cards: {
        type: Array,
        default: () => [],
    },
    desktopGridClass: {
        type: String,
        default: 'sm:grid-cols-2 lg:grid-cols-4',
    },
})
</script>
