<?php

declare(strict_types=1);

namespace App\Services\App\Subscription;

use App\Enums\SubscriptionInvoice\Status;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\Invoice;
use App\Models\Outlet;
use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

class BillingEngine
{
    /**
     * Calculate the full cycle price per outlet based on plan and billing cycle.
     */
    public function calculateCyclePrice(Subscription $subscription): float
    {
        $plan = $subscription->plan;
        if (! $plan) {
            return 0.0;
        }

        $price = (float) $plan->price_per_outlet;
        if ($subscription->billing_cycle === 'yearly') {
            $yearlyPrice = $price * 12;
            $discount = $yearlyPrice * (((float) $plan->yearly_discount_percent) / 100);

            return round($yearlyPrice - $discount, 2);
        }

        return round($price, 2);
    }

    /**
     * Calculate detailed prorated billing breakdown for adding one outlet.
     *
     * @return array{
     *     unit_price: float,
     *     total_cycle_days: int,
     *     remaining_days: int,
     *     prorated_amount: int,
     *     expired_at: ?string,
     *     is_eligible: bool,
     *     ineligible_reason: ?string,
     * }
     */
    public function calculateOutletProrationDetails(Subscription $subscription): array
    {
        $plan = $subscription->plan;
        $totalCycleDays = $subscription->billing_cycle === 'yearly' ? 365 : 30;
        $unitPrice = $this->calculateCyclePrice($subscription);

        if (! $plan || $subscription->status !== SubscriptionStatus::Active) {
            return [
                'unit_price' => $unitPrice,
                'total_cycle_days' => $totalCycleDays,
                'remaining_days' => 0,
                'prorated_amount' => 0,
                'expired_at' => $subscription->expired_at?->toIso8601String(),
                'is_eligible' => false,
                'ineligible_reason' => 'no_active_subscription',
            ];
        }

        if ($subscription->is_trial) {
            return [
                'unit_price' => $unitPrice,
                'total_cycle_days' => $totalCycleDays,
                'remaining_days' => 0,
                'prorated_amount' => 0,
                'expired_at' => $subscription->expired_at?->toIso8601String(),
                'is_eligible' => false,
                'ineligible_reason' => 'trial_not_allowed',
            ];
        }

        $now = Carbon::now();
        $expiredAt = $subscription->expired_at;

        if ($expiredAt === null) {
            return [
                'unit_price' => $unitPrice,
                'total_cycle_days' => $totalCycleDays,
                'remaining_days' => $totalCycleDays,
                'prorated_amount' => (int) round($unitPrice, 0),
                'expired_at' => null,
                'is_eligible' => true,
                'ineligible_reason' => null,
            ];
        }

        if ($expiredAt->lte($now)) {
            return [
                'unit_price' => $unitPrice,
                'total_cycle_days' => $totalCycleDays,
                'remaining_days' => 0,
                'prorated_amount' => 0,
                'expired_at' => $expiredAt->toIso8601String(),
                'is_eligible' => false,
                'ineligible_reason' => 'subscription_expired_or_grace',
            ];
        }

        $rawRemainingDays = (int) ceil($now->floatDiffInDays($expiredAt, false));
        $remainingDays = max(1, min($totalCycleDays, $rawRemainingDays));
        $proratedAmount = (int) round(($remainingDays / $totalCycleDays) * $unitPrice, 0);

        return [
            'unit_price' => $unitPrice,
            'total_cycle_days' => $totalCycleDays,
            'remaining_days' => $remainingDays,
            'prorated_amount' => $proratedAmount,
            'expired_at' => $expiredAt->toIso8601String(),
            'is_eligible' => true,
            'ineligible_reason' => null,
        ];
    }

    /**
     * Calculate prorated cost for adding an outlet.
     */
    public function calculateProratedCost(Subscription $subscription): float
    {
        $details = $this->calculateOutletProrationDetails($subscription);

        return (float) $details['prorated_amount'];
    }

