import { computed, unref } from 'vue'

/**
 * Validasi ketersediaan stok kumulatif lintas baris pada form inventaris.
 * Menggunakan available_stock (= current_stock - reserved_stock) secara konsisten.
 */
export function useInventoryStockValidation({
    rows,
    allowNegativeStock,
    getItemId = row => row?.inventory_item_id,
    getDemand = row => Math.max(0, Number(row?.qty || 0)),
    getCurrentStock = row => Number(row?.current_stock ?? row?.system_qty ?? 0),
    getReservedStock = row => Math.max(0, Number(row?.reserved_stock ?? 0)),
    getAvailableStock = row => {
        if (row?.available_stock !== undefined && row?.available_stock !== null) {
            return Number(row.available_stock)
        }
        return getCurrentStock(row) - getReservedStock(row)
    },
    getName = row => row?.name || 'Barang',
    getUom = row => row?.uom || row?.uom_name || 'Unit',
    enabled = () => true,
}) {
    const formatQty = val => {
        const num = Number(val || 0)
        if (!Number.isFinite(num)) return '0'
        return Number(num.toFixed(4)).toLocaleString('id-ID', { maximumFractionDigits: 4 })
    }

    const analysis = computed(() => {
        const isActive =
            typeof enabled === 'function' ? Boolean(enabled()) : Boolean(unref(enabled))
        const allowNegative = Boolean(unref(allowNegativeStock))
        const list = unref(rows) || []

        if (!isActive || allowNegative || list.length === 0) {
            return {
                rowErrors: {},
                shortageItems: [],
                hasShortage: false,
                summaryMessage: '',
            }
        }

        const totalsByItem = new Map()
        list.forEach((row, index) => {
            const itemId = getItemId(row)
            const demand = Number(getDemand(row) || 0)
            if (!itemId || demand <= 0) return

            const key = String(itemId)
            const current = totalsByItem.get(key) || {
                itemId: key,
                name: getName(row),
                uom: getUom(row),
                available: Number(getAvailableStock(row)),
                reserved: Math.max(0, Number(getReservedStock(row))),
                currentStock: Number(getCurrentStock(row)),
                totalDemand: 0,
                indices: [],
            }
            current.totalDemand += demand
            current.indices.push(index)
            totalsByItem.set(key, current)
        })

        const rowErrors = {}
        const shortageItems = []

        totalsByItem.forEach(entry => {
            if (entry.totalDemand > entry.available + 0.0001) {
                const reservedNote =
                    entry.reserved > 0
                        ? ` (terkunci ${formatQty(entry.reserved)} dari ${formatQty(entry.currentStock)})`
                        : ''
                const message =
                    entry.indices.length > 1
                        ? `Total diminta (${formatQty(entry.totalDemand)} ${entry.uom}) melebihi stok tersedia (${formatQty(entry.available)} ${entry.uom})${reservedNote}.`
                        : `Stok tidak cukup! Tersedia ${formatQty(entry.available)} ${entry.uom}${reservedNote}, diminta ${formatQty(entry.totalDemand)} ${entry.uom}.`

                entry.indices.forEach(idx => {
                    rowErrors[idx] = message
                })
                shortageItems.push({
                    ...entry,
                    shortage: Number((entry.totalDemand - entry.available).toFixed(4)),
                    message,
                })
            }
        })

        const summaryMessage =
            shortageItems.length > 0
                ? shortageItems
                      .map(
                          item =>
                              `${item.name}: tersedia ${formatQty(item.available)} ${item.uom}, diminta ${formatQty(item.totalDemand)} ${item.uom}`
                      )
                      .join(' • ')
                : ''

        return {
            rowErrors,
            shortageItems,
            hasShortage: shortageItems.length > 0,
            summaryMessage,
        }
    })

    const rowErrors = computed(() => analysis.value.rowErrors)
    const shortageItems = computed(() => analysis.value.shortageItems)
    const hasStockShortage = computed(() => analysis.value.hasShortage)
    const stockShortageSummary = computed(() => analysis.value.summaryMessage)
    const getRowError = index => analysis.value.rowErrors[index] || ''

    return {
        rowErrors,
        shortageItems,
        hasStockShortage,
        stockShortageSummary,
        getRowError,
        formatQty,
    }
}
