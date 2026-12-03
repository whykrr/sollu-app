<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Pengaturan Inventori"
                description="Kelola kebijakan pemisahan tugas (kontrol internal) untuk transaksi persediaan di tokomu"
            />
        </template>

        <!-- Segregation of Duties (SoD) -->
        <div
            v-feature.mask="$enums.FeatureEnum.DOUBLE_AUTHORIZATION"
            class="grid grid-cols-1 lg:grid-cols-12 gap-4 pb-12"
        >
            <!-- Left Column: SoD Configuration -->
            <div class="lg:col-span-8 flex flex-col gap-4">
                <!-- Banner: Mode SoD Aktif -->
                <div
                    class="bg-white rounded-xl border border-slate-200 p-4 sm:p-5 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4"
                >
                    <div class="flex items-start gap-3.5">
                        <div
                            class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-white font-bold"
                            :class="formSod.enabled ? 'bg-sky-600' : 'bg-slate-600'"
                        >
                            <FontAwesomeIcon
                                :icon="formSod.enabled ? faUserShield : faHandshake"
                                class="text-lg"
                            />
                        </div>
                        <div class="space-y-0.5">
                            <div class="flex items-center gap-2">
                                <span class="text-xs font-medium text-slate-500"
                                    >Mode Kontrol:</span
                                >
                                <span
                                    class="badge text-xs font-semibold px-2 py-0.5"
                                    :class="formSod.enabled ? 'badge-info' : 'badge-gray'"
                                >
                                    {{
                                        formSod.enabled
                                            ? 'Supervisi & SoD Aktif'
                                            : 'Mode Fleksibel (Langsung Selesai)'
                                    }}
                                </span>
                            </div>
                            <h3 class="text-base font-bold text-slate-800">
                                {{
                                    formSod.enabled
                                        ? 'Validasi Supervisi & Pemisahan Tugas (Dual Control)'
                                        : 'Fleksibilitas Penuh (Persetujuan Otomatis)'
                                }}
                            </h3>
                            <p class="text-xs text-slate-500">
                                {{
                                    formSod.enabled
                                        ? 'Transaksi inventori (Penyesuaian, Opname, Transfer, Pesanan Pembelian) mewajibkan persetujuan supervisor dan melarang persetujuan oleh pembuat transaksi.'
                                        : 'Cocok untuk tim ramping / toko mandiri: staf operasional dapat langsung menyimpan dan menerapkan perubahan stok tanpa menunggu persetujuan kedua.'
                                }}
                            </p>
                        </div>
                    </div>

                    <!-- Master Switch -->
                    <div class="flex items-center gap-2 self-end sm:self-center">
                        <Switch v-model="formSod.enabled" size="lg" />
                    </div>
                </div>

                <!-- Scope Info Card -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                    <div class="border-b border-slate-100 pb-3">
                        <h4 class="text-sm font-bold text-slate-800 flex items-center gap-2">
                            <FontAwesomeIcon :icon="faSliders" class="text-main" />
                            <span>Cakupan Alur Validasi Supervisi</span>
                        </h4>
                        <p class="text-xs text-slate-500 mt-0.5">
                            Pengaturan master ini berlaku seragam di seluruh modul inventori toko:
                        </p>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faSliders" class="text-slate-500 text-xs" />
                                <span>Penyesuaian Stok (Stock Adjustment)</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Perubahan stok wajib diverifikasi oleh supervisor berizin khusus dan dilarang disetujui sendiri oleh pembuat draf.'
                                        : 'Staf dapat memilih "Simpan & Terapkan" untuk langsung memperbarui saldo stok seketika, atau menyimpannya sebagai draf.'
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faBoxesStacked"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Stock Opname & Rekonsiliasi</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Hasil opname fisik diajukan sebagai draf review dan disetujui oleh supervisor sebelum mutasi selisih diterapkan.'
                                        : 'Staf dapat menyimpan progres penghitungan fisik atau langsung menyelesaikan rekonsiliasi opname.'
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faStore" class="text-slate-500 text-xs" />
                                <span>Transfer Stok Antar-Cabang</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Permintaan transfer wajib disetujui terlebih dahulu sebelum dikirim, serta penerima di cabang tujuan harus berbeda dari pengirim.'
                                        : 'Transfer otomatis berstatus disetujui saat dibuat sehingga langsung siap dikirim dan diterima staf cabang.'
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faBagShopping"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Pesanan Pembelian & Penerimaan Barang</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Pengiriman PO ke vendor membutuhkan otorisasi supervisor, dan penerima fisik barang harus staf yang berbeda dari pembuat PO.'
                                        : 'Staf pembuat PO dapat langsung memesan ke pemasok dan mencatat barang yang diterima di toko.'
                                }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Emergency Bypass Card -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                    <div class="flex items-start justify-between gap-4">
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faKey" class="text-amber-500" />
                                <span>Izin Bypass Pemilik Usaha (Owner Emergency Override)</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Izinkan pemilik usaha (Owner / Superadmin) menyetujui transaksi
                                mereka sendiri dalam kondisi mendesak/darurat, meskipun supervisi
                                dan pemisahan tugas sedang aktif.
                            </p>
                        </div>
                        <Switch
                            v-model="formSod.allow_owner_bypass"
                            size="md"
                            :disabled="!formSod.enabled"
                        />
                    </div>
                </div>

                <!-- Sticky Bottom Action Bar SoD -->
                <div
                    class="flex items-center justify-between sticky bottom-4 z-10 bg-white/95 backdrop-blur-xs p-4 rounded-xl border border-slate-200"
                >
                    <div class="text-xs text-slate-500">
                        <span
                            v-if="hasSodChanges"
                            class="text-amber-600 font-medium flex items-center gap-1"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" />
                            Ada perubahan pengaturan pemisahan tugas yang belum disimpan.
                        </span>
                        <span v-else class="text-slate-400">
                            Pengaturan sesuai dengan status tersimpan.
                        </span>
                    </div>

                    <button
                        type="button"
                        class="btn btn-main px-5 py-2 text-sm flex items-center gap-2"
                        :disabled="formSod.processing || !hasSodChanges"
                        @click="saveSodSettings"
                    >
                        <FontAwesomeIcon
                            v-if="formSod.processing"
                            :icon="faSpinner"
                            class="animate-spin"
                        />
                        <FontAwesomeIcon v-else :icon="faSave" />
                        <span>{{
                            formSod.processing ? 'Menyimpan...' : 'Simpan Pengaturan SoD'
                        }}</span>
                    </button>
                </div>
            </div>

            <!-- Right Column: Guide & Explanations -->
            <div class="lg:col-span-4 flex flex-col gap-4">
                <!-- Info Card: Prinsip 4-Eyes -->
                <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
                    <h4
                        class="text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100 pb-2 flex items-center gap-2"
                    >
                        <FontAwesomeIcon :icon="faShieldHalved" class="text-main" />
                        <span>Mengapa Butuh SoD?</span>
                    </h4>

                    <div class="space-y-2.5 text-xs text-slate-600 leading-relaxed">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Prinsip 4 Mata (Four-Eyes Principle)
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Setiap transaksi yang mempengaruhi nilai saldo persediaan
                                diverifikasi oleh setidaknya dua individu berbeda.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Mencegah Kecurangan & Selisih
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Mengurangi risiko pencurian barang yang ditutupi dengan pembuatan
                                penyesuaian stok rusak fiktif secara sepihak.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">Kepatuhan Standar Audit</div>
                            <p class="text-[11px] text-slate-500">
                                Memenuhi syarat audit internal dan laporan pertanggungjawaban
                                akuntansi bisnis modern.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </MainPage>
