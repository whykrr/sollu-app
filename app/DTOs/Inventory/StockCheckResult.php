<?php

declare(strict_types=1);

namespace App\DTOs\Inventory;

use App\Models\Inventory\InventoryBalance;
use Illuminate\Support\Collection;

final readonly class StockCheckResult
{
    /**
     * @param  Collection<string, InventoryBalance>  $balances
     * @param  array<int, StockShortage>  $shortages
     */
    public function __construct(
        public Collection $balances,
        public array $shortages = [],
    ) {}

    public function hasShortages(): bool
    {
        return $this->shortages !== [];
    }

    public function formatMessage(?string $prefix = null): string
    {
        $label = $prefix ?: 'Stok tidak mencukupi';
        $details = array_map(
            static fn (StockShortage $shortage): string => $shortage->formatSummary(),
            $this->shortages
        );

        return $label.': '.implode('; ', $details).'.';
    }
}
