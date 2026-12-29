<?php

declare(strict_types=1);

namespace App\Services\App\Draft;

use App\Enums\DraftDocumentTypeEnum;
use Illuminate\Support\Str;

class DraftSummaryBuilder
{
    /**
     * Build a human-friendly title and lightweight summary metadata from raw form payload.
     * Guaranteed not to throw on empty, partial, or malformed payloads.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $clientMeta
     * @return array{title: string, summary_meta: array<string, mixed>}
     */
    public function build(
        DraftDocumentTypeEnum $type,
        array $payload,
        ?array $clientMeta = null,
        ?string $customTitle = null,
    ): array {
        $meta = is_array($clientMeta) ? $this->sanitizeMeta($clientMeta) : [];
        $items = $this->extractItems($payload);
        $itemCount = isset($meta['item_count']) && is_numeric($meta['item_count'])
            ? (int) $meta['item_count']
            : count($items);

        $computed = match ($type) {
            DraftDocumentTypeEnum::PurchaseOrder => $this->buildPurchaseOrder($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::PurchaseReturn => $this->buildPurchaseReturn($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::StockTransfer => $this->buildStockTransfer($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::StockAdjustment => $this->buildStockAdjustment($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::StockOpname => $this->buildStockOpname($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::StockConversion => $this->buildStockConversion($payload, $meta),
            DraftDocumentTypeEnum::StockConsumption => $this->buildStockConsumption($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::LandedCost => $this->buildLandedCost($payload, $meta),
            DraftDocumentTypeEnum::OpeningBalance => $this->buildOpeningBalance($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::SalesInvoice => $this->buildSalesInvoice($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::SalesReturn => $this->buildSalesReturn($payload, $meta, $itemCount),
            DraftDocumentTypeEnum::CashFlow => $this->buildCashFlow($payload, $meta),
            DraftDocumentTypeEnum::Product => $this->buildProduct($payload, $meta),
            DraftDocumentTypeEnum::Service => $this->buildService($payload, $meta),
            DraftDocumentTypeEnum::Promotion => $this->buildPromotion($payload, $meta),
        };

        $finalMeta = array_merge($meta, $computed['meta']);
        $trimmedCustom = $customTitle !== null ? trim($customTitle) : '';
        $title = $trimmedCustom !== '' ? $trimmedCustom : $computed['title'];

        return [
            'title' => Str::limit($title, 175, '...'),
            'summary_meta' => $finalMeta,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildPurchaseOrder(array $payload, array $meta, int $itemCount): array
    {
        $supplier = $this->cleanString($meta['supplier_name'] ?? $payload['supplier_name'] ?? null);
        $mode = $this->cleanString($payload['purchase_mode'] ?? $meta['mode'] ?? 'po');
        $prefix = $mode === 'direct' ? 'Pembelian Langsung' : 'PO';
        $total = $this->numeric($meta['estimated_total'] ?? $this->sumLineTotals($payload['items'] ?? [], 'qty', 'unit_cost'));

        $title = $supplier
            ? "{$prefix} - {$supplier}"
            : "{$prefix} - Draf ".$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} barang)";
        }

        return [
            'title' => $title,
            'meta' => [
                'mode' => $mode,
                'counterparty' => $supplier,
                'item_count' => $itemCount,
                'estimated_total' => $total,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildPurchaseReturn(array $payload, array $meta, int $itemCount): array
    {
        $poNumber = $this->cleanString($meta['po_number'] ?? $payload['po_number'] ?? null);
        $title = $poNumber
            ? "Retur PO {$poNumber}"
            : 'Retur Pembelian - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} barang)";
        }

        return [
            'title' => $title,
            'meta' => array_filter([
                'purchase_order_id' => $this->cleanString($meta['purchase_order_id'] ?? $payload['purchase_order_id'] ?? null),
                'goods_receipt_id' => $this->cleanString($meta['goods_receipt_id'] ?? $payload['goods_receipt_id'] ?? null),
                'po_number' => $poNumber,
                'counterparty' => $this->cleanString($meta['supplier_name'] ?? $payload['supplier_name'] ?? null),
                'item_count' => $itemCount,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildStockTransfer(array $payload, array $meta, int $itemCount): array
    {
        $destination = $this->cleanString($meta['to_outlet_name'] ?? $payload['to_outlet_name'] ?? null);
        $title = $destination
            ? "Transfer ke {$destination}"
            : 'Transfer Stok - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} barang)";
        }

        return [
            'title' => $title,
            'meta' => [
                'counterparty' => $destination,
                'to_outlet_id' => $this->cleanString($payload['to_outlet_id'] ?? null),
                'item_count' => $itemCount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildStockAdjustment(array $payload, array $meta, int $itemCount): array
    {
        $reason = $this->cleanString($meta['reason_label'] ?? $payload['reason'] ?? null);
        $title = $reason
            ? "Penyesuaian ({$reason})"
            : 'Penyesuaian Stok - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} barang)";
        }

        return [
            'title' => $title,
            'meta' => [
                'reason' => $this->cleanString($payload['reason'] ?? null),
                'item_count' => $itemCount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildStockOpname(array $payload, array $meta, int $itemCount): array
    {
        $isBlind = (bool) ($payload['is_blind_count'] ?? $meta['is_blind_count'] ?? false);
        $title = $isBlind
            ? 'Opname Cepat (Blind Count)'
            : 'Opname Cepat - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} barang)";
        }

        return [
            'title' => $title,
            'meta' => [
                'opname_mode' => 'quick',
                'is_blind_count' => $isBlind,
                'item_count' => $itemCount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildStockConversion(array $payload, array $meta): array
    {
        $mode = $this->cleanString($payload['mode'] ?? $meta['mode'] ?? null);
        $inputCount = is_array($payload['input_items'] ?? null) ? count($payload['input_items']) : 0;
        $outputCount = is_array($payload['output_items'] ?? null) ? count($payload['output_items']) : 0;
        $itemCount = $inputCount + $outputCount;
        if ($itemCount === 0 && is_array($payload['items'] ?? null)) {
            $itemCount = count($payload['items']);
        }

        $title = $mode
            ? "Konversi ({$mode})"
            : 'Konversi Stok - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} baris)";
        }

        return [
            'title' => $title,
            'meta' => [
                'mode' => $mode,
                'item_count' => $itemCount,
                'input_count' => $inputCount,
                'output_count' => $outputCount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildStockConsumption(array $payload, array $meta, int $itemCount): array
    {
        $category = $this->cleanString($meta['category_label'] ?? $payload['category'] ?? null);
        $title = $category
            ? "Pemakaian ({$category})"
            : 'Pemakaian Stok - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} barang)";
        }

        return [
            'title' => $title,
            'meta' => [
                'category' => $this->cleanString($payload['category'] ?? null),
                'item_count' => $itemCount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildLandedCost(array $payload, array $meta): array
    {
        $charges = is_array($payload['charges'] ?? null) ? $payload['charges'] : [];
        $receipts = is_array($payload['goods_receipt_ids'] ?? null) ? $payload['goods_receipt_ids'] : [];
        $total = $this->numeric($meta['estimated_total'] ?? $this->sumArrayField($charges, 'amount'));
        $ref = $this->cleanString($meta['receipt_label'] ?? $payload['reference_number'] ?? null);

        $title = $ref
            ? "Landed Cost - {$ref}"
            : 'Landed Cost - Draf '.$this->timestampLabel();

        if (count($charges) > 0) {
            $title .= ' ('.count($charges).' biaya)';
        }

        return [
            'title' => $title,
            'meta' => [
                'charge_count' => count($charges),
                'receipt_count' => count($receipts),
                'item_count' => count($charges),
                'estimated_total' => $total,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildOpeningBalance(array $payload, array $meta, int $itemCount): array
    {
        $mode = $this->cleanString($meta['mode_label'] ?? $payload['mode'] ?? null);
        $title = $mode
            ? "Saldo Awal ({$mode})"
            : 'Saldo Awal Stok - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} barang)";
        }

        return [
            'title' => $title,
            'meta' => [
                'mode' => $this->cleanString($payload['mode'] ?? null),
                'item_count' => $itemCount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildSalesInvoice(array $payload, array $meta, int $itemCount): array
    {
        $customer = $this->cleanString($meta['customer_name'] ?? $payload['customer_name'] ?? null);
        $total = $this->numeric($meta['estimated_total'] ?? $this->sumLineTotals($payload['items'] ?? [], 'qty', 'unit_price'));

        $title = $customer
            ? "Faktur - {$customer}"
            : 'Faktur Penjualan - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} item)";
        }

        return [
            'title' => $title,
            'meta' => [
                'counterparty' => $customer,
                'item_count' => $itemCount,
                'estimated_total' => $total,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildSalesReturn(array $payload, array $meta, int $itemCount): array
    {
        $invoiceRef = $this->cleanString($meta['transaction_code'] ?? $payload['transaction_code'] ?? null);
        $title = $invoiceRef
            ? "Retur {$invoiceRef}"
            : 'Retur Penjualan - Draf '.$this->timestampLabel();

        if ($itemCount > 0) {
            $title .= " ({$itemCount} item)";
        }

        return [
            'title' => $title,
            'meta' => [
                'transaction_id' => $this->cleanString($meta['transaction_id'] ?? $payload['transaction_id'] ?? null),
                'counterparty' => $invoiceRef,
                'item_count' => $itemCount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildCashFlow(array $payload, array $meta): array
    {
        $flowType = $this->cleanString($payload['type'] ?? null);
        $typeLabel = match ($flowType) {
            'in', 'cash_in' => 'Kas Masuk',
            'out', 'cash_out' => 'Kas Keluar',
            default => 'Kas',
        };
        $desc = $this->cleanString($payload['description'] ?? $meta['category_name'] ?? null);
        $amount = $this->numeric($payload['amount'] ?? $meta['estimated_total'] ?? null);

        $title = $desc
            ? "{$typeLabel} - ".Str::limit($desc, 60, '...')
            : "{$typeLabel} - Draf ".$this->timestampLabel();

        return [
            'title' => $title,
            'meta' => [
                'flow_type' => $flowType,
                'estimated_total' => $amount,
                'counterparty' => $this->cleanString($meta['category_name'] ?? null),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildProduct(array $payload, array $meta): array
    {
        $name = $this->cleanString($payload['name'] ?? null);
        $variants = is_array($payload['variant_combinations'] ?? null)
            ? count($payload['variant_combinations'])
            : (is_array($payload['items'] ?? null) ? count($payload['items']) : 0);

        $title = $name
            ? "Produk - {$name}"
            : 'Produk - Draf '.$this->timestampLabel();

        if ($variants > 0) {
            $title .= " ({$variants} varian)";
        }

        return [
            'title' => $title,
            'meta' => [
                'variant_count' => $variants,
                'item_count' => $variants,
                'estimated_total' => $this->numeric($payload['base_price'] ?? null),
                'has_stripped_files' => (bool) ($meta['has_stripped_files'] ?? false),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildService(array $payload, array $meta): array
    {
        $name = $this->cleanString($payload['name'] ?? null);
        $title = $name
            ? "Jasa - {$name}"
            : 'Jasa - Draf '.$this->timestampLabel();

        return [
            'title' => $title,
            'meta' => [
                'estimated_total' => $this->numeric($payload['base_price'] ?? $payload['price'] ?? null),
                'has_stripped_files' => (bool) ($meta['has_stripped_files'] ?? false),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return array{title: string, meta: array<string, mixed>}
     */
    private function buildPromotion(array $payload, array $meta): array
    {
        $name = $this->cleanString($payload['name'] ?? null);
        $title = $name
            ? "Promosi - {$name}"
            : 'Promosi - Draf '.$this->timestampLabel();

        return [
            'title' => $title,
            'meta' => [
                'discount_type' => $this->cleanString($payload['discount_type'] ?? null),
                'discount_value' => $this->numeric($payload['discount_value'] ?? null),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, mixed>
     */
    private function extractItems(array $payload): array
    {
        if (is_array($payload['items'] ?? null)) {
            return $payload['items'];
        }

        return [];
    }

    /**
     * @param  mixed  $items
     */
    private function sumLineTotals($items, string $qtyKey, string $priceKey): ?float
    {
        if (! is_array($items) || empty($items)) {
            return null;
        }

        $total = 0.0;
        $hasAny = false;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $qty = is_numeric($item[$qtyKey] ?? null) ? (float) $item[$qtyKey] : 0.0;
            $price = is_numeric($item[$priceKey] ?? null) ? (float) $item[$priceKey] : 0.0;
            if ($qty > 0 && $price > 0) {
                $total += $qty * $price;
                $hasAny = true;
            }
        }

        return $hasAny ? round($total, 2) : null;
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private function sumArrayField(array $items, string $field): ?float
    {
        if (empty($items)) {
            return null;
        }

        $total = 0.0;
        $hasAny = false;
        foreach ($items as $item) {
            if (is_array($item) && is_numeric($item[$field] ?? null)) {
                $total += (float) $item[$field];
                $hasAny = true;
            }
        }

        return $hasAny ? round($total, 2) : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function sanitizeMeta(array $meta): array
    {
        $clean = [];
        foreach ($meta as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $clean[$key] = is_string($value) ? Str::limit(trim($value), 160, '') : $value;
            }
        }

        return $clean;
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function numeric(mixed $value): ?float
    {
        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        return null;
    }

    private function timestampLabel(): string
    {
        return now()->format('d/m H:i');
    }
}
