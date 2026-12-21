<?php

declare(strict_types=1);

namespace App\Services\App\Settings;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Helpers\SummaryUser;
use App\Models\Business;
use App\Models\User;

class ReportVisibilityService
{
    public const STORAGE_KEY = 'report_visibility';

    /**
     * Ambil override default bisnis tersimpan (hanya key valid dari ReportVisibilityKeyEnum).
     *
     * @return array<string, bool>
     */
    public function getBusinessDefaults(?Business $business): array
    {
        if (! $business) {
            return [];
        }

        $raw = $business->settings[self::STORAGE_KEY] ?? null;

        return $this->sanitizeMap($raw);
    }

    /**
     * Ambil map lengkap 25 key default bisnis (default true ditimpa setting bisnis).
     *
     * @return array<string, bool>
     */
    public function resolveBusinessDefaultMap(?Business $business): array
    {
        return array_replace(
            ReportVisibilityKeyEnum::defaultMap(),
            $this->getBusinessDefaults($business)
        );
    }

    /**
     * Ambil override preferensi user tersimpan (hanya key valid dari ReportVisibilityKeyEnum).
     *
     * @return array<string, bool>
     */
    public function getUserOverrides(User $user): array
    {
        $raw = $user->preferences[self::STORAGE_KEY] ?? null;

        return $this->sanitizeMap($raw);
    }

    /**
     * Gabungkan defaultMap <- businessDefaults <- userOverrides untuk menghasilkan map efektif 25 key.
     *
     * @return array<string, bool>
     */
    public function resolveEffectiveMap(User $user): array
    {
        $business = $this->resolveBusinessForUser($user);

        return array_replace(
            $this->resolveBusinessDefaultMap($business),
            $this->getUserOverrides($user)
        );
    }

    /**
     * Ambil hanya 13 key visibilitas Dashboard Overview efektif.
     *
     * @return array<string, bool>
     */
    public function resolveOverviewMap(User $user): array
    {
        $effective = $this->resolveEffectiveMap($user);
        $overview = [];

        foreach (ReportVisibilityKeyEnum::overviewCases() as $case) {
            $overview[$case->value] = (bool) ($effective[$case->value] ?? true);
        }

        return $overview;
    }

    /**
     * Periksa apakah sebuah key laporan/widget aktif ditampilkan untuk user.
     */
    public function isVisible(User $user, ReportVisibilityKeyEnum $key): bool
    {
        $summary = SummaryUser::make($user)->cached();
        if (isset($summary['report_visibility']) && is_array($summary['report_visibility'])) {
            return (bool) ($summary['report_visibility'][$key->value] ?? true);
        }

        return (bool) ($this->resolveEffectiveMap($user)[$key->value] ?? true);
    }

    /**
     * Simpan default bisnis (menormalisasi seluruh 25 key boolean) dan invalidasi cache.
     *
     * @param  array<string, mixed>  $visibilityMap
     * @return array<string, bool>
     */
    public function saveBusinessDefaults(Business $business, array $visibilityMap): array
    {
        $normalized = array_replace(
            ReportVisibilityKeyEnum::defaultMap(),
            $this->sanitizeMap($visibilityMap)
        );

        $settings = is_array($business->settings) ? $business->settings : [];
        $settings[self::STORAGE_KEY] = $normalized;
        $business->settings = $settings;
        $business->save();

        Business::clearCache($business->id);
        foreach ($business->users()->pluck('id') as $userId) {
            SummaryUser::cacheDelete((string) $userId);
        }

        return $normalized;
    }

    /**
     * Reset default bisnis sehingga kembali ke seluruh standar (semua tampil).
     */
    public function resetBusinessDefaults(Business $business): void
    {
        $settings = is_array($business->settings) ? $business->settings : [];
        unset($settings[self::STORAGE_KEY]);
        $business->settings = $settings;
        $business->save();

        Business::clearCache($business->id);
        foreach ($business->users()->pluck('id') as $userId) {
            SummaryUser::cacheDelete((string) $userId);
        }
    }

    /**
     * Simpan override user sebagai diff terhadap default bisnis aktif.
     * Bila tidak ada perbedaan dari default bisnis, override dihapus agar tetap mengikuti perubahan default bisnis.
     *
     * @param  array<string, mixed>  $visibilityMap
     * @return array<string, bool>
     */
    public function saveUserOverrides(User $user, array $visibilityMap): array
    {
        $business = $this->resolveBusinessForUser($user);
        $businessDefaults = $this->resolveBusinessDefaultMap($business);
        $submitted = $this->sanitizeMap($visibilityMap);

        $diff = [];
        foreach (ReportVisibilityKeyEnum::cases() as $case) {
            $key = $case->value;
            if (! array_key_exists($key, $submitted)) {
                continue;
            }

            if ($submitted[$key] !== $businessDefaults[$key]) {
                $diff[$key] = $submitted[$key];
            }
        }

        $preferences = is_array($user->preferences) ? $user->preferences : [];
        if (empty($diff)) {
            unset($preferences[self::STORAGE_KEY]);
        } else {
            $preferences[self::STORAGE_KEY] = $diff;
        }

        $user->preferences = empty($preferences) ? null : $preferences;
        $user->save();

        SummaryUser::cacheDelete($user->id);

        return $diff;
    }

