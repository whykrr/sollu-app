<template>
    <div
        tabindex="0"
        role="region"
        :aria-label="ariaLabel"
        class="border border-slate-200 rounded-lg overflow-x-auto overflow-y-hidden floating-scroll focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20"
    >
        <slot />
    </div>
</template>

<script setup>
defineProps({
    ariaLabel: {
        type: String,
        default: 'Tabel data',
    },
})
</script>