    /**
     * Generate prorated invoice for a deferred outlet addition checkout (outlet not created yet).
     *
     * @param  array<string, mixed>  $outletPayload
     */
    public function generateOutletAdditionInvoice(
        Business $business,
        Subscription $subscription,
        array $outletPayload,
        ?string $creatorUserId = null
    ): Invoice {
        $proration = $this->calculateOutletProrationDetails($subscription);

        if (! $proration['is_eligible']) {
            throw new InvalidArgumentException('Langganan tidak memenuhi syarat untuk penambahan outlet prorate.');
        }

        $proratedCost = (float) $proration['prorated_amount'];

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'invoice_number' => 'INV-'.strtoupper(Str::random(8)),
            'status' => Status::Open,
            'subtotal' => $proratedCost,
            'tax_amount' => 0,
            'total_amount' => $proratedCost,
            'due_date' => Carbon::now()->addDays(3),
        ]);

        $invoice->items()->create([
            'item_type' => 'outlet_addition',
            'description' => 'Tagihan prorated untuk outlet baru: '.$outletPayload['name'],
            'quantity' => 1,
            'unit_price' => $proratedCost,
            'subtotal' => $proratedCost,
            'metadata' => [
                'outlet_payload' => [
                    'name' => $outletPayload['name'],
                    'address' => $outletPayload['address'] ?? null,
                    'phone' => $outletPayload['phone'] ?? null,
                    'email' => $outletPayload['email'] ?? null,
                    'timezone' => $outletPayload['timezone'] ?? 'Asia/Jakarta',
                    'currency_code' => $outletPayload['currency_code'] ?? 'IDR',
                    'created_by' => $creatorUserId,
                ],
                'outlet_name' => $outletPayload['name'],
                'subscription_id' => $subscription->id,
                'plan_name' => $subscription->plan?->name,
                'billing_cycle' => $subscription->billing_cycle,
                'unit_price' => $proration['unit_price'],
                'remaining_days' => $proration['remaining_days'],
                'total_cycle_days' => $proration['total_cycle_days'],
                'expired_at' => $proration['expired_at'],
            ],
        ]);

        return $invoice;
    }

    /**
     * Generate prorated invoice when a pre-existing outlet record is added (legacy compatibility).
     */
    public function generateOutletProratedInvoice(Business $business, Subscription $subscription, Outlet $outlet): ?Invoice
    {
        $proration = $this->calculateOutletProrationDetails($subscription);
        if (! $proration['is_eligible']) {
            return null;
        }

        $proratedCost = (float) $proration['prorated_amount'];

        if ($proratedCost <= 0) {
            return null;
        }

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'invoice_number' => 'INV-'.strtoupper(Str::random(8)),
            'status' => Status::Open,
            'subtotal' => $proratedCost,
            'tax_amount' => 0,
            'total_amount' => $proratedCost,
            'due_date' => Carbon::now()->addDays(3),
        ]);

        $invoice->items()->create([
            'item_type' => 'outlet_addition',
            'description' => 'Tagihan prorated untuk outlet baru: '.$outlet->name,
            'quantity' => 1,
            'unit_price' => $proratedCost,
            'subtotal' => $proratedCost,
            'metadata' => [
                'outlet_id' => $outlet->id,
                'outlet_name' => $outlet->name,
                'remaining_days' => $proration['remaining_days'],
                'total_cycle_days' => $proration['total_cycle_days'],
            ],
        ]);

        return $invoice;
    }

    /**
     * Generate a recurring invoice for the business.
     */
    public function generateRecurringInvoice(Business $business, Subscription $subscription, string $itemType = 'recurring_plan'): Invoice
    {
        $plan = $subscription->plan;
        $activeOutlets = $subscription->subscriptionOutlets()
            ->whereNull('deactivated_at')
            ->count();

        $price = $this->calculateCyclePrice($subscription);
        $subtotal = $activeOutlets * $price;

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'invoice_number' => 'INV-'.strtoupper(Str::random(8)),
            'status' => Status::Open,
            'subtotal' => $subtotal,
            'tax_amount' => 0,
            'total_amount' => $subtotal,
            'due_date' => Carbon::now()->addDays(7),
        ]);

        $invoice->items()->create([
            'item_type' => $itemType,
            'description' => ($itemType === 'plan_renewal' ? 'Perpanjangan Paket: ' : 'Langganan Paket: ').$plan->name.' ('.$activeOutlets.' outlets)',
            'quantity' => $activeOutlets,
            'unit_price' => $price,
            'subtotal' => $subtotal,
            'metadata' => [
                'active_outlets' => $activeOutlets,
                'subscription_id' => $subscription->id,
            ],
        ]);

        return $invoice;
    }
}
