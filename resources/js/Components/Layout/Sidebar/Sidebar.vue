<template>
    <aside
        ref="sidebarRef"
        class="sidebar bg-white"
        :class="{
            minimize: appStore.sidebar.minimize,
            show: appStore.sidebar.show,
        }"
        aria-label="Main Sidebar"
        :aria-expanded="appStore.sidebar.show"
    >
        <Teleport to="body">
            <Transition
                enter-active-class="transition-opacity duration-300 ease-out"
                enter-from-class="opacity-0"
                enter-to-class="opacity-100"
                leave-active-class="transition-opacity duration-200 ease-in"
                leave-from-class="opacity-100"
                leave-to-class="opacity-0"
            >
                <div
                    v-if="appStore.sidebar.show && appStore.sidebar.minimize && !isMobile"
                    class="fixed inset-0 bg-black/40 backdrop-blur-xs z-[90]"
                    aria-hidden="true"
                    @click="appStore.hide()"
                />
            </Transition>
        </Teleport>

        <div class="sidebar-container relative z-30">
            <SidebarHeader />
            <SidebarOutlet />
            <SidebarNav class="mb-2" />
            <SidebarFooter :is-setting="isSetting" />
        </div>
    </aside>
</template>

<script setup>
import { computed, onUnmounted } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { useAppStore } from '@/store/app'
import { useIsMobile, useOverlayLifecycle } from '@/Composable/useResponsiveOverlay'

import SidebarHeader from './SidebarHeader.vue'
import SidebarOutlet from './SidebarOutlet.vue'
import SidebarNav from './SidebarNav.vue'
import SidebarFooter from './SidebarFooter.vue'

const appStore = useAppStore()
const isMobile = useIsMobile()
const isOverlayMode = computed(() => isMobile.value || appStore.sidebar.minimize)

useOverlayLifecycle({
    isOpen: computed(() => appStore.sidebar.show),
    enabled: isOverlayMode,
    lockScroll: isMobile,
    onClose: () => appStore.hide(),
})

const removeFinishListener = router.on('finish', () => appStore.hide())

onUnmounted(() => {
    removeFinishListener()
})

const isSetting = computed(() => {
    const url = usePage().url
    return url.startsWith('/settings')
})
</script>
