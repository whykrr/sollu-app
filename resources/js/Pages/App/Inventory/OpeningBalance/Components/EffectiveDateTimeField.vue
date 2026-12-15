<template>
    <div>
        <label class="block text-xs font-semibold text-slate-700 mb-1">
            {{ label }} <span v-if="required" class="text-danger">*</span>
        </label>
        <div class="flex items-center gap-1.5">
            <input
                v-model="datePart"
                type="date"
                :max="today"
                class="form-input flex-1 min-w-0 text-xs rounded-lg border border-slate-300 px-2.5 py-2 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                @change="onDateChange"
            />
            <input
                v-model="timePart"
                type="time"
                :max="datePart === today ? formatISOTime(new Date()) : undefined"
                class="form-input w-24 shrink-0 text-xs rounded-lg border border-slate-300 px-2 py-2 bg-white focus:border-main focus:ring-1 focus:ring-inset focus:ring-main/30"
                @change="onTimeChange"
            />
        </div>
        <div v-if="error" class="text-xs text-danger mt-1">
            {{ error }}
        </div>
    </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { formatISODate, formatISOTime, resolveDefaultEffectiveTime } from '@/Composable/date.js'

const props = defineProps({
    modelValue: { type: String, default: '' },
    label: { type: String, default: 'Tanggal & Jam Efektif' },
    required: { type: Boolean, default: false },
    error: { type: String, default: '' },
})

const emit = defineEmits(['update:modelValue', 'change'])

const today = formatISODate(new Date())
const datePart = ref(props.modelValue ? formatISODate(props.modelValue) : today)
const timePart = ref(
    props.modelValue
        ? formatISOTime(props.modelValue) || resolveDefaultEffectiveTime(datePart.value, today)
        : formatISOTime(new Date())
)

const emitCombined = () => {
    const resolvedTime = timePart.value || resolveDefaultEffectiveTime(datePart.value, today)
    timePart.value = resolvedTime
    const nextValue = datePart.value ? `${datePart.value} ${resolvedTime}` : ''
    emit('update:modelValue', nextValue)
    emit('change', nextValue)
}

const onDateChange = () => {
    timePart.value = resolveDefaultEffectiveTime(datePart.value, today)
    emitCombined()
}

const onTimeChange = () => {
    emitCombined()
}

watch(
    () => props.modelValue,
    nextVal => {
        if (!nextVal) return
        const nextDate = formatISODate(nextVal)
        const nextTime = formatISOTime(nextVal)
        if (nextDate && nextDate !== datePart.value) {
            datePart.value = nextDate
        }
        if (nextTime && nextTime !== timePart.value) {
            timePart.value = nextTime
        }
    }
)
</script>
