<template>
    <div class="flex flex-col gap-2 p-2.5 sm:p-3 bg-white rounded-lg border border-slate-200 h-full">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3
                    class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate"
                >
                    <FontAwesomeIcon :icon="faClock" class="text-main text-xs shrink-0" />
                    <span class="truncate">Distribusi Jam Sibuk</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    <template v-if="peakHours?.peak_hour">
                        Puncak: <strong class="text-main">{{ peakHours.peak_hour }}</strong> ({{ peakHours.peak_count || 0 }} trx · {{ formatIDR(peakHours.peak_sales || 0) }})
                    </template>
                    <template v-else>
                        Pola aktivitas transaksi per jam operasional
                    </template>
                </p>
            </div>
            <CardSourceLink :href="sourceLink" label="Laporan" />
        </div>

        <div
            v-if="!hasData"
            class="flex-1 min-h-[190px] sm:min-h-[220px] flex items-center justify-center rounded-md bg-slate-50 border border-slate-100 text-xs text-neutral-400"
        >
            Belum ada data transaksi per jam pada periode ini.
        </div>

        <div v-else class="relative flex-1 min-h-[190px] sm:min-h-[220px]">
            <canvas ref="chartCanvas" class="w-full h-full" />
        </div>
    </div>
</template>

<script setup>
import { computed, ref, onMounted, watch, onBeforeUnmount, nextTick } from 'vue'
import { Chart } from 'chart.js/auto'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faClock } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    peakHours: {
        type: Object,
        default: () => ({
            label: [],
            sales: [],
            counts: [],
            peak_hour: null,
            peak_sales: 0,
            peak_count: 0,
        }),
    },
    sourceLink: {
        type: String,
        default: null,
    },
})

const chartCanvas = ref(null)
let chartInstance = null

const hasData = computed(() => {
    const counts = props.peakHours?.counts || []
    return counts.some(c => Number(c) > 0)
})

const renderChart = () => {
    if (chartInstance) {
        chartInstance.destroy()
        chartInstance = null
    }

    if (!chartCanvas.value || !hasData.value) return

    const labels = props.peakHours?.label || []
    const sales = props.peakHours?.sales || []
    const counts = props.peakHours?.counts || []
    const peakHour = props.peakHours?.peak_hour

    const backgroundColors = labels.map(lbl =>
        lbl === peakHour ? '#004aad' : 'rgba(0, 74, 173, 0.25)'
    )

    chartInstance = new Chart(chartCanvas.value, {
        type: 'bar',
        data: {
            labels,
            datasets: [
                {
                    label: 'Omset',
                    data: sales,
                    backgroundColor: backgroundColors,
                    borderRadius: 4,
                    barPercentage: 0.75,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#1e293b',
                    titleColor: '#f8fafc',
                    bodyColor: '#f8fafc',
                    padding: 8,
                    cornerRadius: 6,
                    callbacks: {
                        label: context => {
                            const idx = context.dataIndex
                            const txCount = counts[idx] || 0
                            return ` ${formatIDR(context.parsed.y || 0)} (${txCount} trx)`
                        },
                    },
                },
            },
            scales: {
                y: {
                    beginAtZero: true,
                    grid: { color: 'rgba(226, 232, 240, 0.6)' },
                    ticks: {
                        font: { size: 10 },
                        color: '#64748b',
                        callback: value => {
                            if (value >= 1000000) return `${(value / 1000000).toFixed(0)}Jt`
                            if (value >= 1000) return `${(value / 1000).toFixed(0)}Rb`
                            return value
                        },
                    },
                    border: { display: false },
                },
                x: {
                    grid: { display: false },
                    ticks: {
                        font: { size: 9 },
                        color: '#64748b',
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 8,
                    },
                },
            },
        },
    })
}

onMounted(() => {
    renderChart()
})

watch(
    () => props.peakHours,
    async () => {
        await nextTick()
        renderChart()
    },
    { deep: true }
)

onBeforeUnmount(() => {
    if (chartInstance) {
        chartInstance.destroy()
    }
})
</script>
