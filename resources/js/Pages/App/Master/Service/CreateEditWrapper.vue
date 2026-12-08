<template>
    <div v-if="isLoading" class="min-h-[450px] space-y-3 p-1">
        <!-- Pulse Skeleton Loader for Single-Page Service Drawer -->
        <div class="animate-pulse space-y-3.5">
            <!-- Basic Section Skeleton (Foto, Nama, Kategori, Tarif Layanan) -->
            <div class="space-y-2.5">
                <div class="h-4 w-24 bg-slate-200 rounded"></div>
                <div class="h-24 w-24 bg-slate-200 rounded-xl"></div>
                <div class="h-9 bg-slate-200 rounded-lg w-full"></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <div class="h-9 bg-slate-200 rounded-lg"></div>
                    <div class="h-9 bg-slate-200 rounded-lg"></div>
                </div>
            </div>

            <!-- Accordion Pengaturan Lanjutan & Progressive Disclosure Card Skeleton -->
            <div class="space-y-2.5 pt-2">
                <div class="h-14 bg-slate-200/80 rounded-xl w-full"></div>
                <div class="h-14 bg-slate-200/80 rounded-xl w-full"></div>
            </div>
        </div>

        <!-- Sticky Footer Skeleton Teleport #popUpFooter while Loading -->
        <Teleport to="#popUpFooter">
            <div class="flex items-center justify-between w-full gap-2 animate-pulse">
                <div class="h-8 w-16 bg-slate-200 rounded-lg"></div>
                <div class="h-8 w-32 bg-slate-200 rounded-lg"></div>
            </div>
        </Teleport>
    </div>

    <div
        v-else-if="loadError"
        class="min-h-[320px] flex flex-col items-center justify-center p-6 text-center"
    >
        <div
            class="w-full max-w-md border border-red-200 bg-red-50/70 rounded-xl p-5 space-y-3"
        >
            <div
                class="w-10 h-10 mx-auto rounded-full bg-red-100 text-red-600 flex items-center justify-center"
            >
                <FontAwesomeIcon :icon="faTriangleExclamation" />
            </div>
            <div class="space-y-1">
                <h4 class="text-sm font-semibold text-slate-800">Gagal Memuat Data Layanan</h4>
                <p class="text-xs text-slate-600">{{ loadError }}</p>
            </div>
            <div>
                <button type="button" class="btn btn-main btn-sm" @click="loadData">
                    <FontAwesomeIcon :icon="faRotateRight" class="mr-1.5" />
                    <span>Coba Lagi</span>
                </button>
            </div>
        </div>

        <Teleport to="#popUpFooter">
            <div class="flex items-center justify-between w-full gap-2">
                <button type="button" class="btn btn-flat" @click="emit('close')">Tutup</button>
                <button type="button" class="btn btn-main" @click="loadData">
                    <FontAwesomeIcon :icon="faRotateRight" class="mr-1.5" />
                    <span>Coba Lagi</span>
                </button>
            </div>
        </Teleport>
    </div>

    <CreateEdit
        v-else
        :edit-mode="editMode"
        :service="fetchedService"
        :target-step-id="targetStepId"
        :categories="loadedCategories"
        :outlets="loadedOutlets"
        @category-created="emit('category-created', $event)"
        @close="emit('close', $event)"
    />
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faRotateRight, faTriangleExclamation } from '@fortawesome/free-solid-svg-icons'
import CreateEdit from './CreateEdit.vue'

const emit = defineEmits(['close', 'category-created'])

const props = defineProps({
    editMode: { type: Boolean, default: false },
    service: { type: Object, default: null },
    targetStepId: { type: String, default: null },
    categories: { type: Array, default: () => [] },
    outlets: { type: Array, default: () => [] },
    optionsLoaded: { type: Boolean, default: false },
    loadOptions: { type: Function, default: null },
})

const loadedCategories = ref(props.categories)
const loadedOutlets = ref(props.outlets)
const isLoading = ref(true)
const loadError = ref(null)
const fetchedService = ref(props.editMode ? null : props.service)

let abortController = null

const applyFormOptions = data => {
    loadedCategories.value = data?.categories || []
    loadedOutlets.value = data?.outlets || []
}

const loadData = async () => {
    if (abortController) {
        abortController.abort()
    }
    abortController = new AbortController()
    const { signal } = abortController

    isLoading.value = true
    loadError.value = null

    try {
        const promises = []

        if (!props.optionsLoaded) {
            if (typeof props.loadOptions === 'function') {
                promises.push(props.loadOptions(signal).then(applyFormOptions))
            } else {
                promises.push(
                    axios
                        .get(route('master.services.formOptions'), { signal })
                        .then(res => applyFormOptions(res.data))
                )
            }
        }

        // Fetch detailed service with all relationships when editing
        if (props.editMode && props.service?.id) {
            promises.push(
                axios
                    .get(route('master.services.show', props.service.id), { signal })
                    .then(res => {
                        fetchedService.value = res.data.data
                    })
            )
        }

        if (promises.length > 0) {
            await Promise.all(promises)
        }
    } catch (error) {
        if (error?.name === 'CanceledError' || error?.code === 'ERR_CANCELED') {
            return
        }
        console.error('Failed to load service form data:', error)
        loadError.value =
            error?.response?.data?.message ||
            'Gagal memuat detail layanan. Periksa koneksi Anda lalu coba lagi.'
    } finally {
        if (!signal.aborted) {
            isLoading.value = false
        }
    }
}

onMounted(loadData)

onBeforeUnmount(() => {
    if (abortController) {
        abortController.abort()
    }
})
</script>
