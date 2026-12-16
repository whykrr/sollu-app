import axios from 'axios'
import { ref, computed, inject, onUnmounted, isRef, unref } from 'vue'
import { useDraftStore } from '@/store/draft'
import { useToastStore } from '@/store/toast'
import { usePopUpStore } from '@/store/popup'

/**
 * Strip non-serializable binary objects (File / Blob) recursively so draft payload
 * always remains pure lightweight JSON.
 */
function sanitizeDraftPayload(value, tracker = { stripped: false }) {
    if (value === null || value === undefined) return value
    if (typeof File !== 'undefined' && value instanceof File) {
        tracker.stripped = true
        return null
    }
    if (typeof Blob !== 'undefined' && value instanceof Blob) {
        tracker.stripped = true
        return null
    }
    if (Array.isArray(value)) {
        return value
            .map(item => sanitizeDraftPayload(item, tracker))
            .filter(item => item !== undefined)
    }
    if (typeof value === 'object') {
        const plain = {}
        for (const [k, v] of Object.entries(value)) {
            if (typeof v === 'function') continue
            // Skip transient browser blob preview URLs
            if (k === 'preview_url' && typeof v === 'string' && v.startsWith('blob:')) {
                tracker.stripped = true
                continue
            }
            plain[k] = sanitizeDraftPayload(v, tracker)
        }
        return plain
    }
    return value
}

/**
 * Unified composable connecting any Sollu form drawer to Pusat Draf Dokumen.
 */
export function useDocumentDraft({
    documentType,
    isEdit = false,
    initialDraft = null,
    getPayload,
    getOutletId = () => null,
    getSummaryMeta = () => ({}),
    getTitle = () => null,
    hasBinaryFiles = () => false,
    onSaved = null,
}) {
    const draftStore = useDraftStore()
    const toast = useToastStore()
    const popUpStore = usePopUpStore()
    const setPopUpDirty = inject('setPopUpDirty', null)
    const registerPopUpDraftSaver = inject('registerPopUpDraftSaver', null)

    const initialObj = isRef(initialDraft) ? initialDraft.value : initialDraft
    const activeDraftId = ref(initialObj?.id ?? null)
    const draftMeta = ref(initialObj ?? null)
    const staleWarnings = ref(
        Array.isArray(initialObj?.stale_warnings) ? initialObj.stale_warnings : []
    )
    const savingDraft = ref(false)

    const canUseDraft = computed(() => !unref(isEdit))

    const saveDraft = async ({ closeOnSuccess = true } = {}) => {
        if (!canUseDraft.value || savingDraft.value) {
            return false
        }

        savingDraft.value = true
        try {
            const rawPayload = typeof getPayload === 'function' ? getPayload() : {}
            const tracker = { stripped: Boolean(hasBinaryFiles()) }
            const cleanPayload = sanitizeDraftPayload(rawPayload, tracker)
            const extraMeta = typeof getSummaryMeta === 'function' ? getSummaryMeta() || {} : {}
            const summaryMeta = {
                ...extraMeta,
                has_stripped_files: Boolean(extraMeta.has_stripped_files || tracker.stripped),
            }

            const body = {
                document_type: documentType,
                outlet_id: typeof getOutletId === 'function' ? getOutletId() || null : null,
                title: typeof getTitle === 'function' ? getTitle() || null : null,
                payload: cleanPayload && typeof cleanPayload === 'object' ? cleanPayload : {},
                summary_meta: summaryMeta,
            }

            const res = activeDraftId.value
                ? await axios.put(route('api.internal.drafts.update', activeDraftId.value), body)
                : await axios.post(route('api.internal.drafts.store'), body)

            const saved = res.data?.data ?? null
            if (saved?.id) {
                activeDraftId.value = saved.id
                draftMeta.value = saved
            }

            const message = tracker.stripped
                ? 'Draf tersimpan ke Pusat Draf. Catatan: berkas foto/lampiran perlu dipilih ulang saat menerbitkan.'
                : 'Draf berhasil disimpan ke Pusat Draf.'

            toast.addToast({
                type: 'success',
                title: 'Draf Tersimpan',
                message,
            })

            draftStore.fetchCounts()

            if (setPopUpDirty) {
                setPopUpDirty(false)
            }

            if (typeof onSaved === 'function') {
                onSaved(saved)
            } else if (closeOnSuccess) {
                popUpStore.close()
            }

            return true
        } catch (err) {
            toast.addToast({
                type: 'danger',
                title: 'Gagal Menyimpan Draf',
                message:
                    err?.response?.data?.message ||
                    'Terjadi kendala saat menyimpan draf. Silakan coba lagi.',
            })
            return false
        } finally {
            savingDraft.value = false
        }
    }

    // Register draft saver with PopUpPage dirty guard when in Create mode
    const draftSaverFn = () => saveDraft({ closeOnSuccess: false })
    if (registerPopUpDraftSaver && canUseDraft.value) {
        registerPopUpDraftSaver(draftSaverFn)
    }

    onUnmounted(() => {
        if (registerPopUpDraftSaver) {
            registerPopUpDraftSaver(null)
        }
    })

    const applyDraftId = data => {
        if (!activeDraftId.value) return data
        return { ...data, draft_id: activeDraftId.value }
    }

    const onPublished = () => {
        activeDraftId.value = null
        draftMeta.value = null
        staleWarnings.value = []
        draftStore.fetchCounts()
    }

    return {
        activeDraftId,
        draftMeta,
        staleWarnings,
        savingDraft,
        canUseDraft,
        saveDraft,
        draftSaverFn: canUseDraft.value ? draftSaverFn : null,
        applyDraftId,
        onPublished,
    }
}
