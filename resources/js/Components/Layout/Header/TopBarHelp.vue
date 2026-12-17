<template>
    <TopBarDropdown title="Pusat Bantuan" width-class="sm:w-84" align="right">
        <template #trigger="{ toggle, isOpen }">
            <TopBarIconButton
                :icon="faCircleQuestion"
                title="Pusat Bantuan"
                aria-label="Pusat Bantuan & Panduan"
                aria-haspopup="dialog"
                :aria-expanded="isOpen"
                @click="toggle"
            />
        </template>

        <template #default="{ close }">
            <div class="space-y-2.5">
                <!-- Info Banner -->
                <div
                    class="bg-slate-50 border border-slate-200/80 rounded-xl p-3 flex items-start gap-3"
                >
                    <div
                        class="w-8 h-8 rounded-lg bg-main/10 text-main flex items-center justify-center shrink-0 mt-0.5"
                    >
                        <FontAwesomeIcon :icon="faLifeRing" class="text-sm" />
                    </div>
                    <div class="min-w-0">
                        <div class="text-xs font-semibold text-slate-800">
                            Butuh bantuan tokomu?
                        </div>
                        <div class="text-[11px] text-slate-500 leading-relaxed mt-0.5">
                            Pelajari panduan fitur atau hubungi tim bantuan Sollu jika ada kendala.
                        </div>
                    </div>
                </div>

                <!-- Navigation Action Links -->
                <div class="bg-neutral-50 rounded-xl overflow-hidden border border-neutral-100">
                    <ol>
                        <li
                            v-for="item in helpLinks"
                            :key="item.label"
                            class="border-b border-neutral-100 last:border-0"
                        >
                            <a
                                :href="item.href"
                                :target="item.external ? '_blank' : undefined"
                                :rel="item.external ? 'noopener noreferrer' : undefined"
                                class="flex items-center gap-3 px-3.5 py-3 sm:py-2.5 min-h-[44px] sm:min-h-0 hover:bg-white active:bg-neutral-100 text-sm text-neutral-700 font-medium transition-colors duration-150 ease-in-out group touch-manipulation"
                                @click="close"
                            >
                                <div
                                    class="w-5 flex justify-center transition-colors shrink-0"
                                    :class="item.iconClass"
                                >
                                    <FontAwesomeIcon :icon="item.icon" :class="item.iconSizeClass" />
                                </div>
                                <div class="grow min-w-0">
                                    <div class="text-xs font-semibold text-slate-800">
                                        {{ item.label }}
                                    </div>
                                    <div class="text-[11px] text-slate-500 truncate">
                                        {{ item.description }}
                                    </div>
                                </div>
                                <FontAwesomeIcon
                                    v-if="item.external"
                                    :icon="faArrowUpRightFromSquare"
                                    class="text-[11px] text-neutral-400 group-hover:text-neutral-600 transition-colors shrink-0"
                                />
                            </a>
                        </li>
                    </ol>
                </div>

                <!-- Footer System Info -->
                <div
                    class="pt-1 px-1 flex items-center justify-between text-[11px] text-slate-400 select-none"
                >
                    <span>Sollu App v1.0</span>
                    <span class="inline-flex items-center gap-1.5 text-emerald-600 font-medium">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                        Sistem Normal
                    </span>
                </div>
            </div>
        </template>
    </TopBarDropdown>
</template>

<script setup>
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faCircleQuestion,
    faLifeRing,
    faBookOpen,
    faArrowUpRightFromSquare,
} from '@fortawesome/free-solid-svg-icons'
import { faWhatsapp } from '@fortawesome/free-brands-svg-icons'
import TopBarDropdown from '@/Components/Layout/Header/TopBarDropdown.vue'
import TopBarIconButton from '@/Components/Layout/Header/TopBarIconButton.vue'

const page = usePage()

const helpCenterUrl = computed(() => {
    const url = page.props.app?.help_center_url
    return url && url !== '#' ? url : 'https://help.sollu.id'
})

const isExternalLink = computed(() => Boolean(helpCenterUrl.value && helpCenterUrl.value !== '#'))

const supportWaUrl = computed(() => {
    const waNumber = page.props.app?.whatsapp_support_number
    if (waNumber) {
        return `https://wa.me/${waNumber}?text=Halo%20Tim%20Sollu,%20saya%20butuh%20bantuan`
    }
    if (helpCenterUrl.value?.includes('wa.me')) {
        return helpCenterUrl.value
    }
    return 'https://wa.me/628123456789'
})

const helpLinks = computed(() => [
    {
        label: 'Dokumentasi & Panduan',
        description: 'Petunjuk penggunaan modul & fitur',
        href: helpCenterUrl.value,
        external: isExternalLink.value,
        icon: faBookOpen,
        iconClass: 'text-neutral-400 group-hover:text-main',
        iconSizeClass: '',
    },
    {
        label: 'WhatsApp Dukungan CS',
        description: 'Konsultasi langsung via chat WhatsApp',
        href: supportWaUrl.value,
        external: true,
        icon: faWhatsapp,
        iconClass: 'text-emerald-600 group-hover:text-emerald-700',
        iconSizeClass: 'text-base',
    },
])
</script>
