<template>
    <Link
        v-if="href"
        :href="href"
        :class="triggerClasses"
        :title="title || ariaLabel"
        :aria-label="ariaLabel || title"
        @click="emit('click', $event)"
    >
        <FontAwesomeIcon :icon="icon" :class="iconClass" />
        <span
            v-if="badgeCount > 0"
            class="absolute top-[4px] right-[3px] sm:top-[3px] sm:right-[2px] min-w-[17px] h-[17px] px-1 inline-flex items-center justify-center rounded-full text-[10px] font-bold leading-none ring-2 ring-white pointer-events-none"
            :class="badgeToneClass"
            aria-hidden="true"
        >
            {{ badgeText }}
        </span>
    </Link>
    <button
        v-else
        type="button"
        :class="triggerClasses"
        :title="title || ariaLabel"
        :aria-label="ariaLabel || title"
        :aria-haspopup="ariaHaspopup"
        :aria-expanded="ariaExpanded"
        @click="emit('click', $event)"
    >
        <FontAwesomeIcon :icon="icon" :class="iconClass" />
        <span
            v-if="badgeCount > 0"
            class="absolute top-[4px] right-[3px] sm:top-[3px] sm:right-[2px] min-w-[17px] h-[17px] px-1 inline-flex items-center justify-center rounded-full text-[10px] font-bold leading-none ring-2 ring-white pointer-events-none"
            :class="badgeToneClass"
            aria-hidden="true"
        >
            {{ badgeText }}
        </span>
    </button>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'

const triggerClasses =
    'relative flex items-center justify-center w-11 h-11 sm:w-10 sm:h-10 rounded-full text-slate-700 hover:bg-neutral-100 active:bg-neutral-200 transition-colors duration-150 cursor-pointer touch-manipulation outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20'

const props = defineProps({
    icon: {
        type: [Object, Array, String],
        required: true,
    },
    iconClass: {
        type: String,
        default: 'text-[1.1rem]',
    },
    href: {
        type: String,
        default: '',
    },
    title: {
        type: String,
        default: '',
    },
    ariaLabel: {
        type: String,
        default: '',
    },
    ariaHaspopup: {
        type: String,
        default: undefined,
    },
    ariaExpanded: {
        type: [Boolean, String],
        default: undefined,
    },
    badgeCount: {
        type: Number,
        default: 0,
    },
    badgeTone: {
        type: String,
        default: 'main',
        validator: value => ['main', 'danger'].includes(value),
    },
})

const emit = defineEmits(['click'])

const badgeToneClass = computed(() =>
    props.badgeTone === 'danger' ? 'bg-red-500 text-white' : 'bg-main text-white'
)

const badgeText = computed(() => {
    if (props.badgeCount <= 0) return ''
    return props.badgeCount > 99 ? '99+' : String(props.badgeCount)
})
</script>
