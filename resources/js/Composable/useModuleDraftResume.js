import axios from 'axios'
import { onMounted } from 'vue'
import { usePopUpStore } from '@/store/popup'
import { useToastStore } from '@/store/toast'

/**
 * Checks URL query `?draft=<uuid>` on module Index mount and opens the module form drawer
 * using the centralized PopUpPage skeleton loader (domain-drawer-ux compliant).
 */
export function useModuleDraftResume({
    documentType = null,
    onOpenDraft, // async ({ draft, signal }) => void OR (draft) => void
    matchTypes = null, // optional array of draft document_type values accepted by this page
}) {
    const popUpStore = usePopUpStore()
    const toast = useToastStore()

    const clearDraftQueryParam = () => {
        try {
            const url = new URL(window.location.href)
            if (url.searchParams.has('draft')) {
                url.searchParams.delete('draft')
                window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash)
            }
        } catch {
            // ignore URL errors
        }
    }

    const resumeById = async draftId => {
        if (!draftId || typeof onOpenDraft !== 'function') return
        clearDraftQueryParam()

        try {
            const res = await axios.get(route('api.internal.drafts.show', draftId))
            const draft = res.data?.data ?? null
            if (!draft) {
                toast.addToast({
                    type: 'warning',
                    title: 'Draf Tidak Ditemukan',
                    message: 'Draf mungkin sudah diterbitkan atau dihapus.',
                })
                return
            }

            const accepted = Array.isArray(matchTypes)
                ? matchTypes
                : documentType
                  ? [documentType]
                  : null
            if (accepted && !accepted.includes(draft.document_type)) {
                return
            }

            onOpenDraft(draft)
        } catch (err) {
            toast.addToast({
                type: 'danger',
                title: 'Gagal Memuat Draf',
                message:
                    err?.response?.data?.message ||
                    'Draf tidak dapat dimuat atau sudah berpindah kepemilikan.',
            })
        }
    }

    onMounted(() => {
        try {
            const params = new URLSearchParams(window.location.search)
            const draftId = params.get('draft')
            if (draftId) {
                // Keep drawer responsive — load immediately via shared helper
                resumeById(draftId)
            }
        } catch {
            // ignore
        }
    })

    return { resumeById, popUpStore }
}
