<template>
    <div
        class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 rounded-lg border border-amber-200/80 bg-amber-50 px-3 py-2 text-xs text-amber-800"
    >
        <div class="flex items-center gap-2 min-w-0">
            <FontAwesomeIcon :icon="faEyeSlash" class="shrink-0 text-amber-600" />
            <span class="leading-snug">
                Laporan ini sedang disembunyikan dari menu navigasi Anda.
            </span>
        </div>
        <Link
            :href="route('settings.report-display.index')"
            class="font-semibold text-amber-900 underline underline-offset-2 hover:text-amber-700 shrink-0 whitespace-nowrap"
        >
            Atur Tampilan
        </Link>
    </div>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faEyeSlash } from '@fortawesome/free-solid-svg-icons'
</script>
