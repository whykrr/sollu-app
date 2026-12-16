<template>
    <div class="min-h-[320px] space-y-3 animate-pulse" role="status" aria-live="polite">
        <span class="sr-only">Memuat data...</span>

        <!-- Form Variant (mirrors Product/CreateEditWrapper skeleton) -->
        <template v-if="variant === 'form'">
            <div class="space-y-2.5">
                <div class="h-4 w-28 bg-slate-200 rounded"></div>
                <div class="h-20 w-20 bg-slate-200 rounded-xl"></div>
                <div class="h-9 bg-slate-200 rounded-lg w-full"></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <div class="h-9 bg-slate-200 rounded-lg"></div>
                    <div class="h-9 bg-slate-200 rounded-lg"></div>
                </div>
            </div>

            <div class="space-y-2.5 pt-2">
                <div v-for="i in 4" :key="i" class="h-14 bg-slate-200/80 rounded-xl w-full"></div>
            </div>
        </template>

        <!-- Table / Matrix Variant -->
        <template v-else-if="variant === 'table'">
            <div class="flex items-center justify-between gap-2">
                <div class="h-5 w-44 bg-slate-200 rounded"></div>
                <div class="h-8 w-28 bg-slate-200 rounded-lg"></div>
            </div>

            <div class="border border-slate-200 rounded-lg overflow-hidden">
                <div
                    class="h-9 bg-slate-100 border-b border-slate-200 px-3 flex items-center gap-3"
                >
                    <div class="h-3 w-24 bg-slate-200 rounded"></div>
                    <div class="h-3 w-32 bg-slate-200 rounded"></div>
                    <div class="h-3 w-20 bg-slate-200 rounded ml-auto"></div>
                </div>
                <div
                    v-for="i in 6"
                    :key="i"
                    class="h-11 px-3 flex items-center gap-3 border-b border-slate-100 last:border-b-0"
                >
                    <div class="h-3.5 w-28 bg-slate-200/90 rounded"></div>
                    <div class="h-3.5 flex-1 bg-slate-200/70 rounded"></div>
                    <div class="h-3.5 w-20 bg-slate-200/90 rounded"></div>
                </div>
            </div>

            <div class="flex justify-end pt-1">
                <div class="h-8 w-40 bg-slate-200 rounded-lg"></div>
            </div>
        </template>

        <!-- Detail Variant (default) -->
        <template v-else>
            <div class="flex items-center justify-between gap-2">
                <div class="h-5 w-40 bg-slate-200 rounded"></div>
                <div class="h-6 w-24 bg-slate-200 rounded-full"></div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                <div v-for="i in 6" :key="i" class="h-14 bg-slate-200/80 rounded-lg"></div>
            </div>

            <div class="space-y-2 pt-2">
                <div class="h-4 w-32 bg-slate-200 rounded"></div>
                <div class="border border-slate-200 rounded-lg overflow-hidden">
                    <div
                        v-for="i in 4"
                        :key="i"
                        class="h-11 px-3 flex items-center justify-between gap-3 border-b border-slate-100 last:border-b-0"
                    >
                        <div class="h-3.5 w-40 bg-slate-200/80 rounded"></div>
                        <div class="h-3.5 w-20 bg-slate-200 rounded"></div>
                    </div>
                </div>
            </div>

            <div class="h-20 bg-slate-200/70 rounded-xl w-full"></div>
        </template>
    </div>
</template>

<script setup>
defineProps({
    variant: {
        type: String,
        default: 'detail',
        validator: val => ['form', 'detail', 'table'].includes(val),
    },
})
</script>
