<?php

declare(strict_types=1);

namespace App\DTOs\Transaction;

readonly class CreateTransactionItemDTO
{
    public float $subtotal;

    public function __construct(
        public string $productId,
        public float $qty,
        public float $price,
        public ?string $productItemId = null,
        public ?string $inventoryItemId = null,
        public float $discountAmount = 0.0,
        public ?string $notes = null,
        public ?string $productName = null,
        public ?string $sku = null,
        public ?string $uomName = null,
        ?float $subtotal = null,
        public ?float $unitCogs = null,
        public ?string $promoName = null,
        public ?array $metadata = null,
    ) {
        $this->subtotal = $subtotal !== null
            ? (float) $subtotal
            : max(0.0, round(($this->qty * $this->price) - $this->discountAmount, 4));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            productId: (string) ($data['product_id'] ?? $data['productId'] ?? ''),
            qty: (float) ($data['qty'] ?? 1.0),
            price: (float) ($data['price'] ?? 0.0),
            productItemId: $data['product_item_id'] ?? $data['productItemId'] ?? null,
            inventoryItemId: $data['inventory_item_id'] ?? $data['inventoryItemId'] ?? null,
            discountAmount: (float) ($data['discount_amount'] ?? $data['discountAmount'] ?? 0.0),
            notes: $data['notes'] ?? null,
            productName: $data['product_name'] ?? $data['productName'] ?? null,
            sku: $data['sku'] ?? null,
            uomName: $data['uom_name'] ?? $data['uomName'] ?? null,
            subtotal: isset($data['subtotal']) ? (float) $data['subtotal'] : null,
            unitCogs: isset($data['unit_cogs']) ? (float) $data['unit_cogs'] : (isset($data['unitCogs']) ? (float) $data['unitCogs'] : null),
            promoName: $data['promo_name'] ?? $data['promoName'] ?? null,
            metadata: $data['metadata'] ?? $data['modifiers'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'product_id' => $this->productId,
            'qty' => $this->qty,
            'price' => $this->price,
            'product_item_id' => $this->productItemId,
            'inventory_item_id' => $this->inventoryItemId,
            'discount_amount' => $this->discountAmount,
            'notes' => $this->notes,
            'product_name' => $this->productName,
            'sku' => $this->sku,
            'uom_name' => $this->uomName,
            'subtotal' => $this->subtotal,
            'unit_cogs' => $this->unitCogs,
            'promo_name' => $this->promoName,
            'metadata' => $this->metadata,
        ];
    }
}
