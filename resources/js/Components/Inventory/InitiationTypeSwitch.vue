<template>
    <div class="space-y-1.5">
        <label class="block text-xs font-semibold text-slate-700">{{ label }}</label>
        <div
            role="radiogroup"
            :aria-label="label"
            class="grid grid-cols-1 sm:grid-cols-2 gap-2"
        >
            <button
                type="button"
                role="radio"
                :aria-checked="modelValue === 'push'"
                :disabled="disabled"
                class="text-left p-2.5 border rounded-lg outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out text-xs"
                :class="[
                    disabled ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer',
                    modelValue === 'push'
                        ? 'border-main bg-main/5 text-slate-900'
                        : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700',
                ]"
                @click="select('push')"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="font-bold">{{ pushTitle }}</span>
                    <span class="badge badge-warning text-[10px]">Push</span>
                </div>
                <p class="text-[11px] text-slate-500 mt-0.5">{{ pushDescription }}</p>
            </button>

            <button
                type="button"
                role="radio"
                :aria-checked="modelValue === 'pull'"
                :disabled="disabled"
                class="text-left p-2.5 border rounded-lg outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out text-xs"
                :class="[
                    disabled ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer',
                    modelValue === 'pull'
                        ? 'border-sky-600 bg-sky-50/70 text-slate-900'
                        : 'border-slate-200 bg-white hover:bg-slate-50 text-slate-700',
                ]"
                @click="select('pull')"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="font-bold">{{ pullTitle }}</span>
                    <span class="badge badge-info text-[10px]">Request</span>
                </div>
                <p class="text-[11px] text-slate-500 mt-0.5">{{ pullDescription }}</p>
            </button>
        </div>
    </div>
</template>

<script setup>
const props = defineProps({
    modelValue: {
        type: String,
        default: 'push',
    },
    label: {
        type: String,
        default: 'Jenis Dokumen',
    },
    pushTitle: {
        type: String,
        default: 'Kirim Stok',
    },
    pushDescription: {
        type: String,
        default: 'Keluarkan stok dari outlet Anda ke outlet tujuan.',
    },
    pullTitle: {
        type: String,
        default: 'Minta Stok (Request)',
    },
    pullDescription: {
        type: String,
        default: 'Ajukan permintaan stok dari outlet lain (Gudang) ke outlet Anda.',
    },
    disabled: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['update:modelValue', 'change'])

const select = value => {
    if (props.disabled || props.modelValue === value) return
    emit('update:modelValue', value)
    emit('change', value)
}
</script>
