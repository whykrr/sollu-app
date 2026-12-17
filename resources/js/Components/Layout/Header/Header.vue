<template>
    <header
        class="sticky top-0 z-20 select-none bg-white/95 backdrop-blur-md border-b border-slate-100 shrink-0 pt-[env(safe-area-inset-top,0px)]"
    >
        <div class="flex items-center px-3 sm:px-4 gap-1.5 sm:gap-2 h-14">
            <button
                v-if="appStore.sidebar.minimize"
                type="button"
                class="hidden sm:inline-flex justify-center items-center w-10 h-10 border border-neutral-200 rounded-lg text-neutral-600 transition-colors duration-150 cursor-pointer hover:bg-neutral-50 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 shrink-0"
                :aria-label="appStore.sidebar.show ? 'Tutup Sidebar' : 'Buka Sidebar'"
                @click="appStore.switch"
            >
                <FontAwesomeIcon :icon="appStore.sidebar.show ? faClose : faBars" />
            </button>

            <button
                type="button"
                class="sm:hidden inline-flex justify-center items-center w-10 h-10 border border-neutral-200 rounded-lg text-neutral-600 hover:bg-neutral-50 active:bg-neutral-100 transition-colors duration-150 cursor-pointer touch-manipulation outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 shrink-0"
                aria-label="Buka Menu"
                @click="appStore.show"
            >
                <FontAwesomeIcon :icon="faBars" />
            </button>

            <div class="grow min-w-0">
                <Breadcrumbs />
            </div>

            <div class="flex items-center gap-0.5 sm:gap-1.5 shrink-0">
                <TopBarHelp />

                <TopBarDrafts />

                <TopBarNotification />

                <div class="hidden sm:block w-px h-5 bg-slate-200 mx-1" aria-hidden="true" />

                <TopBarAccount />
            </div>
        </div>
    </header>
</template>

<script setup>
import Breadcrumbs from '@/Components/Layout/Header/Breadcrumbs.vue'
import TopBarAccount from '@/Components/Layout/Header/TopBarAccount.vue'
import TopBarDrafts from '@/Components/Layout/Header/TopBarDrafts.vue'
import TopBarHelp from '@/Components/Layout/Header/TopBarHelp.vue'
import TopBarNotification from '@/Components/Layout/Header/TopBarNotification.vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faBars, faClose } from '@fortawesome/free-solid-svg-icons'
import { useAppStore } from '@/store/app'

const appStore = useAppStore()
</script>
