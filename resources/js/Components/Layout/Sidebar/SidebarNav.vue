<template>
    <nav class="sidebar-navigation">
        <div :key="isSetting ? 'setting-nav' : 'main-nav'" class="navigation-list">
            <NavigationNode
                v-for="(sidebar, index) in sidebars"
                :key="`${isSetting ? 'setting' : 'main'}-${sidebar.url || sidebar.label || index}`"
                :item="sidebar"
                :is-active="isActive"
            />
        </div>
    </nav>
</template>

<script setup>
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import {
    isNavItemActive,
    useActiveRouteName,
    useSidebar,
} from '@/Composable/Sidebar/useSidebar'
import NavigationNode from './NavigationNode.vue'

const { sidebars } = useSidebar()
const activeMenu = useActiveRouteName()

const isSetting = computed(() => {
    const url = usePage().url || ''
    return url.startsWith('/settings')
})

const isActive = menu => isNavItemActive(menu, activeMenu.value)
</script>
