<template>
    <div class="flex flex-col min-h-full">
        <!-- Sticky Filter Tabs -->
        <div
            class="sticky top-0 z-10 bg-neutral-50 border-b border-neutral-200/80 px-3 py-2 shrink-0"
        >
            <div
                class="bg-neutral-200/60 p-1 rounded-xl grid grid-cols-4 gap-1 text-xs font-medium text-neutral-500"
            >
                <button
                    v-for="tab in filterTabs"
                    :key="tab.value"
                    type="button"
                    class="py-1.5 px-1 min-h-[38px] sm:min-h-[30px] rounded-lg transition-colors duration-150 ease-in-out text-center flex items-center justify-center gap-1 touch-manipulation cursor-pointer select-none outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20"
                    :class="
                        filterActive === tab.value
                            ? 'bg-white text-neutral-900 shadow-xs font-semibold'
                            : 'hover:text-neutral-800 active:bg-neutral-300/50'
                    "
                    @click="toggleFilter(tab.value)"
                >
                    <span class="truncate">{{ tab.label }}</span>
                    <span
                        v-if="tab.value === 'all' && unreadCount > 0"
                        class="bg-red-500/10 text-red-600 text-[9px] px-1 py-0.5 rounded-full font-bold leading-none shrink-0"
                    >
                        {{ unreadCount > 99 ? '99+' : unreadCount }}
                    </span>
                </button>
            </div>
        </div>

        <!-- Notification List Body -->
        <div class="flex-1 bg-neutral-50/50">
            <ol
                v-if="!isLoading && notifications.length > 0"
                class="divide-y divide-neutral-100 bg-white border-b border-neutral-100"
            >
                <li v-for="notification in notifications" :key="notification.id">
                    <NotificationItem
                        :notification="notification"
                        @read="markAsRead"
                        @delete="deleteNotification"
                    />
                </li>
            </ol>

            <ol v-else-if="isLoading" class="divide-y divide-neutral-100 bg-white">
                <li v-for="i in 4" :key="'skeleton-' + i">
                    <NotificationItem :notification="null" />
                </li>
            </ol>

            <div
                v-else
                class="flex flex-col items-center justify-center text-neutral-400 select-none p-8 text-center min-h-[16rem]"
            >
                <div
                    class="bg-white rounded-full h-16 w-16 flex items-center justify-center mb-3 border border-neutral-200"
                >
                    <FontAwesomeIcon :icon="faBellSlash" class="text-2xl text-neutral-400" />
                </div>
                <h3 class="text-sm sm:text-base font-semibold text-neutral-800 mb-1">
                    Belum Ada Notifikasi
                </h3>
                <p class="text-xs text-neutral-500 max-w-xs">
                    Saat ini tidak ada pemberitahuan baru di kategori ini.
                </p>
            </div>

            <div
                v-if="!isLoading && currentPage < lastPage"
                class="p-3 flex justify-center bg-white border-t border-neutral-100"
            >
                <button
                    type="button"
                    class="btn btn-outline-main rounded-xl text-xs w-full min-h-[44px] sm:min-h-[34px] flex items-center justify-center font-medium touch-manipulation cursor-pointer"
                    :disabled="isLoadingMore"
                    @click="fetchNotifications(currentPage + 1, true)"
                >
                    <span v-if="isLoadingMore">Memuat...</span>
                    <span v-else>Muat Lebih Banyak Notifikasi</span>
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faBellSlash } from '@fortawesome/free-solid-svg-icons'
import NotificationItem from './NotificationItem.vue'

const filterTabs = [
    { value: 'all', label: 'Semua' },
    { value: 'system', label: 'Sistem' },
    { value: 'order', label: 'Pesanan' },
    { value: 'inventory', label: 'Stok' },
]

const props = defineProps({
    isOpen: {
        type: Boolean,
        default: false,
    },
    unreadCount: {
        type: Number,
        default: 0,
    },
})

const emit = defineEmits(['update-unread-count'])

const filterActive = ref('all')
const notifications = ref([])
const isLoading = ref(false)
const isLoadingMore = ref(false)
const currentPage = ref(1)
const lastPage = ref(1)

const fetchNotifications = async (pageNumber = 1, append = false) => {
    if (pageNumber === 1) isLoading.value = true
    else isLoadingMore.value = true

    try {
        const response = await axios.get(route('api.internal.notifications.index'), {
            params: {
                filter: filterActive.value,
                page: pageNumber,
            },
        })

        const items = response.data.notifications?.data ?? []
        if (append) {
            notifications.value.push(...items)
        } else {
            notifications.value = items
        }

        currentPage.value = response.data.notifications?.current_page ?? 1
        lastPage.value = response.data.notifications?.last_page ?? 1
        if (typeof response.data.unread_count === 'number') {
            emit('update-unread-count', response.data.unread_count)
        }
    } catch (e) {
        console.error('Failed to fetch notifications', e)
    } finally {
        isLoading.value = false
        isLoadingMore.value = false
    }
}

const toggleFilter = type => {
    filterActive.value = type
    fetchNotifications(1)
}

const markAsRead = async id => {
    const index = notifications.value.findIndex(n => n.id === id)
    if (index === -1 || notifications.value[index].read_at) return

    try {
        await axios.patch(route('api.internal.notifications.markAsRead', id))
        notifications.value[index].read_at = new Date().toISOString()
        emit('update-unread-count', Math.max(0, props.unreadCount - 1))
    } catch (e) {
        console.error('Failed to mark as read', e)
    }
}

const markAllAsRead = async () => {
    if (props.unreadCount === 0) return

    try {
        await axios.post(route('api.internal.notifications.markAllAsRead'))
        const now = new Date().toISOString()
        notifications.value.forEach(item => {
            if (!item.read_at) item.read_at = now
        })
        emit('update-unread-count', 0)
    } catch (e) {
        console.error('Failed to mark all as read', e)
    }
}

const deleteNotification = async id => {
    const target = notifications.value.find(n => n.id === id)
    if (!target) return

    notifications.value = notifications.value.filter(n => n.id !== id)
    if (!target.read_at) {
        emit('update-unread-count', Math.max(0, props.unreadCount - 1))
    }

    try {
        await axios.delete(route('api.internal.notifications.destroy', id))
    } catch (e) {
        console.error('Failed to delete notification', e)
        fetchNotifications(1)
    }
}

const prependNotification = notification => {
    if (!notification?.id) return
    const category = notification.category || notification.data?.category
    if (filterActive.value === 'all' || filterActive.value === category) {
        notifications.value.unshift({
            id: notification.id,
            data: notification.data ?? notification,
            created_at: new Date().toISOString(),
            read_at: null,
        })
    }
}

watch(
    () => props.isOpen,
    val => {
        if (val) {
            fetchNotifications(1)
        }
    }
)

defineExpose({
    fetchNotifications,
    markAllAsRead,
    prependNotification,
})
</script>
