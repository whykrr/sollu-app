<template>
    <div class="min-h-[320px] flex flex-col items-center justify-center p-6 text-center">
        <div class="w-full max-w-md border border-red-200 bg-red-50/70 rounded-xl p-5 space-y-3">
            <div
                class="w-10 h-10 mx-auto rounded-full bg-red-100 text-red-600 flex items-center justify-center"
            >
                <FontAwesomeIcon :icon="faTriangleExclamation" />
            </div>
            <div class="space-y-1">
                <h4 class="text-sm font-semibold text-slate-800">{{ title }}</h4>
                <p class="text-xs text-slate-600">{{ message }}</p>
            </div>
            <div>
                <button type="button" class="btn btn-main btn-sm" @click="emit('retry')">
                    <FontAwesomeIcon :icon="faRotateRight" class="mr-1.5" />
                    <span>Coba Lagi</span>
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faRotateRight, faTriangleExclamation } from '@fortawesome/free-solid-svg-icons'

defineProps({
    title: {
        type: String,
        default: 'Gagal Memuat Data',
    },
    message: {
        type: String,
        default: 'Periksa koneksimu lalu coba lagi.',
    },
})

const emit = defineEmits(['retry'])
</script>
