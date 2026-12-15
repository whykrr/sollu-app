<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesChannelEnum;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\LandedCost;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseReturn;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockConsumption;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Inventory\StockOpname;
use App\Models\Inventory\StockTransfer;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MovementReferenceResolver
{
    /**
     * Resolve source document labels and deep-link URLs in O(1) batch queries per reference type.
     *
     * @param  iterable<int, object>  $movements
     * @return array<string, array{label: ?string, type_label: string, url: ?string}>
     */
    public function resolve(iterable $movements, string $businessId, ?User $user = null): array
    {
        $items = $movements instanceof Collection ? $movements : collect($movements);

        if ($items->isEmpty()) {
            return [];
        }

        $groupedIds = [];
        foreach ($items as $movement) {
            if (! empty($movement->reference_type) && ! empty($movement->reference_id)) {
                $groupedIds[(string) $movement->reference_type][] = (string) $movement->reference_id;
            }
        }

        if ($groupedIds === []) {
            return [];
        }

        $accessCache = $this->buildAccessCache($user);
        $recordsByType = [];

        foreach ($groupedIds as $type => $ids) {
            $uniqueIds = array_values(array_unique($ids));
            $recordsByType[$type] = $this->fetchRecordsByType($type, $uniqueIds, $businessId);
        }

        $resolved = [];
        foreach ($items as $movement) {
            $type = (string) ($movement->reference_type ?? '');
            $refId = (string) ($movement->reference_id ?? '');

            if ($type === '' || $refId === '') {
                continue;
            }

            $record = $recordsByType[$type][$refId] ?? null;
            $resolved[(string) $movement->id] = $this->formatReference($type, $record, $accessCache);
        }

        return $resolved;
    }

    /**
     * Precompute feature and permission checks once per resolution call.
     *
     * @return array<string, bool>
     */
    private function buildAccessCache(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $business = $user->business;
        $hasFeature = static fn (FeatureEnum $feature): bool => $business !== null && $business->hasFeature($feature);

        return [
            StockAdjustment::class => $hasFeature(FeatureEnum::STOCK_ADJUSTMENTS)
                && $user->can(PermissionEnum::INVENTORY_ADJUST_VIEW->value),
            StockOpname::class => $hasFeature(FeatureEnum::STOCK_OPNAME)
                && $user->can(PermissionEnum::INVENTORY_OPNAME_VIEW->value),
            StockTransfer::class => $hasFeature(FeatureEnum::STOCK_TRANSFERS)
                && $user->can(PermissionEnum::INVENTORY_TRANSFER_VIEW->value),
            StockConversion::class => $hasFeature(FeatureEnum::STOCK_CONVERSIONS)
                && $user->can(PermissionEnum::INVENTORY_CONVERSION_VIEW->value),
            StockOpeningBalance::class => $hasFeature(FeatureEnum::INVENTORY_MANAGEMENT)
                && $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value),
            StockConsumption::class => $hasFeature(FeatureEnum::INTERNAL_CONSUMPTION)
                && $user->can(PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value),
            LandedCost::class => $hasFeature(FeatureEnum::LANDED_COST)
                && $user->can(PermissionEnum::PURCHASE_LANDED_COST_VIEW->value),
            SalesReturn::class => $hasFeature(FeatureEnum::SALES_RETURN)
                && $user->can(PermissionEnum::SALES_RETURN_VIEW->value),
            'purchase' => $hasFeature(FeatureEnum::PURCHASE_ORDER)
                && $user->can(PermissionEnum::PURCHASE_VIEW->value),
            'sales_invoice' => $hasFeature(FeatureEnum::SALES_INVOICE)
                && $user->can(PermissionEnum::SALES_INVOICE_VIEW->value),
            'pos' => $hasFeature(FeatureEnum::POS)
                && $user->can(PermissionEnum::TRANSACTION_VIEW->value),
        ];
    }

    /**
     * Fetch minimal columns for a single reference type in one query.
     *
     * @param  array<int, string>  $ids
     * @return array<string, object>
     */
    private function fetchRecordsByType(string $type, array $ids, string $businessId): array
    {
        return match ($type) {
            StockAdjustment::class => DB::table('stock_adjustments')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'adjustment_number'])
                ->keyBy('id')
                ->all(),

            StockOpname::class => DB::table('stock_opnames')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'opname_number'])
                ->keyBy('id')
                ->all(),

            StockTransfer::class => DB::table('stock_transfers')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'transfer_number'])
                ->keyBy('id')
                ->all(),

            StockConversion::class => DB::table('stock_conversions')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'conversion_number'])
                ->keyBy('id')
                ->all(),

            StockOpeningBalance::class => DB::table('stock_opening_balances')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'document_number'])
                ->keyBy('id')
                ->all(),

            StockConsumption::class => DB::table('stock_consumptions')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'consumption_number'])
                ->keyBy('id')
                ->all(),

            LandedCost::class => DB::table('landed_costs')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'landed_cost_number'])
                ->keyBy('id')
                ->all(),

            SalesReturn::class => DB::table('sales_returns')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'return_number'])
                ->keyBy('id')
                ->all(),

            PurchaseOrder::class => DB::table('purchase_orders')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'po_number'])
                ->keyBy('id')
                ->all(),

            GoodsReceipt::class => DB::table('goods_receipts')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'purchase_order_id', 'receipt_number'])
                ->keyBy('id')
                ->all(),

            PurchaseReturn::class => DB::table('purchase_returns')
                ->where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->get(['id', 'purchase_order_id', 'return_number'])
                ->keyBy('id')
                ->all(),

            Transaction::class => DB::table('transactions')
                ->leftJoin('transaction_invoices', 'transactions.id', '=', 'transaction_invoices.transaction_id')
                ->where('transactions.business_id', $businessId)
                ->whereIn('transactions.id', $ids)
                ->get([
                    'transactions.id',
                    'transactions.transaction_number',
                    'transactions.channel',
                    'transaction_invoices.invoice_number',
                ])
                ->keyBy('id')
                ->all(),

            default => [],
        };
    }

    /**
     * Format a fetched record into a uniform source_document payload.
     *
     * @param  array<string, bool>  $accessCache
     * @return array{label: ?string, type_label: string, url: ?string}
     */
    private function formatReference(string $type, ?object $record, array $accessCache): array
    {
        return match ($type) {
            StockAdjustment::class => [
                'label' => $record?->adjustment_number,
                'type_label' => 'Penyesuaian Stok',
                'url' => $record && ($accessCache[StockAdjustment::class] ?? false)
                    ? route('inventory.adjustments.index', ['open' => $record->id], false)
                    : null,
            ],

            StockOpname::class => [
                'label' => $record?->opname_number,
                'type_label' => 'Stock Opname',
                'url' => $record && ($accessCache[StockOpname::class] ?? false)
                    ? route('inventory.opnames.index', ['open' => $record->id], false)
                    : null,
            ],

            StockTransfer::class => [
                'label' => $record?->transfer_number,
                'type_label' => 'Mutasi Stok',
                'url' => $record && ($accessCache[StockTransfer::class] ?? false)
                    ? route('inventory.transfers.index', ['open' => $record->id], false)
                    : null,
            ],

            StockConversion::class => [
                'label' => $record?->conversion_number,
                'type_label' => 'Konversi Stok',
                'url' => $record && ($accessCache[StockConversion::class] ?? false)
                    ? route('inventory.conversions.index', ['open' => $record->id], false)
                    : null,
            ],

            StockOpeningBalance::class => [
                'label' => $record?->document_number,
                'type_label' => 'Saldo Awal & Migrasi',
                'url' => $record && ($accessCache[StockOpeningBalance::class] ?? false)
                    ? route('inventory.opening-balances.index', ['open' => $record->id], false)
                    : null,
            ],

            StockConsumption::class => [
                'label' => $record?->consumption_number,
                'type_label' => 'Pemakaian Internal',
                'url' => $record && ($accessCache[StockConsumption::class] ?? false)
                    ? route('inventory.consumptions.index', ['open' => $record->id], false)
                    : null,
            ],

            LandedCost::class => [
                'label' => $record?->landed_cost_number,
                'type_label' => 'Biaya Tambahan Pembelian',
                'url' => $record && ($accessCache[LandedCost::class] ?? false)
                    ? route('inventory.landed-costs.index', ['open' => $record->id], false)
                    : null,
            ],

            SalesReturn::class => [
                'label' => $record?->return_number,
                'type_label' => 'Retur Penjualan',
                'url' => $record && ($accessCache[SalesReturn::class] ?? false)
                    ? route('transactions.sales-returns.index', ['open' => $record->id], false)
                    : null,
            ],

            PurchaseOrder::class => [
                'label' => $record?->po_number,
                'type_label' => 'Pembelian (PO)',
                'url' => $record && ($accessCache['purchase'] ?? false)
                    ? route('inventory.purchases.index', ['open' => $record->id], false)
                    : null,
            ],

            GoodsReceipt::class => [
                'label' => $record?->receipt_number,
                'type_label' => 'Penerimaan Barang',
                'url' => $record?->purchase_order_id && ($accessCache['purchase'] ?? false)
                    ? route('inventory.purchases.index', ['open' => $record->purchase_order_id], false)
                    : null,
            ],

            PurchaseReturn::class => [
                'label' => $record?->return_number,
                'type_label' => 'Retur Pembelian',
                'url' => $record?->purchase_order_id && ($accessCache['purchase'] ?? false)
                    ? route('inventory.purchases.index', ['open' => $record->purchase_order_id], false)
                    : null,
            ],

            Transaction::class => $this->formatTransactionReference($record, $accessCache),

            default => [
                'label' => null,
                'type_label' => class_basename($type),
                'url' => null,
            ],
        };
    }

    /**
     * Format a Transaction reference to either Faktur Penjualan or Penjualan Langsung.
     *
     * @param  array<string, bool>  $accessCache
     * @return array{label: ?string, type_label: string, url: ?string}
     */
    private function formatTransactionReference(?object $record, array $accessCache): array
    {
        if (! $record) {
            return [
                'label' => null,
                'type_label' => 'Transaksi Penjualan',
                'url' => null,
            ];
        }

        if ($record->channel === SalesChannelEnum::Wholesale->value) {
            return [
                'label' => $record->invoice_number ?: $record->transaction_number,
                'type_label' => 'Faktur Penjualan',
                'url' => ($accessCache['sales_invoice'] ?? false)
                    ? route('transactions.invoices.index', ['open' => $record->id], false)
                    : null,
            ];
        }

        return [
            'label' => $record->transaction_number,
            'type_label' => 'Penjualan Langsung',
            'url' => ($accessCache['pos'] ?? false)
                ? route('transactions.direct-sales.index', ['open' => $record->id], false)
                : null,
        ];
    }
}
