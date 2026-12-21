<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Tampilan Laporan"
                description="Pilih laporan dan ringkasan yang ditampilkan pada menu samping, Dashboard Ringkasan, dan bagian atas setiap halaman laporan."
            />

            <div
                v-if="canManageBusiness"
                class="flex items-center gap-1 border-b border-slate-200 overflow-x-auto"
            >
                <button
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="
                        activeTab === 'user'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300'
                    "
                    @click="switchTab('user')"
                >
                    <FontAwesomeIcon :icon="faUser" />
                    <span>Preferensi Saya</span>
                </button>

                <button
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="
                        activeTab === 'business'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300'
                    "
                    @click="switchTab('business')"
                >
                    <FontAwesomeIcon :icon="faBuilding" />
                    <span>Default Bisnis</span>
                </button>
            </div>
        </template>

        <div class="flex flex-col gap-4 pb-8">
            <!-- Contextual Info Banner -->
            <div
                class="flex items-start gap-2.5 rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs text-slate-600"
            >
                <FontAwesomeIcon :icon="faCircleInfo" class="text-main mt-0.5 shrink-0" />
                <p v-if="activeTab === 'user'" class="leading-relaxed">
                    Pengaturan ini hanya berlaku untuk akun Anda dan tidak mengubah hak akses maupun
                    tampilan pengguna lain. Anda dapat mengembalikan tampilan ke default bisnis kapan
                    saja.
                </p>
                <p v-else class="leading-relaxed">
                    Pengaturan ini menjadi tampilan awal bagi seluruh pengguna di bisnis Anda yang
                    belum mengubah preferensi pribadinya. Setiap pengguna tetap dapat menyesuaikan
                    tampilannya sendiri selama memiliki hak akses. Untuk membatasi fitur secara
                    permanen, gunakan menu
                    <span class="font-semibold text-slate-700">Personalisasi Fitur</span> atau
                    <span class="font-semibold text-slate-700">Peran &amp; Keamanan</span>.
                </p>
            </div>

            <!-- Groups Grid -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div
                    v-for="group in groups"
                    :key="group.key"
                    class="bg-white rounded-xl border border-slate-200 p-4 sm:p-5 flex flex-col"
                    :class="group.key === 'overview_sections' ? 'lg:col-span-2' : ''"
                >
                    <div
                        class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-3 mb-4"
                    >
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <h3 class="text-sm sm:text-base font-semibold text-slate-800">
                                    {{ group.label }}
                                </h3>
                                <span
                                    class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 tabular-nums shrink-0"
                                >
                                    {{ countVisibleInGroup(group) }}/{{ group.items.length }} aktif
                                </span>
                            </div>
                            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                {{ group.description }}
                            </p>
                        </div>

                        <div class="flex items-center gap-1.5 shrink-0">
                            <button
                                type="button"
                                class="btn btn-flat text-[11px] px-2.5 py-1 border border-slate-200 text-slate-600 hover:bg-slate-50"
                                :disabled="isBusy"
                                @click="setGroupVisibility(group, true)"
                            >
                                Tampilkan Semua
                            </button>
                            <button
                                type="button"
                                class="btn btn-flat text-[11px] px-2.5 py-1 border border-slate-200 text-slate-600 hover:bg-slate-50"
                                :disabled="isBusy"
                                @click="setGroupVisibility(group, false)"
                            >
                                Sembunyikan Semua
                            </button>
                        </div>
                    </div>

                    <div
                        class="gap-2.5"
                        :class="
                            group.key === 'overview_sections'
                                ? 'grid grid-cols-1 md:grid-cols-2'
                                : 'flex flex-col'
                        "
                    >
                        <div
                            v-for="item in group.items"
                            :key="item.value"
                            class="rounded-lg border border-slate-100 bg-slate-50/50 hover:bg-slate-50 transition-colors p-3 flex items-start justify-between gap-3"
                        >
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center flex-wrap gap-1.5">
                                    <h4 class="text-sm font-medium text-slate-800">
                                        {{ item.label }}
                                    </h4>
                                    <span
                                        v-if="activeTab === 'user' && isModifiedFromBusiness(item.value)"
                                        class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-main/10 text-main"
                                    >
                                        Diubah
                                    </span>
                                    <span
                                        v-if="!isAllowed(item.value)"
                                        class="text-[10px] font-medium px-1.5 py-0.5 rounded bg-slate-200/70 text-slate-600"
                                    >
                                        Di luar akses saat ini
                                    </span>
                                </div>
                                <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                    {{ item.description }}
                                </p>
                                <p
                                    v-if="item.parent && !activeForm.visibility[item.parent]"
                                    class="text-[11px] text-amber-700 mt-1"
                                >
                                    Menu laporan induk sedang disembunyikan; pengaturan ini tetap
                                    berlaku bila laporan dibuka lewat tautan langsung.
                                </p>
                            </div>

                            <div class="mt-0.5 shrink-0">
                                <Switch
                                    :id="`vis-${activeTab}-${item.value}`"
                                    :model-value="Boolean(activeForm.visibility[item.value])"
                                    :disabled="isBusy"
                                    @update:model-value="toggleKey(item.value)"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Sticky Bottom Action Bar -->
        <div
            class="flex items-center justify-between gap-2 sticky bottom-4 z-20 bg-white/95 backdrop-blur-xs p-3 rounded-xl border border-slate-200"
        >
            <button
                type="button"
                class="btn flex items-center gap-2"
                :class="
                    canResetActiveTab
                        ? 'btn-outline-danger'
                        : 'btn-flat text-slate-400 border-slate-200 cursor-not-allowed'
                "
                :disabled="!canResetActiveTab || isBusy"
                @click="confirmReset"
            >
                <FontAwesomeIcon :icon="faRotateLeft" />
                <span>{{
                    isResetting
                        ? 'Mereset...'
                        : activeTab === 'user'
                          ? 'Reset ke Default Bisnis'
                          : 'Reset ke Standar'
                }}</span>
            </button>

            <button
                type="button"
                class="btn btn-main flex items-center gap-2"
                :disabled="isBusy || !activeForm.isDirty"
                @click="save"
            >
                <FontAwesomeIcon :icon="faSave" />
                <span>{{ activeForm.processing ? 'Menyimpan...' : 'Simpan Pengaturan' }}</span>
            </button>
        </div>
    </MainPage>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBuilding,
    faCircleInfo,
    faRotateLeft,
    faSave,
    faUser,
} from '@fortawesome/free-solid-svg-icons'
import { useModalStore } from '@/store/notification'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Switch from '@/Components/Form/Switch.vue'

