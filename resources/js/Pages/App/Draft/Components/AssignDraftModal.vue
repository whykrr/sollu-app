<template>
    <div class="space-y-3 py-1">
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs">
            <div class="font-semibold text-slate-800 truncate">{{ draft.title }}</div>
            <div class="text-slate-500 mt-0.5 flex flex-wrap items-center gap-x-2">
                <span>{{ draft.document_type_label }}</span>
                <span v-if="draft.outlet_name">• {{ draft.outlet_name }}</span>
            </div>
        </div>

        <div>
            <AsyncSelectField
                v-model="selectedUserId"
                label="Serahkan Kepada"
                placeholder="Cari nama atau email rekan kerja..."
                :api-url="route('api.internal.drafts.assignable-users', draft.id)"
                label-key="name"
                value-key="id"
                sublabel-key="email"
                :error="errors.assignee_id"
                required
            />
            <p class="mt-1 text-[11px] text-slate-500">
                Hanya menampilkan rekan aktif yang memiliki izin membuat dokumen ini
                <span v-if="draft.outlet_name">dan akses ke outlet {{ draft.outlet_name }}</span>.
            </p>
        </div>

        <TextareaField
            v-model="handoverNote"
            label="Catatan Serah Terima (Opsional)"
            placeholder="Misal: Tolong cek harga supplier dan konfirmasi jumlah item sebelum diajukan..."
            :rows="3"
            :error="errors.handover_note"
        />

        <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                :disabled="submitting"
                @click="emit('close')"
            >
                Batal
            </button>
            <button
                type="button"
                class="btn btn-main cursor-pointer"
                :disabled="submitting || !selectedUserId"
                @click="submitAssign"
            >
                <FontAwesomeIcon
                    :icon="submitting ? faSpinner : faShare"
                    :class="{ 'animate-spin': submitting }"
                    class="mr-1.5"
                />
                <span>Serahkan Draf</span>
            </button>
        </div>
    </div>
</template>

<script setup>
import axios from 'axios'
import { ref } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faShare, faSpinner } from '@fortawesome/free-solid-svg-icons'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import { useToastStore } from '@/store/toast'
import { useDraftStore } from '@/store/draft'

const props = defineProps({
    draft: { type: Object, required: true },
    onAssigned: { type: Function, default: null },
})

const emit = defineEmits(['close', 'success'])

const toast = useToastStore()
const draftStore = useDraftStore()

const selectedUserId = ref(null)
const handoverNote = ref('')
const submitting = ref(false)
const errors = ref({})

const submitAssign = async () => {
    if (!selectedUserId.value || submitting.value) return
    submitting.value = true
    errors.value = {}
    try {
        const res = await axios.post(route('api.internal.drafts.assign', props.draft.id), {
            assignee_id: selectedUserId.value,
            handover_note: handoverNote.value || null,
        })
        toast.addToast({
            type: 'success',
            title: 'Draf Diserahkan',
            message: res.data?.message || 'Draf berhasil diserahkan ke rekan kerja.',
        })
        draftStore.fetchCounts()
        if (typeof props.onAssigned === 'function') {
            props.onAssigned(res.data?.data)
        }
        emit('success')
    } catch (err) {
        if (err?.response?.status === 422) {
            const respErrors = err.response.data?.errors ?? {}
            errors.value = Object.fromEntries(
                Object.entries(respErrors).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v])
            )
        } else {
            toast.addToast({
                type: 'danger',
                title: 'Gagal Menyerahkan Draf',
                message: err?.response?.data?.message || 'Terjadi kendala saat menyerahkan draf.',
            })
        }
    } finally {
        submitting.value = false
    }
}
</script>
