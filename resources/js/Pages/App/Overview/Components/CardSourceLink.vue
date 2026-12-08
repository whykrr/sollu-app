<template>
    <Link
        v-if="href"
        :href="href"
        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-medium text-main bg-main/5 hover:bg-main/10 border border-main/15 transition-colors duration-150 whitespace-nowrap shrink-0"
        :title="title || label"
    >
        <span>{{ label }}</span>
        <FontAwesomeIcon :icon="faArrowUpRightFromSquare" class="text-[9px]" />
    </Link>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faArrowUpRightFromSquare } from '@fortawesome/free-solid-svg-icons'

defineProps({
    href: {
        type: String,
        default: null,
    },
    label: {
        type: String,
        default: 'Buka',
    },
    title: {
        type: String,
        default: '',
    },
})
</script>
