<template>
    <div v-if="purchase" class="space-y-3">
        <!-- Stepper Progress & Alert Banner -->
        <DocumentProgressStepper
            :steps="[
                { key: 'draft', label: 'Draf' },
                { key: 'ordered', label: 'Dipesan' },
                { key: 'received', label: 'Diterima' },
            ]"
            :current-step="
                purchase.status === 'received' || purchase.status === 'partial_received'
                    ? 'received'
                    : purchase.status === 'ordered'
                      ? 'ordered'
                      : 'draft'
            "
            :is-voided="purchase.status === 'cancelled' || Boolean(purchase.voided_at)"
            :void-info="{
                voided_at: purchase.voided_at,
                voided_by: purchase.voidedBy || purchase.voided_by,
                void_reason: purchase.void_reason,
            }"
        />

        <!-- Informasi Header Dokumen & Status -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
            <div class="bg-slate-50 border border-slate-200 p-3 rounded-lg space-y-2">
                <div>
                    <div class="text-[11px] font-medium text-slate-400">Nomor Dokumen PO</div>
                    <div class="font-bold text-sm text-slate-800">{{ purchase.po_number }}</div>
                    <div v-if="purchase.reference_number" class="text-[11px] text-slate-500">
                        No. Referensi:
                        <span class="font-medium text-slate-700">{{
                            purchase.reference_number
                        }}</span>
                    </div>
                </div>
                <div>
                    <div class="text-[11px] font-medium text-slate-400">Status Pembelian</div>
                    <div class="mt-0.5">
                        <span
                            class="badge"
                            :class="
                                $enums.PurchaseOrderStatus._meta[purchase.status]?.color ||
                                'badge-gray'
                            "
                        >
                            {{
                                $enums.PurchaseOrderStatus._meta[purchase.status]?.label ||
                                purchase.status
                            }}
                        </span>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-2 text-xs pt-1 border-t border-slate-200/60">
                    <div>
                        <div class="text-[11px] font-medium text-slate-400">Tanggal Pesan</div>
                        <div class="font-medium text-slate-700">
                            {{ formatDateID(purchase.order_date || purchase.created_at) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-[11px] font-medium text-slate-400">Dibuat Oleh</div>
                        <div class="font-medium text-slate-700">
                            {{ purchase.creator?.name || '-' }}
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-slate-50 border border-slate-200 p-3 rounded-lg space-y-2">
                <div>
                    <div class="text-[11px] font-medium text-slate-400">Pemasok (Supplier)</div>
                    <div class="font-bold text-xs text-slate-800">
                        {{ purchase.supplier?.name || '-' }}
                    </div>
                    <div v-if="purchase.supplier?.phone" class="text-[11px] text-slate-500">
                        Telp: {{ purchase.supplier?.phone }}
                    </div>
                    <div v-if="purchase.supplier?.email" class="text-[11px] text-slate-500">
                        Email: {{ purchase.supplier?.email }}
                    </div>
                </div>
                <div class="border-t border-slate-200/60 pt-1.5">
                    <div class="text-[11px] font-medium text-slate-400">Outlet Tujuan</div>
                    <div class="font-bold text-xs text-slate-800">
                        {{ purchase.outlet?.name || '-' }}
                    </div>
                </div>
            </div>
        </div>

        <!-- Catatan Pembelian Jika Ada -->
        <div
            v-if="purchase.notes"
            class="bg-amber-50/60 p-2.5 rounded-lg border border-amber-200/60 text-xs"
        >
            <span class="font-bold text-amber-900 mr-1">Catatan:</span>
            <span class="text-amber-800">{{ purchase.notes }}</span>
        </div>

        <!-- Navigasi Tab / Segmented (Rincian Barang, Surat Jalan Penerimaan, Riwayat Retur) -->
        <div class="border-b border-slate-200 flex items-center gap-4 text-xs font-semibold">
            <button
                type="button"
                class="pb-2 relative cursor-pointer transition-colors"
                :class="
                    activeTab === 'items'
                        ? 'text-main font-bold border-b-2 border-main'
                        : 'text-slate-500 hover:text-slate-800'
                "
                @click="activeTab = 'items'"
            >
                Daftar Barang ({{ purchase.items?.length || 0 }})
            </button>
            <button
                type="button"
                class="pb-2 relative cursor-pointer transition-colors"
                :class="
                    activeTab === 'receipts'
                        ? 'text-main font-bold border-b-2 border-main'
                        : 'text-slate-500 hover:text-slate-800'
                "
                @click="activeTab = 'receipts'"
            >
                Surat Jalan Penerimaan ({{ purchase.goods_receipts?.length || 0 }})
            </button>
            <button
                type="button"
                class="pb-2 relative cursor-pointer transition-colors"
                :class="
                    activeTab === 'returns'
                        ? 'text-main font-bold border-b-2 border-main'
                        : 'text-slate-500 hover:text-slate-800'
                "
                @click="activeTab = 'returns'"
            >
                Riwayat Retur ({{ purchase.purchase_returns?.length || 0 }})
            </button>
        </div>

        <!-- TAB 1: RINCIAN BARANG -->
        <div v-if="activeTab === 'items'" class="space-y-2">
            <div
                class="border border-slate-200 rounded-lg overflow-x-auto max-h-96 overflow-y-auto floating-scroll"
            >
                <table class="w-full text-xs text-left min-w-[780px] border-collapse">
                    <thead
                        class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap sticky top-0 z-10"
                    >
                        <tr>
                            <th class="px-2.5 py-2 w-10 text-center">#</th>
                            <th class="px-2.5 py-2 min-w-[210px]">Barang</th>
                            <th class="px-2.5 py-2 min-w-[85px] text-center">Satuan</th>
                            <th class="px-2.5 py-2 min-w-[80px] text-right">Pesan</th>
                            <th class="px-2.5 py-2 min-w-[85px] text-right">Diterima</th>
                            <th class="px-2.5 py-2 min-w-[75px] text-right">Sisa</th>
                            <th class="px-2.5 py-2 min-w-[115px] text-right">Harga Satuan</th>
                            <th class="px-2.5 py-2 min-w-[100px] text-right">Diskon</th>
                            <th class="px-2.5 py-2 min-w-[100px] text-right">Pajak</th>
                            <th class="px-2.5 py-2 min-w-[120px] text-right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr
                            v-for="(item, index) in purchase.items"
                            :key="item.id || index"
                            class="align-top whitespace-nowrap hover:bg-slate-50/60"
                        >
                            <td class="px-2.5 py-2 text-center font-semibold text-slate-400">
                                {{ index + 1 }}
                            </td>
                            <td class="px-2.5 py-2">
                                <div
                                    class="font-semibold text-slate-800 max-w-[220px] truncate"
                                    :title="item.inventory_item?.name || '-'"
                                >
                                    {{ item.inventory_item?.name || '-' }}
                                </div>
                                <div class="text-[11px] text-slate-400">
                                    SKU: {{ item.inventory_item?.sku || '-' }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 text-center text-slate-600">
                                {{ item.uom?.name || '-' }}
                            </td>
                            <td class="px-2.5 py-2 text-right font-medium text-slate-700">
                                {{ formatQuantity(item.qty_ordered) }}
                            </td>
                            <td class="px-2.5 py-2 text-right font-medium text-emerald-700">
                                {{ formatQuantity(item.qty_received) }}
                            </td>
                            <td class="px-2.5 py-2 text-right font-medium">
                                <span
                                    :class="
                                        Number(item.qty_ordered) > Number(item.qty_received)
                                            ? 'text-amber-600 font-semibold'
                                            : 'text-slate-400'
                                    "
                                >
                                    {{
                                        formatQuantity(
                                            Math.max(
                                                0,
                                                Number(item.qty_ordered) - Number(item.qty_received)
                                            )
                                        )
                                    }}
                                </span>
                            </td>
                            <td class="px-2.5 py-2 text-right text-slate-700">
                                {{ formatCurrency(item.purchase_price) }}
                            </td>
                            <td class="px-2.5 py-2 text-right text-emerald-600">
                                {{
                                    Number(item.discount_amount) > 0
                                        ? '-' + formatCurrency(item.discount_amount)
                                        : '-'
                                }}
                            </td>
                            <td class="px-2.5 py-2 text-right text-slate-600">
                                {{
                                    Number(item.tax_amount) > 0
                                        ? '+' + formatCurrency(item.tax_amount)
                                        : '-'
                                }}
                            </td>
                            <td class="px-2.5 py-2 text-right font-bold text-slate-800">
                                {{ formatCurrency(item.subtotal) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Total Keseluruhan (di luar container table) -->
            <div
                class="p-3 bg-slate-50 border border-slate-200 rounded-lg flex items-center justify-between"
            >
                <span class="font-bold text-xs text-slate-700">Total Pembelian</span>
                <span class="font-bold text-sm text-main">
                    {{ formatCurrency(purchase.total_amount) }}
                </span>
            </div>
        </div>

        <!-- TAB 2: SURAT JALAN PENERIMAAN (GOODS RECEIPTS) -->
        <div v-else-if="activeTab === 'receipts'" class="space-y-2">
            <div
                v-if="!purchase.goods_receipts || purchase.goods_receipts.length === 0"
                class="text-center py-8 text-xs text-slate-500 border border-dashed border-slate-200 rounded-lg bg-slate-50/50"
            >
                Belum ada surat jalan penerimaan barang yang dicatat.
            </div>

            <div v-else class="space-y-2 max-h-80 overflow-y-auto pr-1">
                <div
                    v-for="receipt in purchase.goods_receipts"
                    :key="receipt.id"
                    class="p-3 border border-slate-200 rounded-lg bg-white space-y-2"
                >
                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-bold text-xs text-slate-800">
                                {{ receipt.receipt_number }}
                                <span
                                    v-if="receipt.delivery_order_number"
                                    class="text-slate-500 font-normal ml-1"
                                >
                                    (SJ: {{ receipt.delivery_order_number }})
                                </span>
                            </div>
                            <div
                                class="text-[11px] text-slate-400 flex flex-wrap items-center gap-1.5 mt-0.5"
                            >
                                <span>Tgl Terima: {{ formatDateID(receipt.received_at) }}</span>
                                <span>•</span>
                                <span>Penerima: {{ receipt.receiver?.name || '-' }}</span>
                                <template
                                    v-if="
                                        receipt.status === 'completed' ||
                                        receipt.status === $enums.GoodsReceiptStatus?.Completed
                                    "
                                >
                                    <span>•</span>
                                    <span
                                        v-if="receipt.is_returnable"
                                        class="badge badge-info text-[10px] !py-0 !px-1.5"
                                        :title="
                                            'Batas akhir retur: ' +
                                            (receipt.return_deadline
                                                ? formatDateID(receipt.return_deadline)
                                                : '-')
                                        "
                                    >
                                        Masa Retur: {{ receipt.remaining_return_days }} hari lagi
                                    </span>
                                    <span
                                        v-else
                                        class="badge badge-gray text-[10px] !py-0 !px-1.5"
                                        title="Batas waktu retur untuk surat jalan ini telah berakhir"
                                    >
                                        Masa Retur Berakhir
                                    </span>
                                </template>
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5">
                            <span
                                class="badge"
                                :class="
                                    $enums.GoodsReceiptStatus._meta[receipt.status]?.color ||
                                    'badge-gray'
                                "
                            >
                                {{
                                    $enums.GoodsReceiptStatus._meta[receipt.status]?.label ||
                                    receipt.status
                                }}
                            </span>

                            <!-- Unduh PDF Surat Jalan -->
                            <a
                                :href="route('inventory.purchases.receipts.pdf', receipt.id)"
                                target="_blank"
                                class="btn btn-flat btn-sm text-slate-600 hover:text-red-600 h-7 w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                title="Unduh Berkas Surat Jalan (PDF)"
                            >
                                <FontAwesomeIcon :icon="faFilePdf" />
                            </a>

                            <!-- Tombol Retur Barang dari Surat Jalan ini (Icon Only) -->
                            <button
                                v-if="
                                    receipt.status === $enums.GoodsReceiptStatus.Completed &&
                                    receipt.is_returnable &&
                                    purchase.status !== $enums.PurchaseOrderStatus.Cancelled
                                "
                                v-can="$enums.PermissionEnum?.PURCHASE_RETURN"
                                type="button"
                                class="btn btn-flat btn-sm text-danger hover:text-red-700 h-7 w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                title="Retur barang dari surat jalan ini ke pemasok"
                                @click="$emit('open-return', purchase, receipt)"
                            >
                                <FontAwesomeIcon :icon="faReply" />
                            </button>

                            <!-- Tombol Void Surat Jalan (Hanya jika belum batal dan PO belum dibatalkan) -->
                            <button
                                v-if="
                                    receipt.status === $enums.GoodsReceiptStatus.Completed &&
                                    purchase.status !== $enums.PurchaseOrderStatus.Cancelled
                                "
                                v-can="$enums.PermissionEnum?.PURCHASE_DELETE"
                                type="button"
                                class="btn btn-flat btn-sm text-danger h-7 w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                title="Batalkan (Void) Surat Jalan ini"
                                @click="confirmVoidReceipt(receipt)"
                            >
                                <FontAwesomeIcon :icon="faTrashCan" />
                            </button>
                        </div>
                    </div>

                    <!-- Rincian Item yang Diterima pada SJ ini -->
                    <div class="border border-slate-200 rounded-lg overflow-x-auto floating-scroll">
                        <table class="w-full text-xs text-left min-w-[520px] border-collapse">
                            <thead
                                class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                            >
                                <tr>
                                    <th class="px-2.5 py-1.5 min-w-[210px]">Barang</th>
                                    <th class="px-2.5 py-1.5 min-w-[120px] text-right">
                                        Qty Diterima
                                    </th>
                                    <th class="px-2.5 py-1.5 min-w-[140px] text-right">
                                        Masuk Inventori
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 bg-white">
                                <tr
                                    v-for="rItem in receipt.items"
                                    :key="rItem.id"
                                    class="align-top whitespace-nowrap hover:bg-slate-50/60"
                                >
                                    <td class="px-2.5 py-1.5">
                                        <div
                                            class="font-medium text-slate-800 max-w-[220px] truncate"
                                            :title="rItem.inventory_item?.name || 'Item'"
                                        >
                                            {{ rItem.inventory_item?.name || 'Item' }}
                                        </div>
                                    </td>
                                    <td
                                        class="px-2.5 py-1.5 text-right font-semibold text-emerald-700"
                                    >
                                        {{ formatQuantity(rItem.received_purchase_qty) }}
                                        {{
                                            rItem.uom?.name ||
                                            rItem.inventory_item?.uom?.name ||
                                            '-'
                                        }}
                                    </td>
                                    <td class="px-2.5 py-1.5 text-right text-slate-600">
                                        {{ formatQuantity(rItem.received_inventory_qty) }}
                                        {{ rItem.inventory_item?.uom?.name || '-' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 3: RIWAYAT RETUR (PURCHASE RETURNS) -->
        <div v-else-if="activeTab === 'returns'" class="space-y-2">
            <div
                v-if="!purchase.purchase_returns || purchase.purchase_returns.length === 0"
                class="text-center py-8 text-xs text-slate-500 border border-dashed border-slate-200 rounded-lg bg-slate-50/50"
            >
                Belum ada pengembalian (retur) barang ke pemasok.
            </div>

            <div v-else class="space-y-2 max-h-80 overflow-y-auto pr-1">
                <div
                    v-for="ret in purchase.purchase_returns"
                    :key="ret.id"
                    class="p-3 border border-red-100 rounded-lg bg-red-50/20 space-y-2"
                >
                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-bold text-xs text-slate-800">
                                {{ ret.return_number }}
                            </div>
                            <div class="text-[11px] text-slate-400">
                                Tgl: {{ formatDateID(ret.return_date) }} | Alasan: {{ ret.reason }}
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5">
                            <span
                                class="badge"
                                :class="
                                    $enums.PurchaseReturnStatus._meta[ret.status]?.color ||
                                    'badge-gray'
                                "
                            >
                                {{
                                    $enums.PurchaseReturnStatus._meta[ret.status]?.label ||
                                    ret.status
                                }}
                            </span>

                            <!-- Unduh PDF Retur -->
                            <a
                                :href="route('inventory.purchases.returns.pdf', ret.id)"
                                target="_blank"
                                class="btn btn-flat btn-sm text-slate-600 hover:text-red-600 h-7 w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                title="Unduh Berkas Retur (PDF)"
                            >
                                <FontAwesomeIcon :icon="faFilePdf" />
                            </a>

                            <!-- Tombol Void Retur -->
                            <button
                                v-if="
                                    ret.status === $enums.PurchaseReturnStatus.Completed &&
                                    purchase.status !== $enums.PurchaseOrderStatus.Cancelled
                                "
                                v-can="$enums.PermissionEnum?.PURCHASE_DELETE"
                                type="button"
                                class="btn btn-flat btn-sm text-danger h-7 w-7 !p-0 inline-flex items-center justify-center cursor-pointer"
                                title="Batalkan (Void) Retur ini"
                                @click="confirmVoidReturn(ret)"
                            >
                                <FontAwesomeIcon :icon="faTrashCan" />
                            </button>
                        </div>
                    </div>

                    <!-- Item yang Diretur -->
                    <div class="border border-slate-200 rounded-lg overflow-x-auto floating-scroll">
                        <table class="w-full text-xs text-left min-w-[520px] border-collapse">
                            <thead
                                class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap"
                            >
                                <tr>
                                    <th class="px-2.5 py-1.5 min-w-[210px]">Barang</th>
                                    <th class="px-2.5 py-1.5 min-w-[130px] text-right">
                                        Qty Retur
                                    </th>
                                    <th class="px-2.5 py-1.5 min-w-[130px] text-right">
                                        Subtotal Retur
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 bg-white">
                                <tr
                                    v-for="retItem in ret.items"
                                    :key="retItem.id"
                                    class="align-top whitespace-nowrap hover:bg-slate-50/60"
                                >
                                    <td class="px-2.5 py-1.5">
                                        <div
                                            class="font-medium text-slate-800 max-w-[220px] truncate"
                                            :title="retItem.inventory_item?.name || 'Item'"
                                        >
                                            {{ retItem.inventory_item?.name || 'Item' }}
                                        </div>
                                    </td>
                                    <td class="px-2.5 py-1.5 text-right font-semibold text-danger">
                                        -{{ formatQuantity(retItem.return_purchase_qty) }}
                                        {{
                                            retItem.uom?.name ||
                                            retItem.inventory_item?.uom?.name ||
                                            '-'
                                        }}
                                    </td>
                                    <td
                                        class="px-2.5 py-1.5 text-right font-semibold text-slate-800"
                                    >
                                        {{ formatCurrency(retItem.subtotal) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <Teleport v-if="isMounted" to="#popUpFooter">
        <!-- Left: Destructive actions with mr-auto -->
        <button
            v-if="purchase && purchase.status === 'draft'"
            type="button"
            class="btn btn-flat text-danger mr-auto cursor-pointer"
            title="Hapus draf pesanan pembelian ini"
            aria-label="Hapus Draf"
            @click="confirmDeletePurchase"
        >
            <FontAwesomeIcon :icon="faTrashCan" /> Hapus Draf
        </button>
        <button
            v-else-if="purchase && purchase.status === 'ordered'"
            type="button"
            class="btn btn-flat text-danger mr-auto cursor-pointer"
            title="Batalkan pesanan pembelian ini"
            aria-label="Batalkan Pesanan"
            @click="confirmCancelPurchase"
        >
            <FontAwesomeIcon :icon="faBan" /> Batalkan Pesanan
        </button>
        <button
            v-else-if="canVoidPurchase"
            v-can="$enums.PermissionEnum?.PURCHASE_DELETE"
            type="button"
            class="btn btn-flat text-danger mr-auto cursor-pointer inline-flex items-center gap-1"
            title="Batalkan (Void) seluruh pembelian ini"
            aria-label="Void Pembelian"
            @click="confirmVoidPurchase"
        >
            <FontAwesomeIcon :icon="faBan" />
            <span>Void</span>
        </button>

        <!-- Right: Neutral and positive actions -->
        <button
            type="button"
            class="btn btn-flat cursor-pointer"
            title="Tutup rincian dokumen"
            aria-label="Tutup"
            @click="close"
        >
            Tutup
        </button>

        <a
            v-if="purchase"
            :href="route('inventory.purchases.pdf', purchase.id)"
            target="_blank"
            class="btn btn-outline-secondary inline-flex items-center gap-1 cursor-pointer"
            title="Cetak berkas PDF PO"
            aria-label="Cetak Dokumen PO"
        >
            <FontAwesomeIcon :icon="faFilePdf" class="text-danger" />
            <span>Cetak PO</span>
        </a>

        <!-- Draft actions -->
        <template v-if="purchase && purchase.status === 'draft'">
            <button
                type="button"
                class="btn btn-outline-secondary cursor-pointer inline-flex items-center gap-1"
                title="Edit draf pesanan pembelian ini"
                aria-label="Edit Draf"
                @click="$emit('edit-purchase', purchase)"
            >
                <FontAwesomeIcon :icon="faPencil" />
                <span>Edit Draf</span>
            </button>
            <button
                type="button"
                class="btn btn-main cursor-pointer inline-flex items-center gap-1"
                title="Proses draf menjadi pesanan aktif"
                aria-label="Proses Pesanan"
                @click="confirmOrderPurchase"
            >
                <FontAwesomeIcon :icon="faCheck" />
                <span>Proses Pesanan</span>
            </button>
        </template>

        <!-- Ordered or Partial actions -->
        <button
            v-if="canReceive"
            type="button"
            class="btn btn-main inline-flex items-center gap-1 cursor-pointer"
            title="Terima barang masuk dari pemasok"
            aria-label="Terima Barang"
            @click="$emit('open-receive', purchase)"
        >
            <FontAwesomeIcon :icon="faBoxOpen" />
            <span>Terima Barang</span>
        </button>
    </Teleport>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { router } from '@inertiajs/vue3'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faFilePdf,
    faBoxOpen,
    faReply,
    faTrashCan,
    faBan,
    faPencil,
    faCheck,
} from '@fortawesome/free-solid-svg-icons'
import DocumentProgressStepper from '@/Components/UI/DocumentProgressStepper.vue'
import ReasonPromptModal from '@/Components/Modals/ReasonPromptModal.vue'
import { formatDateID } from '@/Composable/date'
import { usePopUpStore } from '@/store/popup'
import { useModalStore } from '@/store/notification'
import { useEnum } from '@/Composable/useEnum'

const popUpStore = usePopUpStore()
const modalStore = useModalStore()
const { enums } = useEnum()

defineEmits(['open-receive', 'open-return', 'edit-purchase'])

const props = defineProps({
    purchase: {
        type: Object,
        default: null,
    },
})

const isMounted = ref(false)
const activeTab = ref('items')

onMounted(() => {
    isMounted.value = true
})

const canReceive = computed(() => {
    if (!props.purchase) return false
    const status = props.purchase.status
    return (
        status === enums.PurchaseOrderStatus?.Ordered ||
        status === enums.PurchaseOrderStatus?.PartialReceived
    )
})

const canVoidPurchase = computed(() => {
    if (!props.purchase) return false
    const status = props.purchase.status
    return (
        status === enums.PurchaseOrderStatus?.Received ||
        status === enums.PurchaseOrderStatus?.PartialReceived
    )
})

const formatCurrency = value => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(value || 0)
}

const formatQuantity = value => {
    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(Number(value || 0))
}

const confirmVoidReceipt = receipt => {
    modalStore.open({
        title: 'Batalkan Penerimaan Barang',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description: `Yakin ingin membatalkan penerimaan surat jalan ${receipt.delivery_order_number || receipt.receipt_number}? Stok barang yang telah masuk akan ditarik kembali dari inventori outlet.`,
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tuliskan alasan pembatalan penerimaan...',
            confirmText: 'Batalkan Penerimaan',
            confirmButtonClass: 'btn-danger',
            onConfirm: async reason => {
                router.post(
                    route('inventory.purchases.receipts.void', receipt.id),
                    { reason },
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => {
                            popUpStore.close()
                        },
                    }
                )
            },
        },
    })
}

const confirmVoidReturn = ret => {
    modalStore.open({
        title: 'Batalkan Retur Barang',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description: `Yakin ingin membatalkan retur ${ret.return_number}? Stok barang yang sebelumnya dikembalikan ke pemasok akan ditambahkan kembali ke inventori outlet.`,
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tuliskan alasan pembatalan retur...',
            confirmText: 'Batalkan Retur',
            confirmButtonClass: 'btn-danger',
            onConfirm: async reason => {
                router.post(
                    route('inventory.purchases.returns.void', ret.id),
                    { reason },
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => {
                            popUpStore.close()
                        },
                    }
                )
            },
        },
    })
}

const confirmVoidPurchase = () => {
    if (!props.purchase) return
    modalStore.open({
        title: 'Batalkan (Void) Seluruh Pembelian',
        component: ReasonPromptModal,
        showFooter: false,
        props: {
            description: `Yakin ingin membatalkan seluruh transaksi pembelian ${props.purchase.po_number}? Seluruh surat jalan penerimaan barang akan dibatalkan, stok ditarik kembali, dan transaksi akan dikunci permanen.`,
            label: 'Alasan Pembatalan (Void)',
            placeholder: 'Tuliskan alasan pembatalan pembelian...',
            confirmText: 'Batalkan Pembelian',
            confirmButtonClass: 'btn-danger',
            onConfirm: async reason => {
                router.post(
                    route('inventory.purchases.void', props.purchase.id),
                    { reason },
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => {
                            popUpStore.close()
                        },
                    }
                )
            },
        },
    })
}

const confirmDeletePurchase = () => {
    if (!props.purchase?.id) return
    modalStore.openModalDelete(route('inventory.purchases.destroy', props.purchase.id))
}

const confirmCancelPurchase = () => {
    if (!props.purchase?.id) return
    modalStore.confirm({
        title: 'Batalkan Pesanan',
        message: `Yakin ingin membatalkan PO ${props.purchase.po_number}? Pesanan yang dibatalkan tidak dapat diproses lagi.`,
        type: 'warning',
        confirmText: 'Ya, Batalkan',
        onConfirm: () => {
            router.post(
                route('inventory.purchases.cancel', props.purchase.id),
                {},
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => {
                        popUpStore.close()
                    },
                }
            )
        },
    })
}

const confirmOrderPurchase = () => {
    if (!props.purchase?.id) return
    modalStore.confirm({
        title: 'Proses Pesanan',
        message: `Yakin ingin memproses PO ${props.purchase.po_number} menjadi pesanan aktif?`,
        type: 'info',
        confirmText: 'Ya, Proses Pesanan',
        onConfirm: () => {
            router.post(
                route('inventory.purchases.order', props.purchase.id),
                {},
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => {
                        popUpStore.close()
                    },
                }
            )
        },
    })
}

const close = () => {
    popUpStore.close()
}
</script>
