<template>
    <button
        v-if="count > 0"
        type="button"
        class="btn bg-white text-info border-gray-200 btn-sm h-[30px] inline-flex items-center gap-1.5 whitespace-nowrap cursor-pointer shrink-0 font-medium"
        :title="`Lihat ${count} draf ${label}`"
        @click="openDrawer"
    >
        <FontAwesomeIcon :icon="faFile" />
        <span class="hidden sm:inline">Draf</span>
        <span
            class="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-info text-white text-[10px] font-bold leading-none"
        >
            {{ count }}
        </span>
    </button>
</template>

<script setup>
import axios from 'axios'
import { computed, onMounted } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { useDraftStore } from '@/store/draft'
import { usePopUpStore } from '@/store/popup'
import ModuleDraftsDrawer from '@/Components/UI/ModuleDraftsDrawer.vue'
import { faFile } from '@fortawesome/free-solid-svg-icons'

const props = defineProps({
    documentType: { type: String, required: true },
    label: { type: String, default: '' },
    onResume: { type: Function, required: true },
})

const draftStore = useDraftStore()
const popUpStore = usePopUpStore()

const count = computed(() => draftStore.countForModule(props.documentType))

onMounted(() => {
    draftStore.fetchCounts()
})

const openDrawer = () => {
    popUpStore.open({
        title: `Draf ${props.label}`,
        size: 'lg',
        component: ModuleDraftsDrawer,
        requestKey: `drafts:module:${props.documentType}`,
        skeleton: 'table',
        errorTitle: 'Gagal Memuat Draf',
        props: {
            documentType: props.documentType,
            label: props.label,
            onResume: props.onResume,
        },
        loader: async ({ signal }) => {
            const res = await axios.get(
                route('api.internal.drafts.by-module', props.documentType),
                { signal }
            )
            return {
                props: {
                    initialDrafts: res.data?.data ?? [],
                },
            }
        },
    })
}
</script>
