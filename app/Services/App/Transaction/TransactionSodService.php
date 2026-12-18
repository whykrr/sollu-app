<?php

declare(strict_types=1);

namespace App\Services\App\Transaction;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class TransactionSodService
{
    /**
     * Cek apakah fitur DOUBLE_AUTHORIZATION aktif pada bisnis.
     */
    public function isDoubleAuthorizationEnabled(?Business $business): bool
    {
        if (! $business) {
            return false;
        }

        return $business->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)
            || in_array(FeatureEnum::DOUBLE_AUTHORIZATION, $business->getAvailablePlanFeatures(), true);
    }

    /**
     * Evaluasi apakah aksi pembatalan (void) transaksi memerlukan supervisi.
     *
     * @param  bool|null  $featureEnabled  Bypass manual opsi fitur (berguna untuk Unit Test murni)
     */
    public function requiresSupervisionForVoid(
        Transaction $transaction,
        User $actor,
        ?bool $featureEnabled = null
    ): bool {
        if ($actor->is_root_user) {
            return false;
        }

        if ($featureEnabled === null) {
            $business = ($transaction->relationLoaded('outlet') && $transaction->outlet)
                ? $transaction->outlet->business
                : ($transaction->business ?? $actor->business);

            $featureEnabled = $this->isDoubleAuthorizationEnabled($business);
        }

        return (bool) $featureEnabled;
    }

    /**
     * Evaluasi apakah override harga di bawah modal (COGS) memerlukan supervisi.
     * Mengembalikan true jika harga jual < modal (COGS).
     */
    public function requiresSupervisionForPriceOverride(float $price, float $cogs): bool
    {
        return $price < $cogs;
    }

    /**
     * Evaluasi apakah penjualan stok minus memerlukan supervisi.
     * Mengembalikan true jika allow_sell_negative_stock == false dan ada item dengan stok < permintaan.
     *
     * @param  array<int, mixed>  $items
     */
    public function requiresSupervisionForNegativeStock(Outlet $outlet, array $items): bool
    {
        if ($this->isNegativeStockAllowed($outlet)) {
            return false;
        }

        foreach ($items as $item) {
            $itemData = is_array($item) ? $item : (array) $item;

            // Jika item secara eksplisit bertipe non-inventory/jasa, lewati
            if (isset($itemData['track_inventory']) && ! $itemData['track_inventory']) {
                continue;
            }

            $requestedQty = (float) ($itemData['qty'] ?? $itemData['qty_deducted'] ?? 1);

            // 1. Dukungan Unit Test murni tanpa database query
            if (array_key_exists('stock', $itemData) || array_key_exists('current_stock', $itemData)) {
                $availableStock = (float) ($itemData['stock'] ?? $itemData['current_stock'] ?? 0);
                if ($availableStock < $requestedQty) {
                    return true;
                }

                continue;
            }

            // 2. Lookup database jika inventory_item_id tersedia
            $invItemId = $itemData['inventory_item_id'] ?? null;
            if ($invItemId && ! empty($outlet->id)) {
                $balanceStock = (float) (InventoryBalance::where('outlet_id', $outlet->id)
                    ->where('inventory_item_id', $invItemId)
                    ->value('current_stock') ?? 0.0);

                if ($balanceStock < $requestedQty) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Cek setting outlet apakah penjualan stok minus diizinkan.
     */
    public function isNegativeStockAllowed(Outlet $outlet): bool
    {
        if (method_exists($outlet, 'isNegativeStockAllowed')) {
            try {
                return (bool) $outlet->isNegativeStockAllowed();
            } catch (\Throwable) {
                // Fallback jika pemanggilan gagal atau relasi belum siap
            }
        }

        try {
            $setting = $outlet->relationLoaded('settings')
                ? $outlet->settings->first(fn ($s) => in_array($s->key, ['allow_sell_negative_stock', 'allow_negative_stock'], true) && in_array($s->category, ['pos', 'sales'], true))
                : ($outlet->settings() ? $outlet->settings()->whereIn('key', ['allow_sell_negative_stock', 'allow_negative_stock'])->whereIn('category', ['pos', 'sales'])->first() : null);

            if ($setting !== null) {
                $val = $setting->value;
                $raw = is_array($val) ? ($val[0] ?? false) : $val;

                return filter_var(json_decode((string) $raw, true) ?? $raw, FILTER_VALIDATE_BOOLEAN);
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Validasi wewenang dan otorisasi void transaksi berdasarkan kebijakan SoD.
     *
     * @throws ValidationException
     */
    public function assertCanVoid(
        Transaction $transaction,
        User $actor,
        ?User $supervisor = null,
        ?string $pin = null,
        bool $supervisorPreAuthorized = false,
    ): User {
        // 1. Root user bypass mutlak
        if ($actor->is_root_user) {
            return $actor;
        }

        // 2. Evaluasi apakah supervisi dibutuhkan
        if ($this->requiresSupervisionForVoid($transaction, $actor)) {
            // Jika supervisor tidak disertakan, gunakan $actor jika dia sendiri yang mengklaim sebagai supervisor
            $targetSupervisor = $supervisor ?? $actor;

            // Proteksi Maker-Checker: Kasir atau pembuat transaksi dilarang mengesahkan dirinya sendiri
            if ($targetSupervisor->id === $actor->id && $transaction->created_by === $actor->id) {
                throw ValidationException::withMessages([
                    'supervisor' => 'Pelanggaran SoD: Anda tidak dapat menyetujui atau mengotorisasi tindakan Anda sendiri.',
                ]);
            }

            if ($targetSupervisor->id === $transaction->created_by) {
                throw ValidationException::withMessages([
                    'supervisor' => 'Pelanggaran SoD: Anda tidak dapat menyetujui atau mengotorisasi tindakan Anda sendiri.',
                ]);
            }

            // Jika supervisor tidak dipasok terpisah dan actor bukan root
            if ($supervisor === null) {
                throw ValidationException::withMessages([
                    'supervisor' => 'Otorisasi supervisor wajib disertakan untuk membatalkan transaksi.',
                ]);
            }

            // Validasi supervisor PIN & permission (PIN check skipped only if HMAC proof was already verified)
            $this->assertSupervisorAuthorized($supervisor, $pin, $supervisorPreAuthorized);

            return $supervisor;
        }

        return $actor;
    }

    /**
     * Validasi umum Maker-Checker dan otorisasi supervisor untuk aksi sensitif (stok minus, override harga).
     *
     * @throws ValidationException
     */
    public function assertCanAuthorize(
        User $actor,
        ?User $supervisor,
        ?string $pin,
        string $actionName = 'tindakan ini'
    ): User {
        // 1. Root user bypass mutlak
        if ($actor->is_root_user) {
            return $actor;
        }

        if ($supervisor === null) {
            throw ValidationException::withMessages([
                'supervisor' => "Otorisasi supervisor wajib disertakan untuk {$actionName}.",
            ]);
        }

        // Maker-Checker violation check
        if ($supervisor->id === $actor->id) {
            throw ValidationException::withMessages([
                'supervisor' => 'Pelanggaran SoD: Anda tidak dapat menyetujui atau mengotorisasi tindakan Anda sendiri.',
            ]);
        }

        $this->assertSupervisorAuthorized($supervisor, $pin);

        return $supervisor;
    }

    /**
     * Validasi PIN dan hak akses supervisi pengguna.
     *
     * @throws ValidationException
     */
    public function assertSupervisorAuthorized(User $supervisor, ?string $pin, bool $supervisorPreAuthorized = false): void
    {
        // Root user memiliki wildcard '*' otorisasi
        if ($supervisor->is_root_user) {
            return;
        }

        // 1. Periksa izin Spatie / Cache
        $hasPermission = $supervisor->can(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value)
            || $supervisor->hasPermissionTo(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value, 'business')
            || (method_exists($supervisor, 'hasCachedPermission') && $supervisor->hasCachedPermission(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value))
            || ($supervisor->relationLoaded('permissions') && $supervisor->permissions->contains('name', PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value));

        if (! $hasPermission) {
            throw ValidationException::withMessages([
                'supervisor' => 'Pengguna tidak memiliki izin supervisi transaksi.',
            ]);
        }

        // 2. Periksa PIN supervisor (dilewati hanya jika device-bound HMAC proof telah terverifikasi)
        if (! $supervisorPreAuthorized && (empty($pin) || empty($supervisor->pin) || ! Hash::check((string) $pin, $supervisor->pin))) {
            throw ValidationException::withMessages([
                'supervisor_pin' => 'PIN supervisor tidak valid.',
            ]);
        }
    }
}
