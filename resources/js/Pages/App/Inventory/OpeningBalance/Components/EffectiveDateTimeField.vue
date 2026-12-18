<template>
    <div>
        <label
            v-if="label"
            :for="dateInputId"
            class="label block mb-0"
            :class="{ '!text-xs': size === 'sm', '!text-base': size === 'lg' }"
        >
            {{ label }} <span v-if="required" class="text-danger">*</span>
        </label>
        <div class="flex items-center gap-1.5">
            <input
                :id="dateInputId"
                v-model="datePart"
                type="date"
                :max="today"
                class="form flex-1 min-w-0"
                :class="[sizeClasses, { 'is-invalid': error }]"
                @change="onDateChange"
            />
            <input
                :id="timeInputId"
                v-model="timePart"
                type="time"
                :max="datePart === today ? formatISOTime(new Date()) : undefined"
                aria-label="Jam efektif"
                class="form w-28 shrink-0"
                :class="[sizeClasses, { 'is-invalid': error }]"
                @change="onTimeChange"
            />
        </div>
        <span v-if="error" class="block text-xs text-danger mt-1">
            {{ error }}
        </span>
    </div>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'
import { formatISODate, formatISOTime, resolveDefaultEffectiveTime } from '@/Composable/date.js'

const props = defineProps({
    id: { type: String, default: '' },
    modelValue: { type: String, default: '' },
    label: { type: String, default: 'Tanggal & Jam Efektif' },
    required: { type: Boolean, default: false },
    error: { type: String, default: '' },
    size: {
        type: String,
        default: 'base',
        validator: v => ['sm', 'base', 'adaptive', 'lg'].includes(v),
    },
})

const emit = defineEmits(['update:modelValue', 'change'])

const uid = useId()
const dateInputId = computed(() => props.id || `effective_date_${uid}`)
const timeInputId = computed(() => `${dateInputId.value}_time`)
const sizeClasses = computed(() => ({
    'sm h-[30px]': props.size === 'sm',
    lg: props.size === 'lg',
    adaptive: props.size === 'adaptive',
}))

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
