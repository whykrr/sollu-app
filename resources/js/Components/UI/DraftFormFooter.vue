<template>
    <Teleport v-if="isMounted" to="#popUpFooter">
        <div class="flex items-center justify-between w-full gap-2">
            <!-- Left: Cancel (always safely separated) -->
            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                :disabled="processing || savingDraft"
                @click="emit('cancel')"
            >
                {{ cancelLabel }}
            </button>

            <!-- Right: Save Draft + Primary Action(s) -->
            <div class="flex items-center gap-2">
                <button
                    v-if="showDraftButton"
                    type="button"
                    class="btn btn-outline-secondary cursor-pointer"
                    :disabled="processing || savingDraft || draftDisabled"
                    title="Simpan progres sementara ke Pusat Draf tanpa validasi form"
                    aria-label="Simpan Draf"
                    @click="emit('save-draft')"
                >
                    <FontAwesomeIcon
                        :icon="savingDraft ? faSpinner : faFloppyDisk"
                        :class="{ 'animate-spin': savingDraft }"
                        class="mr-1.5"
                    />
                    <span class="hidden sm:inline">{{ draftLabel }}</span>
                    <span class="sm:hidden">Draf</span>
                </button>

                <slot name="primary" />
            </div>
        </div>
    </Teleport>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFloppyDisk, faSpinner } from '@fortawesome/free-solid-svg-icons'

defineProps({
    processing: { type: Boolean, default: false },
    savingDraft: { type: Boolean, default: false },
    showDraftButton: { type: Boolean, default: true },
    draftDisabled: { type: Boolean, default: false },
    cancelLabel: { type: String, default: 'Batal' },
    draftLabel: { type: String, default: 'Simpan Draf' },
})

const emit = defineEmits(['cancel', 'save-draft'])

const isMounted = ref(false)
onMounted(() => {
    isMounted.value = true
})
</script>
