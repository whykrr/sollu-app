import { defineStore } from 'pinia'

const SIDEBAR_MINIMIZE_KEY = 'sollu_sidebar_minimized'

const readInitialSidebarMinimize = () => {
    if (typeof window === 'undefined') return false
    try {
        return window.localStorage.getItem(SIDEBAR_MINIMIZE_KEY) === 'true'
    } catch {
        return false
    }
}

const persistSidebarMinimize = value => {
    if (typeof window === 'undefined') return
    try {
        window.localStorage.setItem(SIDEBAR_MINIMIZE_KEY, value ? 'true' : 'false')
    } catch {
        // Ignore storage errors (private mode / quota)
    }
}

export const useAppStore = defineStore('app', {
    state: () => ({
        sidebar: {
            minimize: readInitialSidebarMinimize(),
            show: false,
            active: null,
        },
    }),
    actions: {
        getActive(route) {
            this.sidebar.active = route
        },
        minimize() {
            this.sidebar.minimize = true
            this.sidebar.show = false
            persistSidebarMinimize(true)
        },
        maximize() {
            this.sidebar.show = false
            this.sidebar.minimize = false
            persistSidebarMinimize(false)
        },
        switch() {
            this.sidebar.show = !this.sidebar.show
        },
        show() {
            this.sidebar.show = true
        },
        hide() {
            this.sidebar.show = false
        },
    },
})
