<template>
    <Link
        :href="route('drafts.index')"
        class="relative flex items-center justify-center w-9 h-9 sm:w-10 sm:h-10 rounded-full text-slate-700 hover:bg-neutral-100 transition-colors duration-200 active:scale-95 cursor-pointer"
        title="Pusat Draf Dokumen"
        aria-label="Pusat Draf Dokumen"
    >
        <FontAwesomeIcon :icon="faFileLines" class="text-[1.05rem] sm:text-[1.1rem]" />
        <span
            v-if="draftStore.totalMine > 0"
            class="absolute top-[2px] right-[1px] sm:top-[3px] sm:right-[2px] min-w-[17px] h-[17px] px-1 inline-flex items-center justify-center rounded-full bg-main text-white text-[10px] font-bold leading-none ring-2 ring-white"
        >
            {{ draftStore.badgeText }}
        </span>
    </Link>
</template>

<script setup>
import { onMounted, watch } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faFileLines } from '@fortawesome/free-regular-svg-icons'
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
