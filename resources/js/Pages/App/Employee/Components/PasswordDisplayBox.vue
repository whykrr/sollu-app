<template>
    <div class="space-y-3.5">
        <div
            class="bg-slate-50 border border-slate-200 rounded-xl p-4 flex flex-col items-center justify-center space-y-3"
        >
            <span class="text-[10px] font-semibold text-slate-400 uppercase tracking-wider">
                {{ label }}
            </span>
            <div
                class="font-mono text-2xl sm:text-3xl font-bold tracking-wider text-slate-900 select-all py-1 px-3 bg-white border border-slate-200 rounded-lg w-full text-center"
            >
                {{ password }}
            </div>
            <button
                type="button"
                class="btn btn-sm flex items-center gap-2 transition touch-target-sm"
                :class="
                    isCopied
                        ? 'bg-emerald-600 hover:bg-emerald-700 text-white border-transparent'
                        : 'btn-outline-main'
                "
                @click="copyPassword"
            >
                <FontAwesomeIcon :icon="isCopied ? faCheck : faCopy" />
                <span>{{ isCopied ? 'Kata Sandi Tersalin!' : 'Salin Kata Sandi' }}</span>
            </button>
        </div>

        <div
            class="p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-600 flex items-start gap-2"
        >
            <FontAwesomeIcon :icon="faInfoCircle" class="mt-0.5 shrink-0 text-slate-400" />
            <span class="text-[11px] leading-relaxed">
                Kata sandi ini hanya ditampilkan <strong>satu kali</strong> pada dialog ini.
                Pastikan Anda telah menyalin atau memberitahukannya kepada staf sebelum menutup.
            </span>
        </div>
    </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faCheck, faCopy, faInfoCircle } from '@fortawesome/free-solid-svg-icons'
import { useToastStore } from '@/store/toast'

const props = defineProps({
    password: {
        type: String,
        required: true,
    },
    label: {
        type: String,
        default: 'Kata Sandi Staf',
    },
})

const toastStore = useToastStore()
const isCopied = ref(false)

watch(
    () => props.password,
    () => {
        isCopied.value = false
    }
)

const copyPassword = async () => {
    if (!props.password) return

    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(props.password)
        } else {
            const textArea = document.createElement('textarea')
            textArea.value = props.password
            textArea.style.position = 'fixed'
            textArea.style.left = '-999999px'
            document.body.appendChild(textArea)
            textArea.focus()
            textArea.select()
            document.execCommand('copy')
            textArea.remove()
        }

        isCopied.value = true
        toastStore.success('Kata sandi berhasil disalin ke papan klip')
        setTimeout(() => {
            isCopied.value = false
        }, 2000)
    } catch (err) {
        console.error('Gagal menyalin kata sandi: ', err)
    }
}
</script>
