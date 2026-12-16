<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Pusat Draf Dokumen"
                description="Lanjutkan pengisian dokumen yang belum selesai atau serahkan ke rekan kerja tanpa mengotori daftar dokumen resmi."
            />
        </template>

        <template #filter>
            <DraftFilter
                :filters="filters"
                :counts="counts"
                :outlets="outlets"
                :document-types="documentTypes"
                :can-manage-team="canManageTeam"
                @change-tab="changeTab"
                @update="updateQuery"
            />
        </template>

        <Table
            :headers="headers"
            :data="drafts.data"
            :action="true"
            :sort="filters.sort"
            :sort-direction="filters.direction"
            :row-class="rowClass"
            empty-title="Belum ada draf di tab ini"
            empty-message="Simpan progres formulir mana pun dengan tombol Simpan Draf untuk melanjutkannya kapan saja."
            @sort="onSort"
        >
            <template #document_type="{ row }">
                <span class="badge whitespace-nowrap" :class="row.document_type_color || 'badge-gray'">
                    {{ row.document_type_label }}
                </span>
            </template>

            <template #title="{ row }">
                <div class="min-w-0 space-y-0.5">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-semibold text-slate-900">{{ row.title }}</span>
                        <span
                            v-if="row.is_handed_over && activeTab === 'mine' && row.assigned_by_name"
                            class="badge badge-info text-[10px]"
                        >
                            Dari {{ row.assigned_by_name }}
                        </span>
                        <span v-if="row.is_expiring_soon" class="badge badge-warning text-[10px]">
                            Kadaluwarsa &lt; 7 hari
                        </span>
                    </div>
                    <p v-if="row.handover_note" class="text-[11px] text-sky-800 italic truncate max-w-md">
                        "{{ row.handover_note }}"
                    </p>
                    <div class="flex flex-wrap items-center gap-x-2 text-[11px] text-slate-500">
                        <span v-if="row.summary_meta?.counterparty">
                            {{ row.summary_meta.counterparty }}
                        </span>
                        <span v-if="row.summary_meta?.item_count">
                            • {{ row.summary_meta.item_count }} item
                        </span>
                        <span v-if="row.summary_meta?.estimated_total">
                            • {{ formatCurrency(row.summary_meta.estimated_total) }}
                        </span>
                    </div>
                </div>
            </template>

            <template #outlet="{ row }">
                <span class="text-xs text-slate-700 whitespace-nowrap">
                    {{ row.is_outlet_scoped ? row.outlet_name || 'Belum dipilih' : 'Semua Outlet (Bisnis)' }}
                </span>
            </template>

            <template #holder="{ row }">
                <div class="text-xs space-y-0.5">
                    <div class="font-medium text-slate-800">
                        {{ row.assigned_to_name || '-' }}
                    </div>
                    <div v-if="row.created_by !== row.assigned_to" class="text-[11px] text-slate-500">
                        Dibuat: {{ row.created_by_name || '-' }}
                    </div>
                </div>
            </template>

            <template #last_edited_at="{ row }">
                <div class="text-xs text-slate-700 whitespace-nowrap">
                    <div>{{ formatDate(row.last_edited_at) }}</div>
                    <div class="text-[11px] text-slate-400">
                        Hapus otomatis: {{ formatDateShort(row.expires_at) }}
                    </div>
                </div>
            </template>

            <template #action="{ row }">
                <div class="flex items-center justify-end gap-1.5" @click.stop>
                    <!-- Active holder can resume -->
                    <button
                        v-if="row.assigned_to === currentUserId"
                        type="button"
                        class="btn btn-main btn-sm h-[28px] whitespace-nowrap cursor-pointer"
                        :disabled="resumingId === row.id"
                        @click="resumeDraft(row)"
                    >
                        <FontAwesomeIcon
                            :icon="resumingId === row.id ? faSpinner : faPenToSquare"
                            :class="{ 'animate-spin': resumingId === row.id }"
                            class="mr-1"
                        />
                        <span>Lanjutkan</span>
                    </button>

                    <!-- Reclaim button on Handed Over tab (or Team tab) -->
                    <button
                        v-if="
                            row.assigned_to !== currentUserId &&
                            (row.created_by === currentUserId || canManageTeam)
                        "
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[28px] whitespace-nowrap cursor-pointer"
                        :disabled="reclaimingId === row.id"
                        @click="reclaimDraft(row)"
                    >
                        <FontAwesomeIcon :icon="faRotateLeft" class="mr-1" />
                        <span>Tarik Kembali</span>
                    </button>

                    <!-- Assign / Reassign -->
                    <button
                        v-if="row.assigned_to === currentUserId || canManageTeam"
                        type="button"
                        class="btn btn-outline-secondary btn-sm h-[28px] w-[28px] p-0 cursor-pointer"
                        title="Serahkan ke rekan kerja"
                        @click="openAssignModal(row)"
                    >
                        <FontAwesomeIcon :icon="faShare" />
                    </button>

                    <!-- Delete -->
                    <button
                        v-if="
                            row.assigned_to === currentUserId ||
                            row.created_by === currentUserId ||
                            canManageTeam
                        "
                        type="button"
                        class="btn btn-flat btn-sm h-[28px] w-[28px] p-0 text-rose-500 hover:bg-rose-50 cursor-pointer"
                        title="Hapus draf"
                        @click="confirmDelete(row)"
                    >
                        <FontAwesomeIcon :icon="faTrash" />
                    </button>
                </div>
            </template>
        </Table>

        <template #footer>
            <Pagination :links="drafts.links" :meta="drafts" />
        </template>
    </MainPage>
