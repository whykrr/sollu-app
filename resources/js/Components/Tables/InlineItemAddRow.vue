<template>
    <tr data-nav-row="add" class="bg-slate-50/60 border-t border-slate-200/80">
        <td
            v-if="hasIndexColumn"
            class="px-2.5 py-2 text-center text-slate-400 align-middle whitespace-nowrap"
        >
            <FontAwesomeIcon :icon="faPlus" class="text-[10px]" />
        </td>

        <td
            class="px-2 py-2 align-middle"
            :class="stickyItemCol ? 'table-sticky-col table-sticky-col-muted' : ''"
        >
            <AsyncSelectField
                :id="id"
                ref="selectRef"
                :model-value="null"
                :placeholder="placeholder"
                :search-placeholder="searchPlaceholder"
                :api-url="apiUrl"
                :api-params="apiParams"
                :search-param-name="searchParamName"
                :limit-param-name="limitParamName"
                :limit="limit"
                :option-value="optionValue"
                :option-label="optionLabel"
                :disabled="disabled"
                :disabled-ids="disabledIds"
                :disabled-badge-text="disabledBadgeText"
                :allow-select-disabled="allowSelectDisabled"
                :min-dropdown-width="minDropdownWidth"
                :reset-on-select="true"
                :clearable="false"
                :auto-focus-trigger-on-close="false"
                :emit-cell-advance="false"
                size="sm"
                @select="item => emit('select', item)"
                @duplicate="item => emit('duplicate', item)"
            >
                <template #option="slotProps">
                    <slot name="option" v-bind="slotProps" />
                </template>
            </AsyncSelectField>
        </td>

        <td
            v-if="trailingColspan > 0"
            :colspan="trailingColspan"
            class="px-2.5 py-2 align-middle text-[11px] text-slate-400 italic whitespace-nowrap"
        >
            <slot name="hint">
                {{ hint }}
            </slot>
        </td>
    </tr>
</template>

<script setup>
import { ref } from 'vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faPlus } from '@fortawesome/free-solid-svg-icons'
import AsyncSelectField from '@/Components/Form/AsyncSelectField.vue'

defineProps({
    id: {
        type: String,
        default: () => `inline-add-item-${Math.random().toString(36).substring(2, 9)}`,
    },
    apiUrl: {
        type: String,
        required: true,
    },
    apiParams: {
        type: Object,
        default: () => ({}),
    },
    searchParamName: {
        type: String,
        default: 'search',
    },
    limitParamName: {
        type: String,
        default: 'limit',
    },
    limit: {
        type: Number,
        default: 15,
    },
    optionValue: {
        type: [String, Function],
        default: 'id',
    },
    optionLabel: {
        type: [String, Function],
        default: 'name',
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    disabledIds: {
        type: Array,
        default: () => [],
    },
    disabledBadgeText: {
        type: String,
        default: 'Sudah di Form',
    },
    allowSelectDisabled: {
        type: Boolean,
        default: false,
    },
    minDropdownWidth: {
        type: Number,
        default: 340,
    },
    placeholder: {
        type: String,
        default: '+ Ketik / pilih barang...',
    },
    searchPlaceholder: {
        type: String,
        default: 'Cari nama barang, SKU, atau barcode...',
    },
    hint: {
        type: String,
        default: 'Pilih barang lalu tekan Enter untuk lanjut mengisi detail.',
    },
    hasIndexColumn: {
        type: Boolean,
        default: true,
    },
    trailingColspan: {
        type: Number,
        default: 0,
    },
    stickyItemCol: {
        type: Boolean,
        default: true,
    },
})

const emit = defineEmits(['select', 'duplicate'])

const selectRef = ref(null)

const focus = () => selectRef.value?.focus?.()
const open = () => selectRef.value?.open?.()

defineExpose({ focus, open })
</script>
