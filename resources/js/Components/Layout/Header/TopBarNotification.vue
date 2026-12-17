<template>
    <TopBarDropdown
        title="Notifikasi"
        width-class="sm:w-[26rem]"
        body-class="p-0"
        align="right"
        @open="onDropdownOpen"
    >
        <template #trigger="{ toggle, isOpen }">
            <TopBarIconButton
                :icon="faBell"
                title="Notifikasi"
                aria-label="Notifikasi"
                aria-haspopup="dialog"
                :aria-expanded="isOpen"
                :badge-count="unreadCount"
                badge-tone="danger"
                @click="toggle"
            />
        </template>

        <template #header-badge>
            <span
                v-if="unreadCount > 0"
                class="bg-red-500 text-white text-[10px] px-1.5 py-0.5 rounded-full font-bold leading-none shrink-0"
            >
                {{ badgeText }}
            </span>
        </template>

        <template #header-actions>
            <button
                type="button"
                :disabled="unreadCount === 0"
                class="text-xs font-semibold text-main hover:text-main/80 active:opacity-60 transition-opacity disabled:opacity-40 py-1.5 px-2 rounded-lg touch-manipulation cursor-pointer disabled:cursor-not-allowed whitespace-nowrap"
                @click="popoverRef?.markAllAsRead()"
            >
                Tandai semua dibaca
            </button>
        </template>

        <template #default="{ isOpen }">
            <PopoverNotification
                ref="popoverRef"
                :is-open="isOpen"
                :unread-count="unreadCount"
                @update-unread-count="count => (unreadCount = count)"
            />
        </template>
    </TopBarDropdown>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { faBell } from '@fortawesome/free-regular-svg-icons'
import TopBarDropdown from '@/Components/Layout/Header/TopBarDropdown.vue'
import TopBarIconButton from '@/Components/Layout/Header/TopBarIconButton.vue'
import PopoverNotification from '@/Components/Layout/PopoverNotification/PopoverNotification.vue'
import { useToastStore } from '@/store/toast'
import { useDraftStore } from '@/store/draft'
import { useAuth } from '@/Composable/useAuth'

const page = usePage()
const { user } = useAuth()
const toast = useToastStore()
const draftStore = useDraftStore()

const popoverRef = ref(null)
const unreadCount = ref(0)
let notificationChannel = null
let activeUserId = null

const badgeText = computed(() => (unreadCount.value > 99 ? '99+' : String(unreadCount.value)))

watch(
    () => page.props.auth?.unread_notifications_count,
    count => {
        if (typeof count === 'number') {
            unreadCount.value = count
        }
    },
    { immediate: true }
)

const onDropdownOpen = () => {
    popoverRef.value?.fetchNotifications(1)
}

const handleIncomingNotification = notification => {
    unreadCount.value += 1
    popoverRef.value?.prependNotification(notification)

    const eventKind = notification.meta?.event || notification.data?.meta?.event
    if (eventKind === 'draft_assigned') {
        draftStore.fetchCounts()
    }

    // Prioritize explicit alert level/type over PHP class name in notification.type
    const validTypes = ['success', 'info', 'warning', 'danger', 'error']
    const candidates = [
        notification.data?.type,
        notification.alert_type,
        notification.level,
        notification.status,
        notification.type,
    ]
    let toastType = 'info'
    for (const candidate of candidates) {
        if (!candidate) continue
        const normalized = candidate.toString().toLowerCase()
        if (validTypes.includes(normalized)) {
            toastType = normalized === 'error' ? 'danger' : normalized
            break
        }
    }

    const title = notification.title || notification.data?.title || 'Notifikasi Baru'
    const message =
        notification.message || notification.data?.message || 'Anda memiliki pemberitahuan baru.'
    const actionUrl = notification.action_url || notification.data?.action_url
    const actionText = notification.action_text || notification.data?.action_text || 'Lihat'

    toast.addToast({
        type: toastType,
        title,
        message,
        action: actionUrl
            ? {
                  text: actionText,
                  onClick: () => {
                      window.location.href = actionUrl
                  },
              }
            : null,
    })
}

const setupEchoListener = () => {
    const userId = user.value?.id || page.props.auth?.id || page.props.auth?.user?.id
    if (!userId || !window.Echo || notificationChannel) return

    activeUserId = userId
    notificationChannel = window.Echo.private(`App.Models.User.${userId}`).notification(
        notification => {
            handleIncomingNotification(notification)
        }
    )
}

watch(
    [() => user.value?.id, () => page.props.auth?.id, () => page.props.auth?.user?.id],
    () => {
        setupEchoListener()
    },
    { immediate: true }
)

onMounted(() => {
    window.triggerTestToast = (
        title = 'Notifikasi Baru',
        message = 'Ini adalah contoh pesan notifikasi toast realtime.',
        type = 'info'
    ) => {
        handleIncomingNotification({
            type,
            title,
            message,
        })
    }

    setupEchoListener()
})

onUnmounted(() => {
    delete window.triggerTestToast
    if (notificationChannel && activeUserId && window.Echo) {
        window.Echo.leave(`App.Models.User.${activeUserId}`)
        notificationChannel = null
        activeUserId = null
    }
})
</script>
