<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Constants\FlashDataVariable;
use App\Enums\SubscriptionStatus;
use App\Helpers\SelectedOutlet;
use App\Helpers\SummaryUser;
use App\Models\SubscriptionPlan;
use App\Models\SystemSetting;
use App\Services\App\Draft\DocumentDraftService;
use App\Support\Breadcrumbs\BreadcrumbManager;
use App\Support\Enums\FrontendEnumProvider;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleAppInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    public function rootView(Request $request): string
    {
        return 'app';
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            'app' => [
                'name' => config('app.name'),
                'home_route' => 'overview',
                'breadcrumbs' => BreadcrumbManager::forApp($request),
                'help_center_url' => fn () => SystemSetting::get('help_center_url', '#'),
                'whatsapp_support_number' => fn () => SystemSetting::get('whatsapp_support_number', ''),
                'flash' => [
                    'success' => $request->session()->get('success'),
                    'failed' => $request->session()->get('failed'),
                    'error' => $request->session()->get('error'),
                    'info' => $request->session()->get('info'),
                    'otp_data' => $request->session()->get('otp_data'),
                    'feature_locked' => $request->session()->get('feature_locked'),
                    'employee_credentials' => $request->session()->get(FlashDataVariable::EMPLOYEE_CREDENTIALS->value),
                ],
            ],

            'enums' => fn () => FrontendEnumProvider::all(),

            'auth' => function () use ($request) {
                if (! $request->user()) {
                    return null;
                }

                $selectedOutlet = SelectedOutlet::make($request->user())->cached();

                return array_merge(
                    $request->user()->only(['id', 'name', 'email', 'email_verified_at', 'photo', 'photo_url', 'is_root_user']),
                    (array) SummaryUser::make($request->user())->cached(),
                    [
                        'selected_outlet' => $selectedOutlet,
                        'draft_count' => $request->user()->business_id
                            ? app(DocumentDraftService::class)->countMine($request->user())
                            : 0,
                        'unread_notifications_count' => $request->user()->unreadNotifications()->count(),
                    ]
                );
            },

            'selectedOutlet' => fn () => $request->user() ? SelectedOutlet::make($request->user())->cached() : null,

            'subscription_lock' => function () use ($request) {
                $user = $request->user();
                if (! $user || ! $user->business_id || ! $user->business) {
                    return [
                        'is_locked' => false,
                        'lock_reason' => null,
                        'invoice_url' => null,
                        'plans_url' => null,
                        'can_use_trial' => false,
                        'available_plans' => [],
                    ];
                }

                $business = $user->business;
                $activeSub = $business->getActiveSubscriptionWithPlan();
                if ($activeSub) {
                    return [
                        'is_locked' => false,
                        'lock_reason' => null,
                        'invoice_url' => null,
                        'plans_url' => null,
                        'can_use_trial' => false,
                        'available_plans' => [],
                    ];
                }

                $pendingInvoice = $business->invoices()
                    ->where('status', 'open')
                    ->latest()
                    ->first();

                $latestNonCanceledSub = $business->subscriptions()
                    ->where('status', '!=', SubscriptionStatus::Canceled->value)
                    ->latest()
                    ->first();

                if ($pendingInvoice) {
                    $lockReason = 'payment_pending';
                } elseif ($latestNonCanceledSub && $latestNonCanceledSub->is_trial) {
                    $lockReason = 'trial_expired';
                } elseif ($latestNonCanceledSub || $business->has_used_trial) {
                    $lockReason = 'subscription_expired';
                } else {
                    $lockReason = 'no_subscription';
                }

                $availablePlans = [];
                if ($lockReason === 'no_subscription') {
                    $allCachedPlans = SubscriptionPlan::getAllCached();
                    $businessId = $business->id;

                    $customPlans = $allCachedPlans
                        ->filter(fn (SubscriptionPlan $plan) => $plan->is_active && $plan->business_id === $businessId)
                        ->values();

                    $filteredPlans = $customPlans->isNotEmpty()
                        ? $customPlans
                        : $allCachedPlans
                            ->filter(fn (SubscriptionPlan $plan) => $plan->is_active && $plan->business_id === null && $plan->is_public)
                            ->values();

                    $availablePlans = $filteredPlans
                        ->map(function (SubscriptionPlan $plan): array {
                            $uiFeatures = is_array($plan->features) && count($plan->features) > 0
                                ? collect($plan->features)->map(fn ($feat) => [
                                    'title' => is_array($feat) ? ($feat['title'] ?? $feat['name'] ?? '') : (string) $feat,
                                    'detail' => is_array($feat) ? ($feat['detail'] ?? null) : null,
                                ])->filter(fn ($f) => $f['title'] !== '')->values()->all()
                                : $plan->systemFeatures->map(fn ($f) => [
                                    'title' => $f->name,
                                    'detail' => null,
                                ])->values()->all();

                            return [
                                'id' => $plan->id,
                                'code' => $plan->code,
                                'name' => $plan->name,
                                'price_per_outlet' => (float) $plan->price_per_outlet,
                                'yearly_discount_percent' => (int) $plan->yearly_discount_percent,
                                'max_outlets' => $plan->max_outlets,
                                'is_unlimited_outlets' => $plan->isUnlimitedOutlets(),
                                'has_trial' => (bool) $plan->has_trial,
                                'trial_duration_days' => $plan->getTrialDays(),
                                'is_custom' => $plan->isCustomForMerchant(),
                                'features' => $uiFeatures,
                            ];
                        })
                        ->all();
                }

                return [
                    'is_locked' => true,
                    'lock_reason' => $lockReason,
                    'invoice_url' => $pendingInvoice ? route('settings.billing.invoices.show', $pendingInvoice->invoice_number) : null,
                    'plans_url' => route('settings.billing.plans'),
                    'can_use_trial' => ! $business->has_used_trial,
                    'available_plans' => $availablePlans,
                ];
            },
        ]);
    }
}
