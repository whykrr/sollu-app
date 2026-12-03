<template>
    <Modal
        :show="show"
        :title="modalTitle"
        type="success"
        size="max-w-md"
        :close-on-backdrop="false"
        @close="handleClose"
    >
        <div class="space-y-3.5">
            <p class="text-xs text-slate-600 leading-relaxed">
                Akun dashboard web untuk staf
                <strong class="text-slate-800 font-semibold">{{
                    credentials?.name || 'ini'
                }}</strong>
                <template v-if="credentials?.email">
                    (<span class="font-medium text-slate-700">{{ credentials.email }}</span
                    >)
                </template>
                {{
                    credentials?.mode === 'activated'
                        ? 'telah diaktifkan. Silakan salin dan berikan kata sandi default ini kepada staf:'
                        : 'berhasil dibuat. Silakan salin dan berikan kata sandi default ini kepada staf:'
                }}
            </p>

            <PasswordDisplayBox
                v-if="credentials?.password"
                :password="credentials.password"
                label="Kata Sandi Default Staf"
            />
        </div>

        <template #footer>
            <div class="flex items-center justify-end w-full">
                <button type="button" class="btn btn-main btn-sm" @click="handleClose">
                    Selesai & Tutup
                </button>
            </div>
        </template>
    </Modal>
</template>

<script setup>
import { computed } from 'vue'
import Modal from '@/Components/Notifications/Modal.vue'
import PasswordDisplayBox from './PasswordDisplayBox.vue'

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    credentials: {
        type: Object,
        default: null,
    },
})

const emit = defineEmits(['update:show', 'close'])

const modalTitle = computed(() =>
    props.credentials?.mode === 'activated'
        ? 'Akses Dashboard Web Diaktifkan'
        : 'Kata Sandi Default Pegawai'
)

const handleClose = () => {
    emit('update:show', false)
    emit('close')
}
</script>
