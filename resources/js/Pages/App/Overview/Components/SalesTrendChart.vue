<template>
    <div class="flex flex-col gap-2 p-2.5 sm:p-3 bg-white rounded-lg border border-slate-200 h-full">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3
                    class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate"
                >
                    <FontAwesomeIcon :icon="faChartLine" class="text-main text-xs shrink-0" />
                    <span class="truncate">Tren Penjualan</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    Performa grafik net omset ({{ periodLabel || 'Periode Ini' }}) vs periode lalu
                </p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <div class="text-right hidden sm:block">
                    <span class="text-[10px] text-neutral-400 block">Total Periode</span>
                    <span class="text-xs font-bold text-neutral-800">
                        {{ formatIDR(totalPeriodSales) }}
                    </span>
                </div>
                <CardSourceLink :href="sourceLink" label="Laporan" />
            </div>
        </div>

        <div class="relative w-full h-[200px] sm:h-[235px]">
            <canvas ref="chartCanvas" class="w-full h-full" />
        </div>
    </div>
</template>

<script setup>
import { ref, onMounted, watch, onBeforeUnmount, computed } from 'vue'
import { Chart } from 'chart.js/auto'
import { formatIDR } from '@/Composable/currency-format'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faChartLine } from '@fortawesome/free-solid-svg-icons'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    trend: {
        type: Object,
        default: () => ({ label: [], value: [] }),
    },
    periodLabel: {
        type: String,
        default: '',
    },
    sourceLink: {
        type: String,
        default: null,
    },
})

const chartCanvas = ref(null)
let chartInstance = null

const totalPeriodSales = computed(() => {
    const currentSeries = props.trend?.value?.find(v => v.title === 'Periode Ini')
    if (!currentSeries?.data || !Array.isArray(currentSeries.data)) return 0
    return currentSeries.data.reduce((acc, val) => acc + Number(val || 0), 0)
})

const renderChart = () => {
    if (!chartCanvas.value) return

    if (chartInstance) {
        chartInstance.destroy()
        chartInstance = null
    }

    const labels = props.trend?.label || []
    const series = props.trend?.value || []

    const ctx = chartCanvas.value.getContext('2d')
    const gradient = ctx.createLinearGradient(0, 0, 0, 240)
    gradient.addColorStop(0, 'rgba(0, 74, 173, 0.22)')
    gradient.addColorStop(1, 'rgba(0, 74, 173, 0.0)')

    const datasets = []

    series.forEach((val, idx) => {
        const isCurrent = idx === 0 || val.title === 'Periode Ini'
        datasets.push({
            label: val.title,
            data: val.data || [],
            fill: isCurrent,
            borderColor: isCurrent ? '#004aad' : '#94a3b8',
            backgroundColor: isCurrent ? gradient : 'transparent',
            borderWidth: isCurrent ? 2 : 1.5,
            borderDash: isCurrent ? [] : [4, 4],
            tension: 0.35,
            pointRadius: labels.length > 24 ? 0 : 3,
            pointHoverRadius: 5,
            pointBackgroundColor: isCurrent ? '#004aad' : '#94a3b8',
            pointBorderColor: '#ffffff',
            pointBorderWidth: 1.5,
        })
    })

    chartInstance = new Chart(chartCanvas.value, {
        type: 'line',
        data: {
            labels,
            datasets,
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: {
                intersect: false,
                mode: 'index',
            },
            plugins: {
                legend: {
                    display: true,
                    position: 'top',
                    align: 'end',
                    labels: {
                        boxWidth: 8,
                        usePointStyle: true,
                        font: { size: 11, family: 'Inter, sans-serif' },
                        padding: 10,
                    },
                },
                tooltip: {
                    backgroundColor: '#1e293b',
                    titleColor: '#f8fafc',
                    bodyColor: '#f8fafc',
                    padding: 8,
                    cornerRadius: 6,
                    callbacks: {
                        label: context =>
                            ` ${context.dataset.label}: ${formatIDR(context.parsed.y || 0)}`,
                    },
                },
            },
            scales: {
                y: {
                    beginAtZero: true,
                    grid: {
                        color: 'rgba(226, 232, 240, 0.6)',
                    },
                    ticks: {
                        font: { size: 10 },
                        color: '#64748b',
                        callback: value => {
                            if (value >= 1000000000) return `Rp ${(value / 1000000000).toFixed(1)}M`
                            if (value >= 1000000) return `Rp ${(value / 1000000).toFixed(0)}Jt`
                            if (value >= 1000) return `Rp ${(value / 1000).toFixed(0)}Rb`
                            return `Rp ${value}`
                        },
                    },
                    border: {
                        display: false,
                    },
                },
                x: {
                    grid: {
                        display: false,
                    },
                    ticks: {
                        font: { size: 10 },
                        color: '#64748b',
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 12,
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
    () => props.trend,
    () => {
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