    /**
     * Reset override user sehingga kembali mengikuti default bisnis.
     */
    public function resetUserOverrides(User $user): void
    {
        $preferences = is_array($user->preferences) ? $user->preferences : [];
        unset($preferences[self::STORAGE_KEY]);
        $user->preferences = empty($preferences) ? null : $preferences;
        $user->save();

        SummaryUser::cacheDelete($user->id);
    }

    public function isBusinessCustomized(?Business $business): bool
    {
        return ! empty($this->getBusinessDefaults($business));
    }

    public function isUserCustomized(User $user): bool
    {
        return ! empty($this->getUserOverrides($user));
    }

    /**
     * Peta ketersediaan metadata berdasarkan paket langganan & RBAC user saat ini (tidak mengubah nilai tersimpan).
     *
     * @return array<string, bool>
     */
    public function buildAllowedMapForUser(User $user): array
    {
        $business = $this->resolveBusinessForUser($user);
        $activeFeatures = $business
            ? array_map(
                static fn ($f): string => $f instanceof FeatureEnum ? $f->value : (string) $f,
                $business->activePlanFeatures()
            )
            : [];

        $hasFeature = static fn (?FeatureEnum $feature): bool => $feature === null
            || in_array($feature->value, $activeFeatures, true);

        $map = [];
        foreach (ReportVisibilityKeyEnum::cases() as $case) {
            if ($case === ReportVisibilityKeyEnum::OVERVIEW_KPI_SUMMARY) {
                $map[$case->value] = ($hasFeature(FeatureEnum::REPORT_SALES) && $user->can(PermissionEnum::REPORT_SALES->value))
                    || ($hasFeature(FeatureEnum::INVENTORY_MANAGEMENT) && $user->can(PermissionEnum::INVENTORY_VIEW->value));

                continue;
            }

            if ($case === ReportVisibilityKeyEnum::OVERVIEW_FINANCE_PULSE) {
                $map[$case->value] = ($hasFeature(FeatureEnum::CASH_FLOW) && $user->can(PermissionEnum::CASH_FLOW_VIEW->value))
                    || ($hasFeature(FeatureEnum::SALES_INVOICE) && $user->can(PermissionEnum::SALES_INVOICE_VIEW->value));

                continue;
            }

            if ($case === ReportVisibilityKeyEnum::OVERVIEW_ACTION_CENTER) {
                $map[$case->value] = ($hasFeature(FeatureEnum::SHIFT_CASHIER) && $user->can(PermissionEnum::TRANSACTION_VIEW->value))
                    || ($hasFeature(FeatureEnum::INVENTORY_MANAGEMENT) && $user->can(PermissionEnum::INVENTORY_VIEW->value))
                    || ($hasFeature(FeatureEnum::CASH_FLOW) && $user->can(PermissionEnum::CASH_FLOW_VIEW->value))
                    || ($hasFeature(FeatureEnum::SALES_INVOICE) && $user->can(PermissionEnum::SALES_INVOICE_VIEW->value))
                    || ($hasFeature(FeatureEnum::PURCHASE_ORDER) && $user->can(PermissionEnum::PURCHASE_VIEW->value))
                    || ($hasFeature(FeatureEnum::STOCK_OPNAME) && $user->can(PermissionEnum::INVENTORY_OPNAME_VIEW->value))
                    || ($hasFeature(FeatureEnum::STOCK_ADJUSTMENTS) && $user->can(PermissionEnum::INVENTORY_ADJUST_VIEW->value))
                    || ($hasFeature(FeatureEnum::STOCK_TRANSFERS) && $user->can(PermissionEnum::INVENTORY_TRANSFER_VIEW->value))
                    || ($hasFeature(FeatureEnum::STOCK_CONVERSIONS) && $user->can(PermissionEnum::INVENTORY_CONVERSION_VIEW->value));

                continue;
            }

            if ($case === ReportVisibilityKeyEnum::OVERVIEW_RECENT_TRANSACTIONS) {
                $map[$case->value] = ($hasFeature(FeatureEnum::POS) && $user->can(PermissionEnum::TRANSACTION_VIEW->value))
                    || ($hasFeature(FeatureEnum::SALES_INVOICE) && $user->can(PermissionEnum::SALES_INVOICE_VIEW->value));

                continue;
            }

            $featureOk = $hasFeature($case->feature());
            $permissions = $case->permissions();
            $permissionOk = empty($permissions)
                || collect($permissions)->some(static fn ($perm): bool => $user->can($perm->value));

            $map[$case->value] = $featureOk && $permissionOk;
        }

        return $map;
    }

    /**
     * @return array<string, bool>
     */
    private function sanitizeMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $key => $value) {
            if (! is_string($key) || ReportVisibilityKeyEnum::tryFrom($key) === null) {
                continue;
            }

            $clean[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        }

        return $clean;
    }

    private function resolveBusinessForUser(User $user): ?Business
    {
        if (! $user->business_id) {
            return null;
        }

        return $user->relationLoaded('business')
            ? $user->business
            : Business::findCached((string) $user->business_id);
    }
}
