<template>
    <Modal
        :show="show"
        title="Otorisasi Supervisor"
        size="max-w-md"
        :show-close="true"
        :close-on-backdrop="false"
        @close="handleClose"
    >
        <div class="space-y-4 text-left p-1">
            <div
                class="bg-amber-50 border border-amber-200 rounded-lg p-3 text-xs text-amber-800 space-y-1"
            >
                <div class="font-bold flex items-center gap-1.5 text-amber-900">
                    <FontAwesomeIcon :icon="faShieldHalved" class="text-amber-600" />
                    <span>Persetujuan Supervisi Diperlukan</span>
                </div>
                <p>
                    Harga jual item berada di bawah modal (COGS). Masukkan PIN Supervisor untuk
                    memberikan otorisasi instan di tempat.
                </p>
            </div>

            <div class="space-y-3">
                <AsyncSelectField
                    id="supervisor_user_id"
                    v-model="supervisorId"
                    :selected-label="supervisorName"
                    label="Pilih Supervisor"
                    placeholder="Cari Supervisor..."
                    api-url="/api/internal/employees/search"
                    size="sm"
                    required
                    @update:selected-label="supervisorName = $event"
                />

                <div class="space-y-1">
                    <PinField
                        v-model="supervisorPin"
                        label="PIN Keamanan Supervisor (6 Digit)"
                        :error="errorMessage"
                    />
                </div>
            </div>
        </div>

        <template #footer>
            <div class="flex items-center justify-end gap-2 w-full">
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px]"
                    @click="handleClose"
                >
                    Batal
                </button>
                <button
                    type="button"
                    class="btn btn-main btn-sm h-[30px] inline-flex items-center gap-1.5"
                    :disabled="!supervisorPin || supervisorPin.length < 4"
                    @click="handleConfirm"
                >
                    <FontAwesomeIcon :icon="faCheck" />
                    <span>Verifikasi & Otorisasi</span>
                </button>
            </div>
        </template>
    </Modal>
</template>

<script setup>
import { ref, watch } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faShieldHalved, faCheck } from '@fortawesome/free-solid-svg-icons'
import Modal from '@/Components/Notifications/Modal.vue'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import PinField from '@/Components/Form/PinField.vue'

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['close', 'authorized'])

const supervisorId = ref('')
const supervisorName = ref('')
const supervisorPin = ref('')
const errorMessage = ref('')

watch(
    () => props.show,
    isOpen => {
        if (isOpen) {
            supervisorId.value = ''
            supervisorName.value = ''
            supervisorPin.value = ''
            errorMessage.value = ''
        }
    }
)

const handleClose = () => {
    emit('close')
}

const handleConfirm = () => {
    if (!supervisorPin.value || supervisorPin.value.length < 4) {
        errorMessage.value = 'PIN supervisor minimal 4-6 digit.'
        return
    }

    emit('authorized', {
        supervisor_id: supervisorId.value || null,
        supervisor_pin: supervisorPin.value,
    })
    handleClose()
}
</script>
