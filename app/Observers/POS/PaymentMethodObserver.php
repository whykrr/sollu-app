<?php

declare(strict_types=1);

namespace App\Observers\POS;

use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Services\Pos\PosNudgeQueueService;

class PaymentMethodObserver
{
    public function __construct(
        protected PosNudgeQueueService $nudgeQueue,
    ) {}

    public function saved(PaymentMethod $paymentMethod): void
    {
        $this->nudgeBusinessOutlets($paymentMethod);
    }

    public function deleted(PaymentMethod $paymentMethod): void
    {
        $this->nudgeBusinessOutlets($paymentMethod);
    }

    private function nudgeBusinessOutlets(PaymentMethod $paymentMethod): void
    {
        if (! $paymentMethod->business_id) {
            return;
        }

        $outletIds = Outlet::where('business_id', $paymentMethod->business_id)
            ->pluck('id')
            ->all();

        if (! empty($outletIds)) {
            $this->nudgeQueue->queueSignalsForOutlets($outletIds, 'payment_method');
        }
    }
}
