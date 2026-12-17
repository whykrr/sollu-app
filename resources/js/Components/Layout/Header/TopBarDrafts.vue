<template>
    <TopBarIconButton
        :href="route('drafts.index')"
        :icon="faFileLines"
        icon-class="text-[1.05rem]"
        title="Pusat Draf Dokumen"
        aria-label="Pusat Draf Dokumen"
        :badge-count="draftStore.totalMine"
        badge-tone="main"
    />
</template>

<script setup>
import { onMounted, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { faFileLines } from '@fortawesome/free-regular-svg-icons'
import TopBarIconButton from '@/Components/Layout/Header/TopBarIconButton.vue'
import { useDraftStore } from '@/store/draft'

const page = usePage()
const draftStore = useDraftStore()

watch(
    () => page.props.auth?.draft_count,
    count => {
        if (typeof count === 'number') {
            draftStore.seedFromAuth(count)
        }
    },
    { immediate: true }
)

watch(
    () => page.props.selectedOutlet?.id,
    (nextId, prevId) => {
        if (nextId !== prevId && page.props.auth?.id) {
            draftStore.fetchCounts()
        }
    }
)

onMounted(() => {
    if (page.props.auth?.id) {
        draftStore.fetchCounts()
    }
})
</script>
