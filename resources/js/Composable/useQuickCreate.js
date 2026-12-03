import { ref } from 'vue'
import axios from 'axios'
import { useToastStore } from '@/store/toast'

/**
 * Reusable composable for inline quick-create AJAX requests without hard reload.
 *
 * @param {Object} options
 * @param {string|Function} options.url - Endpoint URL or getter returning URL
 * @param {Function} [options.onSuccess] - Callback receiving (createdResource, rawResponseData)
 * @param {string} [options.errorMessage='Gagal menambahkan data.'] - Fallback error message
 */
export function useQuickCreate({ url, onSuccess, errorMessage = 'Gagal menambahkan data.' }) {
    const isCreating = ref(false)
    const toastStore = useToastStore()

    const createItem = async payload => {
        if (isCreating.value) return null

        isCreating.value = true
        try {
            const targetUrl = typeof url === 'function' ? url() : url
            const response = await axios.post(targetUrl, payload, {
                headers: {
                    Accept: 'application/json',
                },
            })

            const created = response.data?.data ?? response.data
            if (response.data?.message) {
                toastStore.success(response.data.message)
            }

            if (typeof onSuccess === 'function') {
                onSuccess(created, response.data)
            }

            return created
        } catch (error) {
            const validationErrors = error.response?.data?.errors
            const firstValidationError = validationErrors
                ? Object.values(validationErrors).flat()[0]
                : null

            toastStore.error(firstValidationError || error.response?.data?.message || errorMessage)
            return null
        } finally {
            isCreating.value = false
        }
    }

    return {
        isCreating,
        createItem,
    }
}
