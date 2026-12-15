<?php

declare(strict_types=1);

namespace App\DTOs\Inventory;

/**
 * Immutable running inventory valuation state used during chronological ledger replay.
 */
final readonly class LedgerState
{
    public function __construct(
        public float $stock,
        public float $averageCost,
        public float $lastCost,
        public float $totalValue,
    ) {}

    public static function zero(): self
    {
        return new self(0.0, 0.0, 0.0, 0.0);
    }

    /**
     * Resolve effective unit cost (average_cost with fallback to last_cost).
     */
    public function effectiveUnitCost(): float
    {
        return $this->averageCost > 0.0001 ? $this->averageCost : $this->lastCost;
    }

    /**
     * Reconstruct state immediately after an existing inventory_movements row.
     */
    public static function fromMovementRow(object $row): self
    {
        $stock = (float) ($row->stock_after ?? 0.0);
        $unitCost = (float) ($row->unit_cost ?? 0.0);
        $balanceValue = (float) ($row->balance_value_after ?? 0.0);

        $avgCost = $stock > 0.0001
            ? ($balanceValue > 0.0001 ? ($balanceValue / $stock) : max(0.0, $unitCost))
            : max(0.0, $unitCost);

        return new self(
            stock: $stock,
            averageCost: $avgCost,
            lastCost: max(0.0, $unitCost),
            totalValue: max(0.0, $balanceValue > 0.0001 ? $balanceValue : ($stock > 0.0001 ? $stock * $avgCost : 0.0)),
        );
    }
}
