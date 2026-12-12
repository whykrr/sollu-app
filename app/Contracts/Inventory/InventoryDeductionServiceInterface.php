<?php

declare(strict_types=1);

namespace App\Contracts\Inventory;

use App\Models\Inventory\InventoryBalance;
use App\Models\Sales\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;

interface InventoryDeductionServiceInterface
{
    /**
     * Deduct inventory stock based on a completed transaction.
     *
     * @param  Collection<string, InventoryBalance>|null  $preloadedBalances
     */
    public function deductFromTransaction(
        Transaction $transaction,
        ?User $actor = null,
        ?Collection $preloadedBalances = null,
    ): void;

    /**
     * Restore inventory stock based on a voided/reversed transaction.
     *
     * @param  Collection<string, InventoryBalance>|null  $preloadedBalances
     */
    public function restoreFromTransaction(
        Transaction $transaction,
        ?User $actor = null,
        ?Collection $preloadedBalances = null,
    ): void;
}