const props = defineProps({
    groups: {
        type: Array,
        default: () => [],
    },
    userOverrides: {
        type: Object,
        default: () => ({}),
    },
    businessDefaults: {
        type: Object,
        default: () => ({}),
    },
    resolvedBusinessDefaults: {
        type: Object,
        default: () => ({}),
    },
    effectiveVisibility: {
        type: Object,
        default: () => ({}),
    },
    allowedMap: {
        type: Object,
        default: () => ({}),
    },
    isUserCustomized: {
        type: Boolean,
        default: false,
    },
    isBusinessCustomized: {
        type: Boolean,
        default: false,
    },
    canManageBusiness: {
        type: Boolean,
        default: false,
    },
    activeTab: {
        type: String,
        default: 'user',
    },
})

const modalStore = useModalStore()
const activeTab = ref(props.canManageBusiness && props.activeTab === 'business' ? 'business' : 'user')
const isResetting = ref(false)

const userForm = useForm({
    visibility: { ...props.effectiveVisibility },
})

const businessForm = useForm({
    visibility: { ...props.resolvedBusinessDefaults },
})

watch(
    () => props.effectiveVisibility,
    nextVal => {
        userForm.visibility = { ...nextVal }
        userForm.defaults()
    },
    { deep: true }
)

watch(
    () => props.resolvedBusinessDefaults,
    nextVal => {
        businessForm.visibility = { ...nextVal }
        businessForm.defaults()
    },
    { deep: true }
)

watch(
    () => props.activeTab,
    nextTab => {
        if (props.canManageBusiness && nextTab === 'business') {
            activeTab.value = 'business'
        } else {
            activeTab.value = 'user'
        }
    }
)

const activeForm = computed(() => (activeTab.value === 'business' ? businessForm : userForm))
const isBusy = computed(() => activeForm.value.processing || isResetting.value)
const canResetActiveTab = computed(() =>
    activeTab.value === 'business' ? props.isBusinessCustomized : props.isUserCustomized
)

const switchTab = tab => {
    if (tab === 'business' && !props.canManageBusiness) return
    if (activeTab.value === tab) return

    activeTab.value = tab
    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href)
        if (tab === 'business') {
            url.searchParams.set('tab', 'business')
        } else {
            url.searchParams.delete('tab')
        }
        window.history.replaceState({}, '', url.toString())
    }
}

const isAllowed = key => props.allowedMap?.[key] !== false

const isModifiedFromBusiness = key => {
    const bizVal = Boolean(props.resolvedBusinessDefaults?.[key] ?? true)
    const userVal = Boolean(userForm.visibility?.[key] ?? true)
    return userVal !== bizVal
}

const countVisibleInGroup = group => {
    return group.items.filter(item => Boolean(activeForm.value.visibility?.[item.value])).length
}

const toggleKey = key => {
    if (isBusy.value) return
    activeForm.value.visibility[key] = !activeForm.value.visibility[key]
}

const setGroupVisibility = (group, value) => {
    if (isBusy.value) return
    for (const item of group.items) {
        activeForm.value.visibility[item.value] = Boolean(value)
    }
}

const save = () => {
    const targetRoute =
        activeTab.value === 'business'
            ? route('settings.report-display.business.update')
            : route('settings.report-display.user.update')

    activeForm.value.put(targetRoute, {
        preserveState: true,
        preserveScroll: true,
    })
}

const confirmReset = () => {
    if (!canResetActiveTab.value) return

    const isBiz = activeTab.value === 'business'
    modalStore.confirm({
        title: isBiz ? 'Reset Default Bisnis?' : 'Reset Preferensi Saya?',
        message: isBiz
            ? 'Default bisnis akan dikembalikan sehingga seluruh laporan dan ringkasan ditampilkan secara standar.'
            : 'Seluruh penyesuaian pribadi Anda akan dihapus dan kembali mengikuti pengaturan default bisnis.',
        type: 'warning',
        confirmText: isBiz ? 'Ya, Reset ke Standar' : 'Ya, Reset ke Default Bisnis',
        cancelText: 'Batal',
        onConfirm: () => {
            isResetting.value = true
            router.delete(
                isBiz
                    ? route('settings.report-display.business.reset')
                    : route('settings.report-display.user.reset'),
                {
                    preserveScroll: true,
                    onFinish: () => {
                        isResetting.value = false
                    },
                }
            )
        },
    })
}
</script>
