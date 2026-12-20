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
use App\Services\App\Inventory\InventorySodService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class TransactionSodService
{
    /**
     * Cek apakah fitur DOUBLE_AUTHORIZATION aktif pada bisnis
     * (menghormati Merchant Feature Personalization).
     */
    public function isDoubleAuthorizationEnabled(?Business $business): bool
    {
        if (! $business) {
            return false;
        }

        return $business->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION);
    }

    /**
     * Single Source of Truth untuk supervisi kasir/void pada suatu outlet:
     * DOUBLE_AUTHORIZATION aktif DAN outlet_settings.pos.enable_supervisor_pin = true.
     */
    public function isSupervisorPinEnabledForOutlet(?Outlet $outlet): bool
    {
        if (! $outlet) {
            return false;
        }

        $business = $outlet->relationLoaded('business') ? $outlet->business : $outlet->business()->first();
        if (! $this->isDoubleAuthorizationEnabled($business)) {
            return false;
        }

        $raw = $outlet->relationLoaded('settings')
            ? $outlet->settings->first(fn ($s) => $s->category === 'pos' && $s->key === 'enable_supervisor_pin')?->value
            : $outlet->settings()
                ->where('category', 'pos')
                ->where('key', 'enable_supervisor_pin')
                ->value('value');

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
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

        if ($featureEnabled !== null) {
            return $featureEnabled;
        }

        $outlet = $transaction->relationLoaded('outlet') ? $transaction->outlet : $transaction->outlet()->with('business')->first();

        return $this->isSupervisorPinEnabledForOutlet($outlet);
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

        // 2. Evaluasi apakah supervisi PIN/SoD dibutuhkan pada outlet ini
        if ($this->requiresSupervisionForVoid($transaction, $actor)) {
            $business = ($transaction->relationLoaded('outlet') && $transaction->outlet)
                ? $transaction->outlet->business
                : ($transaction->business ?? $actor->business);
            $inventorySod = app(InventorySodService::class);
            $allowOwnerBypass = $inventorySod->allowsOwnerBypass($business);

            // Jika supervisor tidak disertakan, gunakan $actor jika dia sendiri yang mengklaim sebagai supervisor
            $targetSupervisor = $supervisor ?? $actor;
            $isOwnerSupervisor = $business ? $inventorySod->isOwnerCandidate($business, $targetSupervisor) : false;
            $canBypassSelf = $targetSupervisor->is_root_user || ($allowOwnerBypass && $isOwnerSupervisor);

            // Proteksi Maker-Checker: Kasir atau pembuat transaksi dilarang mengesahkan dirinya sendiri
            // kecuali root user atau owner saat allow_owner_bypass aktif
            if (! $canBypassSelf && ($targetSupervisor->id === $transaction->created_by)) {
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

        // 1. Periksa izin Spatie / Cache (menerima transaction.validation_supervision ATAU transaction.void)
        $hasPermission = $this->userHasVoidOrSupervisionPermission($supervisor);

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

    /**
     * Cek apakah user memiliki izin supervisi transaksi atau izin void transaksi secara eksplisit.
     */
    public function userHasVoidOrSupervisionPermission(User $user): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        foreach ([
            PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
            PermissionEnum::TRANSACTION_VOID->value,
        ] as $permission) {
            if ($user->can($permission)) {
                return true;
            }
            if ($user->relationLoaded('permissions') && $user->permissions->contains('name', $permission)) {
                return true;
            }
            if (method_exists($user, 'hasCachedPermission') && $user->hasCachedPermission($permission)) {
                return true;
            }
            try {
                if ($user->hasPermissionTo($permission, 'business')) {
                    return true;
                }
            } catch (\Throwable) {
                // Ignore missing guard permission lookups and continue checking alternatives.
            }
        }

        return false;
    }
}
