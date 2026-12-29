const EPSILON = 0.0001

export function useStockOpname() {
    const isBlindMasked = opname => {
        if (!opname) return false
        if (typeof opname.is_blind_masked === 'boolean') {
            return opname.is_blind_masked
        }
        return Boolean(opname.is_blind_count) && opname.status === 'in_progress'
    }

    const formatQty = value => {
        if (value === null || value === undefined || value === '') return '-'
        const num = Number(value)
        if (Number.isNaN(num)) return '-'
        return new Intl.NumberFormat('id-ID', {
            maximumFractionDigits: 4,
        }).format(num)
    }

    const formatDifference = (actualOrDiff, system = undefined) => {
        let diff
        if (system !== undefined) {
            if (actualOrDiff === null || actualOrDiff === undefined || actualOrDiff === '') {
                return '-'
            }
            diff = Number(actualOrDiff) - Number(system ?? 0)
        } else {
            if (actualOrDiff === null || actualOrDiff === undefined || actualOrDiff === '') {
                return '-'
            }
            diff = Number(actualOrDiff)
        }

        if (Number.isNaN(diff) || Math.abs(diff) <= EPSILON) {
            return '0'
        }

        const formatted = formatQty(Math.abs(diff))
        return diff > 0 ? `+${formatted}` : `-${formatted}`
    }

    const differenceColor = (actualOrDiff, system = undefined) => {
        let diff
        if (system !== undefined) {
            if (actualOrDiff === null || actualOrDiff === undefined || actualOrDiff === '') {
                return 'text-slate-400'
            }
            diff = Number(actualOrDiff) - Number(system ?? 0)
        } else {
            if (actualOrDiff === null || actualOrDiff === undefined || actualOrDiff === '') {
                return 'text-slate-400'
            }
            diff = Number(actualOrDiff)
        }

        if (Number.isNaN(diff) || Math.abs(diff) <= EPSILON) return 'text-slate-400'
        return diff > 0 ? 'text-emerald-600' : 'text-danger'
    }

    const calculateSummary = (items = [], { isBlind = false } = {}) => {
        const totalItems = items.length
        let counted = 0
        let matched = 0
        let diffCount = 0
        let surplus = 0
        let shortage = 0

        items.forEach(item => {
            const hasActual =
                item.actual_qty !== null &&
                item.actual_qty !== undefined &&
                item.actual_qty !== ''
            if (!hasActual) return
            counted++

            if (isBlind) return

            const diff =
                item.difference_qty !== undefined && item.difference_qty !== null
                    ? Number(item.difference_qty)
                    : Number(item.actual_qty) - Number(item.system_qty ?? 0)

            if (Math.abs(diff) <= EPSILON) {
                matched++
            } else {
                diffCount++
                if (diff > 0) surplus += diff
                else shortage += Math.abs(diff)
            }
        })

        return {
            totalItems,
            counted,
            uncounted: totalItems - counted,
            matched,
            diff: diffCount,
            surplus: Number(surplus.toFixed(4)),
            shortage: Number(shortage.toFixed(4)),
        }
    }

    const extractValidationMessage = (error, fallback = 'Terjadi kendala. Silakan coba lagi.') => {
        const data = error?.response?.data
        if (data?.errors && typeof data.errors === 'object') {
            const firstKey = Object.keys(data.errors)[0]
            if (firstKey && Array.isArray(data.errors[firstKey]) && data.errors[firstKey][0]) {
                return data.errors[firstKey][0]
            }
        }
        return data?.message || fallback
    }

    return {
        isBlindMasked,
        formatQty,
        formatDifference,
        differenceColor,
        calculateSummary,
        extractValidationMessage,
    }
}