</template>

<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Switch from '@/Components/Form/Switch.vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBoxesStacked,
    faSliders,
    faBagShopping,
    faInfoCircle,
    faSave,
    faSpinner,
    faUserShield,
    faHandshake,
    faStore,
    faKey,
    faShieldHalved,
} from '@fortawesome/free-solid-svg-icons'
import { useToastStore } from '@/store/toast'

const props = defineProps({
    sodSettings: {
        type: Object,
        default: () => ({
            enabled: false,
            allow_owner_bypass: true,
        }),
    },
})

const toastStore = useToastStore()

// SoD Settings Form
const formSod = useForm({
    enabled: props.sodSettings?.enabled ?? false,
    allow_owner_bypass: props.sodSettings?.allow_owner_bypass ?? true,
})

const hasSodChanges = computed(() => {
    return (
        formSod.enabled !== (props.sodSettings?.enabled ?? false) ||
        formSod.allow_owner_bypass !== (props.sodSettings?.allow_owner_bypass ?? true)
    )
})

const saveSodSettings = () => {
    formSod.put(route('settings.inventory.sod.update'), {
        preserveScroll: true,
        onSuccess: () => {
            toastStore.success('Pengaturan pemisahan tugas (SoD) berhasil diperbarui!')
        },
        onError: () => {
            toastStore.error('Gagal memperbarui pengaturan pemisahan tugas.')
        },
    })
}
</script>
