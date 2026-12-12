<?php

declare(strict_types=1);

namespace App\DTOs\Inventory;

final readonly class StockShortage
{
    public function __construct(
        public string $inventoryItemId,
        public string $name,
        public float $available,
        public float $requested,
        public ?string $uomName = null,
    ) {}

    public function formatSummary(): string
    {
        $unitSuffix = $this->uomName ? " {$this->uomName}" : '';
        $availableFormatted = self::formatQuantity($this->available);
        $requestedFormatted = self::formatQuantity($this->requested);

        return "{$this->name} (tersedia: {$availableFormatted}{$unitSuffix}, diminta: {$requestedFormatted}{$unitSuffix})";
    }

    public static function formatQuantity(float $qty): string
    {
        $formatted = number_format($qty, 4, ',', '.');
        $trimmed = rtrim($formatted, '0');
        $trimmed = rtrim($trimmed, ',');

        return $trimmed === '-0' ? '0' : $trimmed;
    }
}
