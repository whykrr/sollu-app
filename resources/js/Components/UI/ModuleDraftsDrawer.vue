<template>
    <div class="space-y-3">
        <div
            class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600"
        >
            <span>
                Menampilkan draf <strong>{{ label }}</strong> Anda
                <template v-if="activeOutletName">
                    di outlet <strong>{{ activeOutletName }}</strong>
                </template>
            </span>
            <Link
                :href="route('drafts.index', { document_type: documentType })"
                class="font-semibold text-main hover:underline shrink-0"
                @click="popUpStore.close()"
            >
                Buka Pusat Draf
            </Link>
        </div>

        <div
            v-if="drafts.length === 0"
            class="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 py-10 px-4 text-center"
        >
            <p class="text-sm font-medium text-slate-600">Belum ada draf tersimpan</p>
            <p class="text-xs text-slate-400 mt-1">
                Klik <strong>Simpan Draf</strong> pada formulir kapan pun untuk melanjutkan nanti.
            </p>
        </div>

        <div v-else class="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white">
            <div
                v-for="item in drafts"
                :key="item.id"
                class="p-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 hover:bg-slate-50/70 transition-colors"
            >
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-semibold text-sm text-slate-900 truncate">
                            {{ item.title }}
                        </span>
                        <span
                            v-if="item.is_handed_over && item.assigned_by_name"
                            class="badge badge-info text-[10px]"
                        >
                            Dari {{ item.assigned_by_name }}
                        </span>
                        <span v-if="item.is_expiring_soon" class="badge badge-warning text-[10px]">
                            Segera Kadaluwarsa
                        </span>
                    </div>
                    <p v-if="item.handover_note" class="text-xs text-sky-800 italic">
                        "{{ item.handover_note }}"
                    </p>
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-slate-500">
                        <span v-if="item.outlet_name">{{ item.outlet_name }}</span>
                        <span v-if="item.summary_meta?.item_count">
                            • {{ item.summary_meta.item_count }} item
                        </span>
                        <span>• Diubah {{ formatRelative(item.last_edited_at) }}</span>
                    </div>
                </div>

                <div class="flex items-center gap-1.5 shrink-0">
                    <button
                        type="button"
                        class="btn btn-main btn-sm h-[30px] cursor-pointer"
                        :disabled="loadingId === item.id"
                        @click="resume(item)"
                    >
                        <FontAwesomeIcon
                            :icon="loadingId === item.id ? faSpinner : faPenToSquare"
                            :class="{ 'animate-spin': loadingId === item.id }"
                            class="mr-1"
                        />
                        <span>Lanjutkan</span>
                    </button>
                    <button
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[30px] w-[30px] p-0 cursor-pointer"
                        title="Serahkan ke rekan kerja"
                        @click="openAssign(item)"
                    >
                        <FontAwesomeIcon :icon="faShare" />
                    </button>
                    <button
                        type="button"
                        class="btn btn-flat btn-sm h-[30px] w-[30px] p-0 text-rose-500 hover:bg-rose-50 cursor-pointer"
                        title="Hapus draf"
                        @click="confirmDelete(item)"
                    >
                        <FontAwesomeIcon :icon="faTrash" />
                    </button>
                </div>
            </div>
        </div>
    </div>

    <Teleport v-if="isMounted" to="#popUpFooter">
        <div class="flex items-center justify-end w-full">
            <button type="button" class="btn btn-flat cursor-pointer" @click="popUpStore.close()">
                Tutup
            </button>
        </div>
    </Teleport>
</template>

<script setup>
import axios from 'axios'
import { ref, computed, onMounted } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPenToSquare, faShare, faSpinner, faTrash } from '@fortawesome/free-solid-svg-icons'
import AssignDraftModal from '@/Pages/App/Draft/Components/AssignDraftModal.vue'
import { useModalStore } from '@/store/notification'
import { usePopUpStore } from '@/store/popup'
import { useToastStore } from '@/store/toast'
import { useDraftStore } from '@/store/draft'

const props = defineProps({
    documentType: { type: String, required: true },
    label: { type: String, default: '' },
    initialDrafts: { type: Array, default: () => [] },
    onResume: { type: Function, required: true },
})

const page = usePage()
const modalStore = useModalStore()
const popUpStore = usePopUpStore()
const toast = useToastStore()
const draftStore = useDraftStore()

const isMounted = ref(false)
const drafts = ref([...props.initialDrafts])
const loadingId = ref(null)

const activeOutletName = computed(() => page.props.selectedOutlet?.name ?? null)

onMounted(() => {
    isMounted.value = true
})

const formatRelative = iso => {
    if (!iso) return '-'
    const d = new Date(iso)
    return d.toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    })
}

const reload = async () => {
    const res = await axios.get(route('api.internal.drafts.by-module', props.documentType))
    drafts.value = res.data?.data ?? []
    draftStore.fetchCounts()
}

const resume = async item => {
    loadingId.value = item.id
    try {
        const res = await axios.get(route('api.internal.drafts.show', item.id))
        const fullDraft = res.data?.data
        if (fullDraft) {
            props.onResume(fullDraft)
        }
    } catch (err) {
        toast.addToast({
            type: 'danger',
            title: 'Gagal Memuat Draf',
            message: err?.response?.data?.message || 'Tidak dapat memuat draf.',
        })
    } finally {
        loadingId.value = null
    }
}

const openAssign = item => {
    modalStore.open({
        title: 'Serahkan Draf',
        component: AssignDraftModal,
        props: {
            draft: item,
            onAssigned: () => reload(),
        },
        showFooter: false,
        size: 'max-w-md',
    })
}

const confirmDelete = item => {
    modalStore.confirm({
        title: 'Hapus Draf',
        message: `Hapus draf "${item.title}" secara permanen dari Pusat Draf?`,
        type: 'danger',
        confirmText: 'Ya, Hapus',
        cancelText: 'Batal',
        onConfirm: async () => {
            try {
                await axios.delete(route('api.internal.drafts.destroy', item.id))
                toast.addToast({
                    type: 'success',
                    title: 'Draf Dihapus',
                    message: 'Draf berhasil dihapus dari Pusat Draf.',
                })
                await reload()
            } catch (err) {
                toast.addToast({
                    type: 'danger',
                    title: 'Gagal Menghapus',
                    message: err?.response?.data?.message || 'Gagal menghapus draf.',
                })
            }
        },
    })
}
</script>
