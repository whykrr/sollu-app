import axios from 'axios'
import { defineStore } from 'pinia'
import { router } from '@inertiajs/vue3'

export const useDraftStore = defineStore('draft', {
    state: () => ({
        totalMine: 0,
        totalHandedOver: 0,
        totalTeam: null,
        byModuleActive: {},
        byModuleAll: {},
        isFetchingCounts: false,
        initialized: false,
    }),
    getters: {
        countForModule: state => documentType => {
            return Number(state.byModuleActive?.[documentType] ?? 0)
        },
        badgeText: state => {
            if (state.totalMine <= 0) return ''
            return state.totalMine > 99 ? '99+' : String(state.totalMine)
        },
    },
    actions: {
        seedFromAuth(draftCount) {
            if (!this.initialized && typeof draftCount === 'number') {
                this.totalMine = draftCount
            }
        },
        async fetchCounts() {
            if (this.isFetchingCounts) return
            this.isFetchingCounts = true
            try {
                const res = await axios.get(route('api.internal.drafts.counts'))
                const data = res.data?.data ?? {}
                this.totalMine = Number(data.total_mine ?? 0)
                this.totalHandedOver = Number(data.total_handed_over ?? 0)
                this.totalTeam =
                    data.total_team !== null && data.total_team !== undefined
                        ? Number(data.total_team)
                        : null
                this.byModuleActive = data.by_type_for_active_outlet ?? {}
                this.byModuleAll = data.by_type_all ?? {}
                this.initialized = true
            } catch {
                // Silent failure — keep previous badge count
            } finally {
                this.isFetchingCounts = false
            }
        },
        async resumeDraft(draftId) {
            const res = await axios.post(route('api.internal.drafts.prepare-resume', draftId))
            const data = res.data?.data ?? {}
            const redirectUrl = data.redirect_url
            if (!redirectUrl) return

            router.visit(redirectUrl, {
                preserveState: !data.switched_outlet,
                preserveScroll: false,
            })
        },
    },
})
