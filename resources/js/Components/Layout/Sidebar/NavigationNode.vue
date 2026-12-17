<template>
    <div
        v-if="shouldRender"
        v-feature.hide="item.feature || item.features"
        v-can="item.permissions"
    >
        <NavigationSection
            v-if="item.type === 'section'"
            :label="item.label"
            :separator="item.separator"
        />

        <NavigationItem
            v-else-if="item.type === 'item'"
            :to="item.url"
            :icon="item.icon"
            :label="item.label"
            :active="isActive(item)"
        />

        <NavigationDropdown
            v-else-if="item.type === 'dropdown'"
            to="#"
            :icon="item.icon"
            :label="item.label"
            :active="isActive(item)"
        >
            <template
                v-for="(submenu, subIndex) in visibleItems"
                :key="submenu.url || submenu.label || subIndex"
            >
                <Link
                    v-feature.hide="submenu.feature || submenu.features"
                    v-can="submenu.permissions"
                    :href="submenu.url"
                    class="nav-dropdown-item"
                    :class="{ active: isActive(submenu) }"
                >
                    {{ submenu.label }}
                </Link>
            </template>
        </NavigationDropdown>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { useNavigationAccess } from '@/Composable/Sidebar/useSidebar'
import NavigationSection from './NavigationSection.vue'
import NavigationItem from './NavigationItem.vue'
import NavigationDropdown from './NavigationDropdown.vue'

const props = defineProps({
    item: {
        type: Object,
        required: true,
    },
    isActive: {
        type: Function,
        required: true,
    },
})

const { isNavItemVisible } = useNavigationAccess()

const visibleItems = computed(() => {
    if (props.item.type !== 'dropdown' || !Array.isArray(props.item.items)) {
        return []
    }
    return props.item.items.filter(child => isNavItemVisible(child))
})

const shouldRender = computed(() => {
    if (!isNavItemVisible(props.item)) return false
    if (props.item.type === 'dropdown') {
        return visibleItems.value.length > 0
    }
    return true
})
</script>
