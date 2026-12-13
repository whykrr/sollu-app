import { onMounted } from 'vue'

/**
 * Automatically open a document PopUp when navigated with `?open=<id>`,
 * then clean the query parameter from browser history without triggering a reload.
 *
 * @param {(id: string) => void} onOpen
 */
export function useAutoOpenDocument(onOpen) {
    onMounted(() => {
        if (typeof window === 'undefined') return

        const url = new URL(window.location.href)
        const docId = url.searchParams.get('open')
        if (!docId) return

        url.searchParams.delete('open')
        window.history.replaceState(window.history.state, '', url.toString())

        onOpen(docId)
    })
}
