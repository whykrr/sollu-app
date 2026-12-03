<?php

declare(strict_types=1);

namespace App\Services\App\Outlet;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\Invoice;
use App\Models\Outlet;
use App\Models\OutletAuditLog;
use App\Models\Subscription;
use App\Models\User;
use App\Services\App\Invoice\CompleteInvoiceService;
use App\Services\App\Subscription\BillingEngine;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateOutletService
{
    protected ActivityLoggerInterface $auditLogger;

    protected OutletAdditionEligibilityService $eligibilityService;

    public function __construct(
        protected BillingEngine $billingEngine,
        protected OutletProvisioningService $provisioningService,
        ?OutletAdditionEligibilityService $eligibilityService = null,
        ?ActivityLoggerInterface $auditLogger = null
    ) {
        $this->eligibilityService = $eligibilityService ?? app(OutletAdditionEligibilityService::class);
        $this->auditLogger = $auditLogger ?? app(ActivityLoggerInterface::class);
    }

    /**
     * Create a prorated checkout invoice for a new outlet WITHOUT inserting into outlets yet.
     *
     * @param  array<string, mixed>  $data
     * @return array{invoice: Invoice, auto_completed: bool}
     */
    public function createPendingCheckoutInvoice(array $data, User $user, string $paymentMethod = 'midtrans'): array
    {
        return DB::transaction(function () use ($data, $user, $paymentMethod): array {
            /** @var Business $business */
            $business = Business::query()
                ->where('id', $user->business_id)
                ->lockForUpdate()
                ->firstOrFail();

            $eligibility = $this->eligibilityService->assertEligible($business, (string) $data['name']);
            /** @var Subscription $subscription */
            $subscription = $eligibility['subscription'];

            $invoice = $this->billingEngine->generateOutletAdditionInvoice(
                $business,
                $subscription,
                $data,
                (string) $user->id
            );

            if ((float) $invoice->total_amount <= 0.0) {
                $invoice = app(CompleteInvoiceService::class)->execute($invoice);

                return [
                    'invoice' => $invoice,
                    'auto_completed' => true,
                ];
            }

            if ($paymentMethod === 'manual') {
                $invoice->payments()->create([
                    'amount' => $invoice->total_amount,
                    'payment_method' => 'manual',
                    'status' => 'pending',
                    'payment_reference' => "{$invoice->invoice_number}-MANUAL-".Str::upper(Str::random(4)),
                ]);
            }

            return [
                'invoice' => $invoice,
                'auto_completed' => false,
            ];
        });
    }

    /**
     * Create, provision, and immediately activate a new outlet after payment verification.
     *
     * @param  array<string, mixed>  $payload
     */
    public function provisionPaidOutlet(
        Business $business,
        array $payload,
        ?User $actor = null,
        ?Subscription $subscription = null
    ): Outlet {
        return DB::transaction(function () use ($business, $payload, $actor, $subscription): Outlet {
            $activeSub = $subscription ?? $business->subscriptions()
                ->with('plan')
                ->where('status', SubscriptionStatus::Active->value)
                ->latest()
                ->first();

            if ($activeSub && $activeSub->plan && ! $activeSub->plan->isUnlimitedOutlets()) {
                $activeOutletsCount = $business->outlets()->where('is_active', true)->count();
                if ($activeOutletsCount >= $activeSub->plan->max_outlets) {
                    throw ValidationException::withMessages([
                        'name' => $this->eligibilityService->buildQuotaExceededMessage($activeSub->plan),
                    ]);
                }
            }

            $outlet = new Outlet;
            $outlet->business_id = $business->id;
            $outlet->name = (string) $payload['name'];
            $outlet->address = $payload['address'] ?? null;
            $outlet->phone = $payload['phone'] ?? null;
            $outlet->email = $payload['email'] ?? null;
            $outlet->timezone = $payload['timezone'] ?? 'Asia/Jakarta';
            $outlet->currency_code = $payload['currency_code'] ?? 'IDR';
            $outlet->is_active = true;
            $outlet->save();

            // Attach root user and creator (if non-root user of the same business)
            $userIdsToAttach = [];
            $rootUser = User::query()
                ->where('business_id', $business->id)
                ->where('is_root_user', true)
                ->first();

            if ($rootUser) {
                $userIdsToAttach[] = $rootUser->id;
            }

            if ($actor && $actor->business_id === $business->id) {
                $userIdsToAttach[] = $actor->id;
            }

            if (! empty($userIdsToAttach)) {
                $outlet->users()->syncWithoutDetaching(array_values(array_unique($userIdsToAttach)));
            }

            // Provision default settings, operational hours, & payment methods
            $this->provisioningService->provisionAll($outlet);

            // Attach to active subscription_outlets
            if ($activeSub) {
                $activeSub->subscriptionOutlets()->updateOrCreate(
                    [
                        'outlet_id' => $outlet->id,
                        'deactivated_at' => null,
                    ],
                    [
                        'activated_at' => Carbon::now(),
                    ]
                );
            }

            $auditUserId = $actor?->id ?? $rootUser?->id;

            OutletAuditLog::create([
                'outlet_id' => $outlet->id,
                'user_id' => $auditUserId,
                'action' => 'created',
                'metadata' => ['data' => $payload],
            ]);

            OutletAuditLog::create([
                'outlet_id' => $outlet->id,
                'user_id' => $auditUserId,
                'action' => 'enabled',
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::SETTINGS->value,
                action: 'outlet.created',
                description: "Menambahkan dan mengaktifkan cabang outlet baru: {$outlet->name}",
                subject: $outlet,
                causer: $actor ?? $rootUser,
                businessId: $business->id,
                outletId: $outlet->id,
                properties: [
                    'new' => [
                        'name' => $outlet->name,
                        'address' => $outlet->address,
                        'phone' => $outlet->phone,
                        'is_active' => true,
                    ],
                ]
            );

            return $outlet;
        });
    }
}
