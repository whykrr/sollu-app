<?php

declare(strict_types=1);

namespace App\Observers\POS;

use App\Models\Sales\Transaction;
use App\Services\App\Reports\DashboardService;

class TransactionObserver
{
    public function saved(Transaction $transaction): void
    {
        $this->invalidate($transaction);
    }

    public function deleted(Transaction $transaction): void
    {
        $this->invalidate($transaction);
    }

    private function invalidate(Transaction $transaction): void
    {
        $businessId = $transaction->business_id
            ?: $transaction->outlet?->business_id;

        DashboardService::invalidateForBusiness($businessId ? (string) $businessId : null);
    }
}
