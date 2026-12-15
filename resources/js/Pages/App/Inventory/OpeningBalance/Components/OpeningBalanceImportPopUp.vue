<template>
    <div>
        <form class="space-y-4" @submit.prevent="submit(true)">
            <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs text-slate-600 space-y-2">
                <p>
                    1. Pilih outlet dan <strong>Tanggal Efektif</strong>, lalu unduh template Excel (berisi daftar SKU aktif beserta snapshot stok &amp; HPP pada tanggal efektif tersebut).
                </p>
                <p>
                    2. Isi kolom <strong>Mode Input</strong> (<code>target</code>, <code>delta</code>, atau <code>cost_only</code>), <strong>Nilai Stok Target / Selisih</strong>, dan/atau <strong>HPP Baru</strong>. Baris yang kosong akan dilewati otomatis. Jika tanggal efektif mundur ke belakang, mutasi setelahnya akan dihitung ulang secara kronologis.
                </p>
                <button
                    type="button"
                    class="btn btn-outline-secondary btn-sm h-[30px] inline-flex items-center gap-1.5 cursor-pointer"
                    :disabled="!form.outlet_id"
                    @click="downloadTemplate"
                >
                    <FontAwesomeIcon :icon="faDownload" />
                    <span>Unduh Template Excel</span>
                </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <SearchableDropdownField
                    id="imp_outlet_id"
                    v-model="form.outlet_id"
                    label="Outlet"
                    :options="outletOptions"
                    :error="form.errors.outlet_id"
                    required
                />

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">
                        Tipe Dokumen <span class="text-danger">*</span>
                    </label>
                    <select
                        v-model="form.mode"
                        class="w-full text-xs rounded-lg border border-slate-300 px-3 py-2 bg-white"
                    >
                        <option v-for="opt in modeOptions" :key="opt.value" :value="opt.value">
                            {{ opt.label }}
                        </option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">
                        Tanggal &amp; Jam Efektif <span class="text-danger">*</span>
                    </label>
                    <div class="flex items-center gap-1.5">
                        <input
                            v-model="effectiveDatePart"
                            type="date"
                            :max="today"
                            class="flex-1 min-w-0 text-xs rounded-lg border border-slate-300 px-2.5 py-2 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                            @change="onEffectiveDatePartChange"
                        />
                        <input
                            v-model="effectiveTimePart"
                            type="time"
                            :max="effectiveDatePart === today ? formatISOTime(new Date()) : undefined"
                            class="w-24 shrink-0 text-xs rounded-lg border border-slate-300 px-2 py-2 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                            @change="onEffectiveTimePartChange"
                        />
                    </div>
                    <div v-if="form.errors.effective_date" class="text-xs text-danger mt-1">
                        {{ form.errors.effective_date }}
                    </div>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">
                    Berkas Excel / CSV <span class="text-danger">*</span>
                </label>
                <input
                    type="file"
                    accept=".xlsx,.xls,.csv"
                    class="w-full text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white"
                    @change="e => (form.file = e.target.files?.[0] || null)"
                />
                <div v-if="form.errors.file" class="text-xs text-danger mt-1">
                    {{ form.errors.file }}
                </div>
            </div>

            <TextareaField
                id="imp_notes"
                v-model="form.notes"
                label="Catatan Dokumen"
                placeholder="Contoh: Impor koreksi saldo awal migrasi Q4..."
                rows="2"
            />
        </form>

        <Teleport v-if="isMounted" to="#popUpFooter">
            <button type="button" class="btn btn-flat cursor-pointer" @click="close">Batal</button>
            <button
                type="button"
                class="btn btn-outline-secondary cursor-pointer"
                :disabled="form.processing || !form.file || !form.outlet_id"
                @click="submit(true)"
            >
                Impor sebagai Draf
            </button>
            <button
                type="button"
                class="btn btn-main cursor-pointer"
                :disabled="form.processing || !form.file || !form.outlet_id"
                @click="submit(false)"
            >
                {{ requiresSupervision ? 'Impor & Ajukan' : 'Impor & Terapkan' }}
            </button>
        </Teleport>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { faDownload } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import SearchableDropdownField from '@/Components/Form/SearchableDropdownField.vue'
import TextareaField from '@/Components/Form/TextareaField.vue'
import { formatISODate, formatISOTime, resolveDefaultEffectiveTime } from '@/Composable/date.js'
import { useAuth } from '@/Composable/useAuth'
import { useEnum } from '@/Composable/useEnum'
import { usePopUpStore } from '@/store/popup'

const props = defineProps({
    outlets: { type: Array, default: () => [] },
    requiresSupervision: { type: Boolean, default: false },
})

const popUpStore = usePopUpStore()
const { selectedOutlet } = useAuth()
const { getOptions } = useEnum()

const isMounted = ref(false)
onMounted(() => {
    isMounted.value = true
})

const outletOptions = computed(() =>
    (props.outlets || []).map(o => ({ value: String(o.id), label: o.name }))
)
const modeOptions = computed(() => getOptions('OpeningBalanceMode'))

const today = formatISODate(new Date())
const effectiveDatePart = ref(today)
const effectiveTimePart = ref(formatISOTime(new Date()))

const form = useForm({
    outlet_id:
        selectedOutlet.value?.id || (props.outlets?.length === 1 ? props.outlets[0].id : ''),
    mode: 'migration_correction',
    effective_date: `${today} ${effectiveTimePart.value}`,
    is_draft: true,
    notes: '',
    file: null,
})

const syncEffectiveDateField = () => {
    const dateVal = effectiveDatePart.value
    const timeVal = effectiveTimePart.value || resolveDefaultEffectiveTime(dateVal, today)
    effectiveTimePart.value = timeVal
    form.effective_date = dateVal ? `${dateVal} ${timeVal}` : ''
}

const onEffectiveDatePartChange = () => {
    effectiveTimePart.value = resolveDefaultEffectiveTime(effectiveDatePart.value, today)
    syncEffectiveDateField()
}

const onEffectiveTimePartChange = () => {
    syncEffectiveDateField()
}

const close = () => popUpStore.close()

const downloadTemplate = () => {
    if (!form.outlet_id) return
    window.open(
        route('inventory.opening-balances.template', {
            outlet_id: form.outlet_id,
            effective_date: form.effective_date || undefined,
        }),
        '_blank'
    )
}

const submit = isDraft => {
    form.is_draft = isDraft
    form.post(route('inventory.opening-balances.import'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: page => {
            if (!page.props.app?.flash?.failed) close()
        },
    })
}
</script>
