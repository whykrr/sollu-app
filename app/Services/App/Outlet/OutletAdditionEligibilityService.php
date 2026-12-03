<?php

declare(strict_types=1);

namespace App\Services\App\Outlet;

use App\Enums\PaymentManualValidationStatus;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionInvoice\Status as InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class OutletAdditionEligibilityService
{
    /**
     * Query open outlet_addition invoices that still reserve an outlet quota slot.
     *
     * @return Builder<Invoice>
     */
    public function pendingOutletInvoicesQuery(Business $business): Builder
    {
        return Invoice::query()
            ->where('business_id', $business->id)
            ->where('status', InvoiceStatus::Open->value)
            ->where(function (Builder $query): void {
                $query->whereNull('due_date')
                    ->orWhere('due_date', '>', Carbon::now())
                    ->orWhereHas('paymentManualValidation', function (Builder $validationQuery): void {
                        $validationQuery->where('validation_status', PaymentManualValidationStatus::Pending->value);
                    });
            })
            ->whereHas('items', function (Builder $itemQuery): void {
                $itemQuery->where('item_type', 'outlet_addition');
            });
    }

    /**
     * Get currently active (non-deleted, non-expired) open outlet_addition invoices.
     *
     * @return Collection<int, Invoice>
     */
    public function getPendingOutletInvoices(Business $business): Collection
    {
        return $this->pendingOutletInvoicesQuery($business)
            ->with([
                'items' => function ($query): void {
                    $query->where('item_type', 'outlet_addition');
                },
                'paymentManualValidation:id,invoice_id,validation_status',
            ])
            ->latest()
            ->get();
    }

    /**
     * Count active reserved outlet slots from open outlet_addition invoices.
     */
    public function countPendingOutletSlots(Business $business): int
    {
        return $this->pendingOutletInvoicesQuery($business)->count();
    }

    /**
     * Evaluate whether the business is eligible to start adding a new outlet.
     *
     * @return array{
     *     can_add: bool,
     *     reason: ?string,
     *     message: ?string,
     *     cta_url: ?string,
     *     cta_label: ?string,
     *     plan_code: ?string,
     *     plan_name: ?string,
     *     max_outlets: ?int,
     *     active_outlets_count: int,
     *     pending_outlets_count: int,
     *     subscription: ?Subscription,
     *     pending_invoice: ?array<string, mixed>,
     * }
     */
    public function evaluate(Business $business): array
    {
        $activeOutletsCount = $business->outlets()
            ->where('is_active', true)
            ->count();

        $pendingInvoices = $this->getPendingOutletInvoices($business);
        $pendingOutletsCount = $pendingInvoices->count();
        $firstPendingInvoice = $pendingInvoices->first();
        $pendingInvoiceData = $this->formatPendingInvoice($firstPendingInvoice);

        $subscription = $business->subscriptions()
            ->with('plan')
            ->where('status', SubscriptionStatus::Active->value)
            ->latest()
            ->first();

        if (! $subscription || ! $subscription->plan) {
            return [
                'can_add' => false,
                'reason' => 'no_active_subscription',
                'message' => 'Bisnis Anda belum memiliki paket langganan aktif. Silakan pilih dan aktifkan paket langganan berbayar terlebih dahulu untuk menambah cabang outlet.',
                'cta_url' => route('settings.billing.plans'),
                'cta_label' => 'Pilih Paket Langganan',
                'plan_code' => null,
                'plan_name' => null,
                'max_outlets' => null,
                'active_outlets_count' => $activeOutletsCount,
                'pending_outlets_count' => $pendingOutletsCount,
                'subscription' => null,
                'pending_invoice' => $pendingInvoiceData,
            ];
        }

        $plan = $subscription->plan;

        if ($subscription->is_trial) {
            return [
                'can_add' => false,
                'reason' => 'trial_not_allowed',
                'message' => 'Penambahan outlet baru tidak tersedia selama masa uji coba gratis (Free Trial). Silakan aktifkan paket langganan berbayar terlebih dahulu.',
                'cta_url' => route('settings.billing.plans'),
                'cta_label' => 'Upgrade ke Paket Berbayar',
                'plan_code' => $plan->code,
                'plan_name' => $plan->name,
                'max_outlets' => $plan->max_outlets,
                'active_outlets_count' => $activeOutletsCount,
                'pending_outlets_count' => $pendingOutletsCount,
                'subscription' => $subscription,
                'pending_invoice' => $pendingInvoiceData,
            ];
        }

        if ($subscription->expired_at !== null && $subscription->expired_at->isPast()) {
            return [
                'can_add' => false,
                'reason' => 'subscription_expired_or_grace',
                'message' => 'Masa aktif paket langganan Anda telah berakhir. Silakan perpanjang langganan terlebih dahulu sebelum menambahkan outlet baru.',
                'cta_url' => route('settings.billing.plans'),
                'cta_label' => 'Perpanjang Langganan',
                'plan_code' => $plan->code,
                'plan_name' => $plan->name,
                'max_outlets' => $plan->max_outlets,
                'active_outlets_count' => $activeOutletsCount,
                'pending_outlets_count' => $pendingOutletsCount,
                'subscription' => $subscription,
                'pending_invoice' => $pendingInvoiceData,
            ];
        }

        if ($firstPendingInvoice) {
            $outletName = $pendingInvoiceData['outlet_name'] ?? 'Outlet Baru';

            return [
                'can_add' => false,
                'reason' => 'pending_outlet_invoice',
                'message' => "Anda masih memiliki tagihan penambahan outlet ({$outletName}) yang belum selesai (#{$firstPendingInvoice->invoice_number}). Silakan selesaikan pembayaran atau batalkan tagihan tersebut terlebih dahulu.",
                'cta_url' => route('settings.billing.index', ['open_invoice' => $firstPendingInvoice->invoice_number]),
                'cta_label' => 'Lanjutkan Pembayaran',
                'plan_code' => $plan->code,
                'plan_name' => $plan->name,
                'max_outlets' => $plan->max_outlets,
                'active_outlets_count' => $activeOutletsCount,
                'pending_outlets_count' => $pendingOutletsCount,
                'subscription' => $subscription,
                'pending_invoice' => $pendingInvoiceData,
            ];
        }

        if (! $plan->isUnlimitedOutlets()) {
            $usedSlots = $activeOutletsCount + $pendingOutletsCount;

            if ($usedSlots >= $plan->max_outlets) {
                return [
                    'can_add' => false,
                    'reason' => 'quota_exceeded',
                    'message' => $this->buildQuotaExceededMessage($plan),
                    'cta_url' => route('settings.billing.plans'),
                    'cta_label' => 'Upgrade Paket Langganan',
                    'plan_code' => $plan->code,
                    'plan_name' => $plan->name,
                    'max_outlets' => $plan->max_outlets,
                    'active_outlets_count' => $activeOutletsCount,
                    'pending_outlets_count' => $pendingOutletsCount,
                    'subscription' => $subscription,
                    'pending_invoice' => null,
                ];
            }
        }

        return [
            'can_add' => true,
            'reason' => null,
            'message' => null,
            'cta_url' => null,
            'cta_label' => null,
            'plan_code' => $plan->code,
            'plan_name' => $plan->name,
            'max_outlets' => $plan->max_outlets,
            'active_outlets_count' => $activeOutletsCount,
            'pending_outlets_count' => $pendingOutletsCount,
            'subscription' => $subscription,
            'pending_invoice' => null,
        ];
    }

    /**
     * Assert that business is eligible to add an outlet (and optional proposed name is unique).
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function assertEligible(Business $business, ?string $proposedOutletName = null): array
    {
        $eligibility = $this->evaluate($business);

        if (! $eligibility['can_add']) {
            throw ValidationException::withMessages([
                'name' => $eligibility['message'] ?? 'Tidak dapat menambahkan outlet baru saat ini.',
                'eligibility_reason' => $eligibility['reason'] ?? 'ineligible',
            ]);
        }

        if ($proposedOutletName !== null) {
            $this->assertNameAvailable($business, $proposedOutletName);
        }

        return $eligibility;
    }

    /**
     * Ensure proposed outlet name does not collide with active/inactive outlets or pending checkout invoices.
     *
     * @throws ValidationException
     */
    public function assertNameAvailable(Business $business, string $name): void
    {
        $normalizedName = mb_strtolower(trim($name));

        $existsInOutlets = $business->outlets()
            ->whereRaw('LOWER(name) = ?', [$normalizedName])
            ->exists();

        if ($existsInOutlets) {
            throw ValidationException::withMessages([
                'name' => 'Nama outlet tersebut sudah terdaftar pada bisnis Anda.',
            ]);
        }

        $pendingInvoices = $this->getPendingOutletInvoices($business);
        foreach ($pendingInvoices as $invoice) {
            foreach ($invoice->items as $item) {
                $pendingName = (string) ($item->metadata['outlet_payload']['name'] ?? $item->metadata['outlet_name'] ?? '');
                if ($pendingName !== '' && mb_strtolower(trim($pendingName)) === $normalizedName) {
                    throw ValidationException::withMessages([
                        'name' => 'Nama outlet tersebut sedang dalam proses tagihan pembayaran yang menunggu penyelesaian.',
                    ]);
                }
            }
        }
    }

    /**
     * Build a clear, plan-aware quota exceeded message.
     */
    public function buildQuotaExceededMessage(SubscriptionPlan $plan): string
    {
        if ($plan->code === PlanEnum::MICRO->value) {
            return "Paket Anda ({$plan->name}) dibatasi maksimal {$plan->max_outlets} cabang outlet. Silakan upgrade ke Paket Basic atau Pro untuk menambah cabang baru.";
        }

        if ($plan->code === PlanEnum::BASIC->value) {
            return "Paket Anda ({$plan->name}) dibatasi maksimal {$plan->max_outlets} cabang outlet. Silakan upgrade ke Paket Pro untuk menambah cabang tanpa batas.";
        }

        return "Paket Anda ({$plan->name}) dibatasi maksimal {$plan->max_outlets} cabang outlet. Silakan upgrade paket langganan Anda untuk menambah cabang baru.";
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function formatPendingInvoice(?Invoice $invoice): ?array
    {
        if (! $invoice) {
            return null;
        }

        $item = $invoice->items->first();
        $outletName = $item?->metadata['outlet_payload']['name'] ?? $item?->metadata['outlet_name'] ?? 'Outlet Baru';
        $validationStatus = $invoice->paymentManualValidation?->validation_status?->value
            ?? $invoice->paymentManualValidation?->validation_status;

        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'total_amount' => (float) $invoice->total_amount,
            'due_date' => $invoice->due_date?->toIso8601String(),
            'outlet_name' => $outletName,
            'validation_status' => $validationStatus,
            'invoice_url' => route('settings.billing.index', ['open_invoice' => $invoice->invoice_number]),
        ];
    }
}
