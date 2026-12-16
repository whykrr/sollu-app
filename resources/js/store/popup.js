import { markRaw } from 'vue'
import { defineStore } from 'pinia'

const DEFAULT_ERROR_TITLE = 'Gagal Memuat Data'
const DEFAULT_ERROR_MESSAGE = 'Periksa koneksimu lalu coba lagi.'

let activeAbortController = null
let activeLoader = null
let activeRequestSeq = 0

const isAbortError = (error, signal) => {
    return (
        Boolean(signal?.aborted) ||
        error?.name === 'CanceledError' ||
        error?.name === 'AbortError' ||
        error?.code === 'ERR_CANCELED'
    )
}

const cancelActiveRequest = () => {
    if (activeAbortController) {
        activeAbortController.abort()
        activeAbortController = null
    }
}

export const usePopUpStore = defineStore('popup', {
    state: () => ({
        nextInstanceKey: 1,
        activePopUp: {
            isVisible: false,
            instanceKey: 0,
            title: '',
            subTitle: null,
            size: 'md',
            component: null,
            props: {},
            events: {},
            onClose: null,
            status: 'idle', // 'idle' | 'loading' | 'ready' | 'error'
            requestKey: null,
            skeleton: 'detail', // 'form' | 'detail' | 'table'
            errorTitle: DEFAULT_ERROR_TITLE,
            errorMessage: null,
        },
    }),
    actions: {
        /**
         * Open a dynamic PopUpPage side-panel from anywhere.
         * Supports instant skeleton loading with request deduplication & AbortController.
         * @param {Object} options
         * @param {string} options.title
         * @param {string} [options.subTitle]
         * @param {string} [options.size='md'] - 'sm' | 'md' | 'lg' | 'xl' | '2xl'
         * @param {Object|Function} options.component - Vue component
         * @param {Object} [options.props] - Static or initial props passed to component
         * @param {Object} [options.events] - Event handlers passed to component
         * @param {Function} [options.onClose] - Callback when side-panel is closed
         * @param {string} [options.requestKey] - Deduplication key while request is in-flight
         * @param {'form'|'detail'|'table'} [options.skeleton='detail'] - Placeholder variant
         * @param {string} [options.errorTitle] - Heading shown if loader rejects
         * @param {(ctx: { signal: AbortSignal }) => Promise<{ props?: Object, title?: string, subTitle?: string | null } | void>} [options.loader]
         */
        open(options = {}) {
            const hasLoader = typeof options.loader === 'function'

            // Ignore duplicate rapid clicks while the exact same request is already loading
            if (
                hasLoader &&
                this.activePopUp.isVisible &&
                this.activePopUp.status === 'loading' &&
                options.requestKey &&
                options.requestKey === this.activePopUp.requestKey
            ) {
                return
            }

            cancelActiveRequest()
            activeRequestSeq += 1
            const currentSeq = activeRequestSeq
            activeLoader = hasLoader ? options.loader : null

            this.nextInstanceKey += 1
            this.activePopUp = {
                isVisible: true,
                instanceKey: this.nextInstanceKey,
                title: options.title || '',
                subTitle: options.subTitle || null,
                size: options.size || 'md',
                component: options.component ? markRaw(options.component) : null,
                props: options.props || {},
                events: options.events || options.listeners || {},
                onClose: options.onClose || null,
                status: hasLoader ? 'loading' : 'ready',
                requestKey: options.requestKey || null,
                skeleton: options.skeleton || 'detail',
                errorTitle: options.errorTitle || DEFAULT_ERROR_TITLE,
                errorMessage: null,
            }

            if (hasLoader) {
                this._runLoader(activeLoader, currentSeq)
            }
        },

        async _runLoader(loader, seq) {
            const controller = new AbortController()
            activeAbortController = controller

            try {
                const result = await loader({ signal: controller.signal })

                if (seq !== activeRequestSeq || controller.signal.aborted) {
                    return
                }

                if (result && typeof result === 'object') {
                    if (result.props && typeof result.props === 'object') {
                        this.activePopUp.props = {
                            ...this.activePopUp.props,
                            ...result.props,
                        }
                    }
                    if (result.title !== undefined) {
                        this.activePopUp.title = result.title
                    }
                    if (result.subTitle !== undefined) {
                        this.activePopUp.subTitle = result.subTitle
                    }
                }

                this.activePopUp.errorMessage = null
                this.activePopUp.status = 'ready'
            } catch (error) {
                if (seq !== activeRequestSeq || isAbortError(error, controller.signal)) {
                    return
                }

                console.error('Failed to load side drawer data:', error)
                this.activePopUp.errorMessage =
                    error?.response?.data?.message || DEFAULT_ERROR_MESSAGE
                this.activePopUp.status = 'error'
            } finally {
                if (activeAbortController === controller) {
                    activeAbortController = null
                }
            }
        },

        /**
         * Retry the active drawer loader after an error state
         */
        retry() {
            if (!activeLoader || !this.activePopUp.isVisible) {
                return
            }

            cancelActiveRequest()
            activeRequestSeq += 1
            const currentSeq = activeRequestSeq

            this.activePopUp.status = 'loading'
            this.activePopUp.errorMessage = null
            this._runLoader(activeLoader, currentSeq)
        },

        /**
         * Update active drawer header dynamically
         * @param {{ title?: string, subTitle?: string | null }} header
         */
        updateHeader(header = {}) {
            if (!this.activePopUp.isVisible) return
            if (header.title !== undefined) {
                this.activePopUp.title = header.title
            }
            if (header.subTitle !== undefined) {
                this.activePopUp.subTitle = header.subTitle
            }
        },

        /**
         * Close active PopUpPage side-panel
         */
        close() {
            cancelActiveRequest()
            activeRequestSeq += 1
            activeLoader = null

            const onClose = this.activePopUp.onClose
            this.activePopUp.isVisible = false
            this.activePopUp.component = null
            this.activePopUp.status = 'idle'
            this.activePopUp.requestKey = null
            this.activePopUp.errorMessage = null
            this.activePopUp.onClose = null

            if (typeof onClose === 'function') {
                onClose()
            }
        },
    },
})