</template>

<script setup>
import axios from 'axios'
import { ref, computed } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faPenToSquare,
    faRotateLeft,
    faShare,
    faSpinner,
    faTrash,
} from '@fortawesome/free-solid-svg-icons'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Table from '@/Components/Tables/Table.vue'
import Pagination from '@/Components/Tables/Pagination.vue'
import { useDraftStore } from '@/store/draft'
import { useModalStore } from '@/store/notification'
import { useToastStore } from '@/store/toast'
import DraftFilter from './Components/DraftFilter.vue'
import AssignDraftModal from './Components/AssignDraftModal.vue'

const props = defineProps({
    drafts: { type: Object, required: true },
    filters: { type: Object, required: true },
    counts: { type: Object, required: true },
    outlets: { type: Array, default: () => [] },
    documentTypes: { type: Array, default: () => [] },
    canManageTeam: { type: Boolean, default: false },
})

const page = usePage()
const draftStore = useDraftStore()
const modalStore = useModalStore()
const toast = useToastStore()

const resumingId = ref(null)
const reclaimingId = ref(null)

const currentUserId = computed(() => page.props.auth?.id ?? null)
const activeTab = computed(() => props.filters.tab || 'mine')

const headers = computed(() => [
    { label: 'Tipe', field: 'document_type', slot: 'document_type', sortable: true },
    { label: 'Judul & Ringkasan', field: 'title', slot: 'title', sortable: true },
    { label: 'Outlet', field: 'outlet', slot: 'outlet', sortable: false },
    {
        label: activeTab.value === 'mine' ? 'Pemegang / Pengirim' : 'Dipegang Oleh',
        field: 'holder',
        slot: 'holder',
        sortable: false,
    },
    { label: 'Terakhir Diubah', field: 'last_edited_at', slot: 'last_edited_at', sortable: true },
])

const rowClass = row => {
    if (props.filters.highlight && row.id === props.filters.highlight) {
        return 'bg-sky-50/80 ring-1 ring-inset ring-sky-200'
    }
    return ''
}

const formatCurrency = val => {
    const num = Number(val)
    if (!Number.isFinite(num) || num === 0) return ''
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(num)
}

const formatDate = iso => {
    if (!iso) return '-'
    return new Date(iso).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    })
}

const formatDateShort = iso => {
    if (!iso) return '-'
    return new Date(iso).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    })
}

const updateQuery = patch => {
    const query = {
        ...props.filters,
        ...patch,
    }
    Object.keys(query).forEach(k => {
        if (query[k] === '' || query[k] === null || query[k] === undefined) {
            delete query[k]
        }
    })
    router.get(route('drafts.index'), query, { preserveState: true, preserveScroll: true })
}

const changeTab = tab => {
    updateQuery({ tab, page: 1 })
}

const onSort = ({ field, direction }) => {
    updateQuery({ sort: field, direction })
}

const reloadList = () => {
    draftStore.fetchCounts()
    router.reload({ preserveState: true, preserveScroll: true })
}

const resumeDraft = async row => {
    resumingId.value = row.id
    try {
        await draftStore.resumeDraft(row.id)
    } catch (err) {
        toast.addToast({
            type: 'danger',
            title: 'Gagal Membuka Draf',
            message:
                err?.response?.data?.message ||
                'Draf tidak dapat dibuka atau Anda sudah tidak memiliki akses.',
        })
    } finally {
        resumingId.value = null
    }
}

const openAssignModal = row => {
    modalStore.open({
        title: 'Serahkan Draf Dokumen',
        component: AssignDraftModal,
        props: {
            draft: row,
            onAssigned: () => reloadList(),
        },
        showFooter: false,
        size: 'max-w-md',
    })
}

const reclaimDraft = async row => {
    reclaimingId.value = row.id
    try {
        const res = await axios.post(route('api.internal.drafts.reclaim', row.id))
        toast.addToast({
            type: 'success',
            title: 'Draf Ditarik Kembali',
            message: res.data?.message || 'Draf telah kembali ke daftar Draf Saya.',
        })
        reloadList()
    } catch (err) {
        toast.addToast({
            type: 'danger',
            title: 'Gagal Menarik Kembali',
            message: err?.response?.data?.message || 'Terjadi kendala saat menarik draf.',
        })
    } finally {
        reclaimingId.value = null
    }
}

const confirmDelete = row => {
    modalStore.confirm({
        title: 'Hapus Draf',
        message: `Hapus draf "${row.title}" secara permanen dari Pusat Draf?`,
        type: 'danger',
        confirmText: 'Ya, Hapus',
        cancelText: 'Batal',
        onConfirm: async () => {
            try {
                await axios.delete(route('api.internal.drafts.destroy', row.id))
                toast.addToast({
                    type: 'success',
                    title: 'Draf Dihapus',
                    message: 'Draf berhasil dihapus dari Pusat Draf.',
                })
                reloadList()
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
