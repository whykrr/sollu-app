<?php

declare(strict_types=1);

namespace App\Services\App\Subscription;

use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    /**
     * Activate a free trial subscription for an eligible business without generating any invoice.
     *
     * @param  array<string>|null  $selectedOutletIds
     */
    public function activateTrial(Business $business, SubscriptionPlan $plan, ?array $selectedOutletIds = null): Subscription
    {
        /** @var Subscription $subscription */
        $subscription = DB::transaction(function () use ($business, $plan, $selectedOutletIds): Subscription {
            $now = Carbon::now();

            $business->update([
                'has_used_trial' => true,
            ]);

            $business->subscriptions()
                ->where('status', SubscriptionStatus::Pending->value)
                ->update([
                    'status' => SubscriptionStatus::Canceled->value,
                    'canceled_at' => $now,
                ]);

            $outletsToAttach = $this->resolveOutletsForSubscription($business, $selectedOutletIds);

            $subscription = Subscription::create([
                'business_id' => $business->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'is_trial' => true,
                'started_at' => $now,
                'expired_at' => $now->copy()->addDays($plan->getTrialDays()),
            ]);

            foreach ($outletsToAttach as $outlet) {
                $subscription->subscriptionOutlets()->create([
                    'outlet_id' => $outlet->id,
                    'activated_at' => $now,
                ]);
            }

            Business::clearCache($business->id);

            return $subscription;
        });

        return $subscription;
    }

    /**
     * Subscribe business to a paid plan (Pending until initial invoice is settled).
     *
     * @param  array<string>|null  $selectedOutletIds
     */
    public function subscribe(Business $business, SubscriptionPlan $plan, string $billing_cycle = 'monthly', ?array $selectedOutletIds = null): Subscription
    {
        /** @var Subscription $subscription */
        $subscription = DB::transaction(function () use ($business, $plan, $billing_cycle, $selectedOutletIds): Subscription {
            $now = Carbon::now();
            $durationDays = $billing_cycle === 'yearly' ? 365 : 30;

            $subscription = Subscription::create([
                'business_id' => $business->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Pending,
                'billing_cycle' => $billing_cycle,
                'is_trial' => false,
                'started_at' => $now,
                'expired_at' => $now->copy()->addDays($durationDays),
            ]);

            $outletsToAttach = $this->resolveOutletsForSubscription($business, $selectedOutletIds);

            foreach ($outletsToAttach as $outlet) {
                $subscription->subscriptionOutlets()->create([
                    'outlet_id' => $outlet->id,
                    'activated_at' => $now,
                ]);
            }

            Business::clearActiveSubscriptionCache($business->id);

            return $subscription;
        });

        return $subscription;
    }

    /**
     * Cancel a subscription.
     */
    public function cancel(Subscription $subscription): bool
    {
        return $subscription->update([
            'status' => SubscriptionStatus::Canceled,
            'canceled_at' => Carbon::now(),
        ]);
    }

    /**
     * Reconcile active outlets when specific outlet IDs are selected (e.g. quota constraint).
     *
     * @param  array<string>|null  $selectedOutletIds
     */
    protected function resolveOutletsForSubscription(Business $business, ?array $selectedOutletIds = null): Collection
    {
        if ($selectedOutletIds !== null && count($selectedOutletIds) > 0) {
            $business->outlets()
                ->where('is_active', true)
                ->whereNotIn('id', $selectedOutletIds)
                ->update(['is_active' => false]);

            $activeSub = $business->subscriptions()
                ->where('status', SubscriptionStatus::Active->value)
                ->first();

            if ($activeSub) {
                $activeSub->subscriptionOutlets()
                    ->whereNotIn('outlet_id', $selectedOutletIds)
                    ->whereNull('deactivated_at')
                    ->update(['deactivated_at' => Carbon::now()]);
            }

            return $business->outlets()
                ->whereIn('id', $selectedOutletIds)
                ->get();
        }

        return $business->outlets()
            ->where('is_active', true)
            ->get();
    }
}
