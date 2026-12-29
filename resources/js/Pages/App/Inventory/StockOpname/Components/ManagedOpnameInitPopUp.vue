<template>
    <div>
        <div
            v-if="activeConflictForOutlet"
            class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900"
        >
            <div class="font-bold">Outlet memiliki sesi opname aktif</div>
            <p class="text-[11px] text-amber-800 mt-0.5">
                Outlet ini sedang menjalankan
                <strong>{{ activeConflictForOutlet.opname_number }}</strong>. Selesaikan atau
                batalkan sesi tersebut terlebih dahulu.
            </p>
        </div>

        <div v-if="errorMessage" class="mb-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">
            {{ errorMessage }}
        </div>

        <form class="space-y-4" @submit.prevent="submit">
            <!-- Outlet -->
            <div v-if="outletOptions.length > 1 && !selectedOutlet">
                <SearchableDropdownField
                    id="managed_outlet_id"
                    v-model="form.outlet_id"
                    label="Pilih Outlet"
                    placeholder="Pilih Outlet..."
                    search-placeholder="Cari outlet..."
                    :options="outletOptions"
                    :error="errors.outlet_id"
                    required
                />
            </div>

            <!-- Scope Selection (4 clear cards) -->
            <div class="space-y-2">
                <label class="block text-xs font-bold text-slate-800">
                    Cakupan Barang Sesi Opname <span class="text-danger">*</span>
                </label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5" role="radiogroup">
                    <button
                        v-for="opt in scopeOptions"
                        :key="opt.value"
                        type="button"
                        role="radio"
                        :aria-checked="form.scope_type === opt.value"
                        class="text-left rounded-xl border p-3 cursor-pointer outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 transition-colors"
                        :class="
                            form.scope_type === opt.value
                                ? 'border-main bg-main/5 ring-1 ring-main/40'
                                : 'border-slate-200 bg-white hover:border-slate-300'
                        "
                        @click="form.scope_type = opt.value"
                    >
                        <div class="text-xs font-bold text-slate-800">{{ opt.label }}</div>
                        <p class="text-[11px] text-slate-500 mt-0.5 leading-relaxed">
                            {{ opt.description }}
                        </p>
                    </button>
                </div>
                <div v-if="errors.scope_type" class="text-xs text-danger">
                    {{ errors.scope_type }}
                </div>
            </div>

            <!-- Category Picker (when scope = category) -->
            <div v-if="form.scope_type === 'category'">
                <SearchableDropdownField
                    id="managed_scope_category_id"
                    v-model="form.scope_category_id"
                    label="Kategori Produk"
                    placeholder="Pilih kategori produk..."
                    search-placeholder="Cari kategori..."
                    :options="categoryOptions"
                    :loading="loadingCategories"
                    :error="errors.scope_category_id"
                    required
                />
            </div>

            <!-- Operational Mode: Live Opname vs Auto-Freeze -->
            <div class="space-y-2">
                <label class="block text-xs font-bold text-slate-800">
                    Mode Operasional Toko
                </label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5" role="radiogroup">
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="!form.auto_freeze_outlet"
                        class="text-left rounded-xl border p-3 cursor-pointer outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 transition-colors"
                        :class="
                            !form.auto_freeze_outlet
                                ? 'border-sky-600 bg-sky-50/60 ring-1 ring-sky-600/40'
                                : 'border-slate-200 bg-white hover:border-slate-300'
                        "
                        @click="form.auto_freeze_outlet = false"
                    >
                        <div class="text-xs font-bold text-slate-800">
                            Live Opname (Toko Berjalan)
                        </div>
                        <p class="text-[11px] text-slate-500 mt-0.5 leading-relaxed">
                            Transaksi kasir tetap berjalan normal. Sistem merekam waktu hitung tiap
                            barang &amp; merekonsiliasi otomatis.
                        </p>
                    </button>

                    <button
                        type="button"
                        role="radio"
                        :aria-checked="form.auto_freeze_outlet"
                        class="text-left rounded-xl border p-3 cursor-pointer outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 transition-colors"
                        :class="
                            form.auto_freeze_outlet
                                ? 'border-amber-600 bg-amber-50/60 ring-1 ring-amber-600/40'
                                : 'border-slate-200 bg-white hover:border-slate-300'
                        "
                        @click="form.auto_freeze_outlet = true"
                    >
                        <div class="text-xs font-bold text-slate-800">
                            Bekukan Stok Otomatis (Auto-Freeze)
                        </div>
                        <p class="text-[11px] text-slate-500 mt-0.5 leading-relaxed">
                            Blokir sementara transaksi stok outlet selama opname berlangsung &amp;
                            cairkan otomatis saat selesai/ditolak.
                        </p>
                    </button>
                </div>
            </div>

            <!-- Blind Count Toggle -->
            <label
                for="managed_blind_count"
                class="rounded-lg border border-slate-200 bg-slate-50/50 p-3 flex items-center justify-between gap-3 cursor-pointer select-none hover:bg-slate-50 transition-colors"
            >
                <div>
                    <div class="text-xs font-bold text-slate-800">
                        Mode Hitung Buta (Blind Count)
                    </div>
                    <p class="text-[11px] text-slate-500">
                        Sembunyikan stok sistem di lembar hitung, API, dan template Excel selama
                        penghitungan berlangsung.
                    </p>
                </div>
                <Switch id="managed_blind_count" v-model="form.is_blind_count" size="sm" />
            </label>

            <TextareaField
                id="managed_notes"
                v-model="form.notes"
                label="Catatan Sesi (Opsional)"
                placeholder="Mis. Stock Opname Akhir Bulan, Rak A-C, Tim Pagi..."
                :error="errors.notes"
                rows="2"
            />
        </form>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button
                type="button"
                class="btn btn-flat cursor-pointer"
                :disabled="isSubmitting"
                @click="popUpStore.close()"
            >
                Batal
            </button>
            <button
                type="button"
                class="btn btn-main cursor-pointer inline-flex items-center gap-1.5"
                :disabled="
                    isSubmitting ||
                    !form.outlet_id ||
                    hasActiveSessionConflict ||
                    (form.scope_type === 'category' && !form.scope_category_id)
                "
                @click="submit"
            >
                <FontAwesomeIcon v-if="isSubmitting" :icon="faSpinner" class="animate-spin" />
                <span>Buat &amp; Buka Lembar Hitung</span>
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faSpinner } from '@fortawesome/free-solid-svg-icons'
import { useAuth } from '@/Composable/useAuth'
import { useStockOpname } from '@/Composable/useStockOpname'
import { usePopUpStore } from '@/store/popup'
import { useToastStore } from '@/store/toast'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import Switch from '@/Components/Form/Switch.vue'

