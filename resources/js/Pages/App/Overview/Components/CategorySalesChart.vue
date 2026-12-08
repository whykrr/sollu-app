<template>
    <div class="flex flex-col gap-2 p-2.5 sm:p-3 bg-white rounded-lg border border-slate-200 h-full">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <h3 class="text-xs sm:text-sm font-bold text-neutral-800 flex items-center gap-1.5 truncate">
                    <FontAwesomeIcon :icon="faLayerGroup" class="text-main text-xs shrink-0" />
                    <span class="truncate">Pendapatan per Kategori</span>
                </h3>
                <p class="text-[11px] text-neutral-500 truncate">
                    Top 5 kategori penyumbang omset produk
                </p>
            </div>
            <CardSourceLink :href="sourceLink" label="Laporan Produk" />
        </div>

        <div
            class="relative flex-1 min-h-[230px] sm:min-h-[220px] flex items-center justify-center"
        >
            <canvas ref="chartCanvas" class="w-full h-full max-h-[230px]" />
        </div>
    </div>
</template>

<script setup>
import { ref, onMounted, watch, onBeforeUnmount } from 'vue'
import { Chart } from 'chart.js/auto'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faLayerGroup } from '@fortawesome/free-solid-svg-icons'
import { formatIDR } from '@/Composable/currency-format'
import CardSourceLink from './CardSourceLink.vue'

const props = defineProps({
    categorySales: {
        type: Object,
        default: () => ({
            label: [],
            value: [],
        }),
    },
    sourceLink: {
        type: String,
        default: null,
    },
})

const chartCanvas = ref(null)
let chartInstance = null

const colors = ['#004AAD', '#5DE0E6', '#F59E0B', '#10B981', '#8B5CF6', '#EC4899']

const renderChart = () => {
    if (!chartCanvas.value) return

    if (chartInstance) {
        chartInstance.destroy()
        chartInstance = null
    }

    const labels = props.categorySales?.label || []
    const data = props.categorySales?.value || []

    const isMobile = typeof window !== 'undefined' && window.innerWidth < 640

    chartInstance = new Chart(chartCanvas.value, {
        type: 'doughnut',
        data: {
            labels,
            datasets: [
                {
                    data,
                    backgroundColor: colors.slice(0, Math.max(labels.length, 1)),
                    borderWidth: 2,
                    borderColor: '#ffffff',
                    hoverOffset: 6,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: isMobile ? 'bottom' : 'right',
                    labels: {
                        boxWidth: 8,
                        usePointStyle: true,
                        font: {
                            size: 11,
                            family: 'Inter, sans-serif',
                        },
                        padding: isMobile ? 6 : 10,
                    },
                },
                tooltip: {
                    backgroundColor: '#1e293b',
                    titleColor: '#f8fafc',
                    bodyColor: '#f8fafc',
                    padding: 8,
                    cornerRadius: 6,
                    callbacks: {
                        label: function (context) {
                            const value = context.parsed || 0
                            return ` ${context.label}: ${formatIDR(value)}`
                        },
                    },
                },
            },
            cutout: '68%',
        },
    })
}

onMounted(() => {
    renderChart()
    window.addEventListener('resize', handleResize)
})

let lastIsMobile = typeof window !== 'undefined' ? window.innerWidth < 640 : false
const handleResize = () => {
    const currentIsMobile = window.innerWidth < 640
    if (currentIsMobile !== lastIsMobile) {
        lastIsMobile = currentIsMobile
        renderChart()
    }
}

watch(
    () => props.categorySales,
    () => {
        renderChart()
    },
    { deep: true }
)

onBeforeUnmount(() => {
    window.removeEventListener('resize', handleResize)
    if (chartInstance) {
        chartInstance.destroy()
    }
})
</script>
