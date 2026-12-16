<template>
    <div v-if="hasBanner" class="space-y-2 mb-3">
        <!-- Active Draft Context Banner -->
        <div
            v-if="draftMeta"
            class="flex items-start gap-2.5 rounded-lg border border-sky-200 bg-sky-50/80 px-3 py-2 text-xs text-sky-900"
        >
            <FontAwesomeIcon :icon="faFileLines" class="mt-0.5 text-sky-600 shrink-0" />
            <div class="min-w-0 flex-1 space-y-0.5">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                    <span class="font-semibold">Melanjutkan Draf</span>
                    <span v-if="draftMeta.is_handed_over && draftMeta.assigned_by_name" class="text-sky-700">
                        • Diserahkan oleh <strong>{{ draftMeta.assigned_by_name }}</strong>
                    </span>
                </div>
                <p v-if="draftMeta.handover_note" class="text-sky-800 italic">
                    "{{ draftMeta.handover_note }}"
                </p>
            </div>
        </div>

        <!-- Non-blocking Stale Reference / Stripped File Warnings -->
        <div
            v-if="staleWarnings.length > 0"
            class="flex items-start gap-2.5 rounded-lg border border-amber-200 bg-amber-50/80 px-3 py-2 text-xs text-amber-900"
        >
            <FontAwesomeIcon :icon="faTriangleExclamation" class="mt-0.5 text-amber-600 shrink-0" />
            <ul class="min-w-0 flex-1 space-y-0.5 list-disc list-inside">
                <li v-for="(warning, idx) in staleWarnings" :key="idx">
                    {{ warning }}
                </li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFileLines, faTriangleExclamation } from '@fortawesome/free-solid-svg-icons'

const props = defineProps({
    draftMeta: { type: Object, default: null },
    staleWarnings: { type: Array, default: () => [] },
})

const hasBanner = computed(() => Boolean(props.draftMeta) || props.staleWarnings.length > 0)
</script>