const props = defineProps({
    opnameSettings: { type: Object, default: () => ({}) },
    activeSessions: { type: Array, default: () => [] },
    onCreated: { type: Function, default: null },
})

const popUpStore = usePopUpStore()
const toastStore = useToastStore()
const { outlets: userOutlets, selectedOutlet } = useAuth()
const { extractValidationMessage } = useStockOpname()

const isMounted = ref(false)
const isSubmitting = ref(false)
const loadingCategories = ref(false)
const categories = ref([])
const errorMessage = ref('')
const errors = reactive({})

const scopeOptions = [
    {
        value: 'all_outlet',
        label: 'Seluruh Barang Outlet',
        description: 'Otomatis muat semua produk & bahan baku aktif di outlet.',
    },
    {
        value: 'category',
        label: 'Per Kategori Produk',
        description: 'Cycle count fokus pada satu kategori produk tertentu.',
    },
    {
        value: 'raw_materials',
        label: 'Semua Bahan Baku',
        description: 'Hitung seluruh bahan baku (raw material) tanpa kategori.',
    },
    {
        value: 'custom',
        label: 'Pilih Barang Manual',
        description: 'Susun daftar hitung manual di lembar kerja atau via Excel.',
    },
]

const outletOptions = computed(() =>
    (userOutlets.value || []).map(store => ({
        label: store.name,
        value: store.id,
    }))
)

const categoryOptions = computed(() =>
    categories.value.map(cat => ({
        label: cat.name,
        value: cat.id,
    }))
)

const initialOutletId =
    selectedOutlet.value?.id || (userOutlets.value?.length === 1 ? userOutlets.value[0].id : '')

const form = reactive({
    outlet_id: initialOutletId,
    scope_type: 'all_outlet',
    scope_category_id: '',
    auto_freeze_outlet: Boolean(props.opnameSettings?.default_auto_freeze),
    is_blind_count: Boolean(props.opnameSettings?.default_blind_count),
    notes: '',
})

const activeConflictForOutlet = computed(() => {
    if (!form.outlet_id) return null
    return props.activeSessions.find(s => String(s.outlet_id) === String(form.outlet_id)) || null
})

const hasActiveSessionConflict = computed(() => Boolean(activeConflictForOutlet.value))

const loadCategories = async () => {
    loadingCategories.value = true
    try {
        const res = await axios.get(route('inventory.opnames.categories'))
        categories.value = res.data?.data || []
    } catch {
        categories.value = []
    } finally {
        loadingCategories.value = false
    }
}

onMounted(() => {
    isMounted.value = true
    loadCategories()
})

const submit = async () => {
    if (isSubmitting.value || !form.outlet_id) return
    errorMessage.value = ''
    Object.keys(errors).forEach(k => delete errors[k])
    isSubmitting.value = true

    try {
        const res = await axios.post(route('inventory.opnames.sessions.store'), {
            outlet_id: form.outlet_id,
            scope_type: form.scope_type,
            scope_category_id: form.scope_type === 'category' ? form.scope_category_id : null,
            auto_freeze_outlet: form.auto_freeze_outlet,
            is_blind_count: form.is_blind_count,
            notes: form.notes || null,
        })

        const created = res.data?.data
        toastStore.success(res.data?.message || 'Sesi opname berhasil dibuat.')
        router.reload({ only: ['opnames', 'activeSessions'] })

        if (created && typeof props.onCreated === 'function') {
            props.onCreated(created)
        } else {
            popUpStore.close()
        }
    } catch (err) {
        const fieldErrors = err?.response?.data?.errors || {}
        Object.keys(fieldErrors).forEach(k => {
            errors[k] = Array.isArray(fieldErrors[k]) ? fieldErrors[k][0] : fieldErrors[k]
        })
        errorMessage.value = extractValidationMessage(err, 'Gagal membuat sesi opname.')
    } finally {
        isSubmitting.value = false
    }
}
</script>
