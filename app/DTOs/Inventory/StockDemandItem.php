<?php

declare(strict_types=1);

namespace App\DTOs\Inventory;

final readonly class StockDemandItem
{
    public function __construct(
        public string $inventoryItemId,
        public float $qty,
        public string $name = 'Item',
        public ?string $uomName = null,
        public bool $trackInventory = true,
    ) {}
}
