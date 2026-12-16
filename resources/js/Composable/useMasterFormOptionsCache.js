import { ref } from 'vue'
import axios from 'axios'

/**
 * Composable for caching master formOptions across drawer opens on a listing page.
 * Deduplicates concurrent requests and uses explicit `isLoaded` so empty arrays
 * (e.g., 0 modifierGroups or 0 rawMaterials) do not trigger redundant refetches.
 */
export function useMasterFormOptionsCache(initialData = {}) {
    const options = ref({ ...initialData })
    const isLoaded = ref(false)
    let inFlightPromise = null

    const loadOptions = async (url, { force = false } = {}) => {
        if (isLoaded.value && !force) {
            return options.value
        }

        if (inFlightPromise && !force) {
            return inFlightPromise
        }

        // Do not attach a single caller's AbortSignal to a shared in-flight request;
        // closing one drawer must not cancel options needed by a subsequent drawer.
        const requestPromise = axios
            .get(url)
            .then(res => {
                options.value = {
                    ...options.value,
                    ...(res.data || {}),
                }
                isLoaded.value = true
                return options.value
            })
            .finally(() => {
                if (inFlightPromise === requestPromise) {
                    inFlightPromise = null
                }
            })

        inFlightPromise = requestPromise
        return requestPromise
    }

    const syncCategories = categories => {
        if (!Array.isArray(categories) || categories.length === 0) return
        if (!isLoaded.value || !Array.isArray(options.value.categories)) {
            options.value = {
                ...options.value,
                categories: categories.map(c => ({
                    id: c.id ?? c.value,
                    name: c.name ?? c.label,
                })),
            }
        }
    }

    const appendCategory = category => {
        if (!category?.id) return
        const current = Array.isArray(options.value.categories) ? options.value.categories : []
        const exists = current.some(c => String(c.id) === String(category.id))
        if (!exists) {
            options.value = {
                ...options.value,
                categories: [...current, category].sort((a, b) =>
                    String(a.name || '').localeCompare(String(b.name || ''))
                ),
            }
        }
    }

    const invalidate = () => {
        isLoaded.value = false
    }

    return {
        options,
        isLoaded,
        loadOptions,
        syncCategories,
        appendCategory,
        invalidate,
    }
}
