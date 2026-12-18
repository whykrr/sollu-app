<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Enums\PermissionEnum;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\User;
use App\Services\App\Inventory\InventorySodService;
use App\Services\Auth\UserPermissionCacheService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosSupervisorAuthService
{
    public function __construct(
        private readonly UserPermissionCacheService $permissionCacheService,
        private readonly InventorySodService $inventorySodService,
    ) {}

    /**
     * Resolve a user belonging to the outlet's business and assigned to the outlet (or root user).
     * Prevents cross-tenant / cross-outlet actor spoofing from POS offline payloads.
     */
    public function resolveOutletUser(Outlet $outlet, mixed $candidate): ?User
    {
        if (! is_string($candidate) || ! Str::isUuid($candidate)) {
            return null;
        }

        return User::query()
            ->where('id', $candidate)
            ->where('business_id', $outlet->business_id)
            ->where(function ($query) use ($outlet): void {
                $query->where('is_root_user', true)
                    ->orWhereHas('outlets', fn ($oq) => $oq->where('outlets.id', $outlet->id));
            })
            ->first();
    }

    /**
     * Build the deterministic canonical message for device-bound HMAC-SHA256 supervisor proof.
     */
    public function buildProofMessage(
        string $outletDeviceId,
        string $action,
        string $entityId,
        string $supervisorId,
        string $authorizedAtIso,
    ): string {
        return implode('|', [
            $outletDeviceId,
            $action,
            $entityId,
            $supervisorId,
            $authorizedAtIso,
        ]);
    }

    /**
     * Generate a device-bound HMAC-SHA256 proof matching the Flutter client helper.
     */
    public function generateProof(
        string $hardwareFingerprint,
        string $outletDeviceId,
        string $action,
        string $entityId,
        string $supervisorId,
        string $authorizedAtIso,
    ): string {
        $message = $this->buildProofMessage(
            outletDeviceId: $outletDeviceId,
            action: $action,
            entityId: $entityId,
            supervisorId: $supervisorId,
            authorizedAtIso: $authorizedAtIso,
        );

        return hash_hmac('sha256', $message, $hardwareFingerprint);
    }

    /**
     * Verify supervisor identity, outlet membership, permission, Maker-Checker SoD,
     * and dual-mode proof (Zero-Plaintext HMAC-SHA256 preferred, legacy BCrypt PIN fallback).
     *
     * @param  array<string, mixed>  $authPayload
     *
     * @throws ValidationException
     */
    public function verifySupervisorAuthorization(
        OutletDevice $device,
        ?User $supervisor,
        string $action,
        string $entityId,
        array $authPayload,
        ?string $excludeActorId = null,
        ?string $requiredPermission = null,
        bool $allowOwnerBypass = true,
    ): User {
        if ($supervisor === null) {
            throw ValidationException::withMessages([
                'supervisor' => 'Otorisasi supervisor wajib disertakan untuk tindakan ini.',
            ]);
        }

        $outlet = $device->outlet;
        $business = $outlet->business;

        // 1. Strict business & outlet membership guard
        $belongsToOutlet = $supervisor->business_id === $outlet->business_id
            && (
                $supervisor->is_root_user
                || $supervisor->outlets()->where('outlets.id', $outlet->id)->exists()
            );

        if (! $belongsToOutlet) {
            throw ValidationException::withMessages([
                'supervisor' => 'Supervisor tidak terdaftar pada outlet ini.',
            ]);
        }

        // 2. Permission check (root bypasses; owner bypasses when allowed)
        $isOwner = $business ? $this->inventorySodService->isOwnerCandidate($business, $supervisor) : false;
        if (! $supervisor->is_root_user && ! ($allowOwnerBypass && $isOwner)) {
            $permissions = $this->permissionCacheService->getPermissions($supervisor, $outlet->business_id);
            $hasSupervision = $this->permissionsMatch($permissions, PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value)
                || ($requiredPermission !== null && $this->permissionsMatch($permissions, $requiredPermission));

            if (! $hasSupervision) {
                throw ValidationException::withMessages([
                    'supervisor' => 'Pengguna tidak memiliki izin supervisi untuk tindakan ini.',
                ]);
            }
        }

        // 3. Maker-Checker SoD guard
        if ($excludeActorId !== null && $supervisor->id === $excludeActorId) {
            if (! $supervisor->is_root_user && ! ($allowOwnerBypass && $isOwner)) {
                throw ValidationException::withMessages([
                    'supervisor' => 'Pelanggaran SoD: Anda tidak dapat menyetujui atau mengotorisasi tindakan Anda sendiri.',
                ]);
            }
        }

        // 4. Dual-mode proof verification:
        //    Primary: Zero-Plaintext device-bound HMAC-SHA256
        //    Fallback: Legacy plaintext supervisor_pin verified against BCrypt hash
        $proof = isset($authPayload['supervisor_auth_proof']) ? trim((string) $authPayload['supervisor_auth_proof']) : '';
        $authorizedAt = isset($authPayload['supervisor_authorized_at']) ? trim((string) $authPayload['supervisor_authorized_at']) : '';

        if ($proof !== '' && $authorizedAt !== '') {
            $fingerprint = (string) ($device->hardware_fingerprint ?? '');
            if ($fingerprint === '') {
                throw ValidationException::withMessages([
                    'supervisor_auth_proof' => 'Signature perangkat tidak tersedia untuk verifikasi bukti otorisasi.',
                ]);
            }

            $expected = $this->generateProof(
                hardwareFingerprint: $fingerprint,
                outletDeviceId: (string) $device->id,
                action: $action,
                entityId: $entityId,
                supervisorId: (string) $supervisor->id,
                authorizedAtIso: $authorizedAt,
            );

            if (! hash_equals($expected, strtolower($proof))) {
                throw ValidationException::withMessages([
                    'supervisor_auth_proof' => 'Bukti otorisasi supervisor tidak valid.',
                ]);
            }

            return $supervisor;
        }

        $legacyPin = isset($authPayload['supervisor_pin']) ? (string) $authPayload['supervisor_pin'] : '';
        if ($legacyPin !== '' && ! empty($supervisor->pin) && Hash::check($legacyPin, (string) $supervisor->pin)) {
            return $supervisor;
        }

        throw ValidationException::withMessages([
            'supervisor_auth_proof' => 'Bukti otorisasi atau PIN supervisor tidak valid.',
        ]);
    }

    /**
     * Check whether a user has a specific permission in the business context (with wildcard handling).
     */
    public function userHasPermission(User $user, string $permission, string $businessId): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        $permissions = $this->permissionCacheService->getPermissions($user, $businessId);

        return $this->permissionsMatch($permissions, $permission);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function permissionsMatch(array $permissions, string $required): bool
    {
        if (in_array('*', $permissions, true) || in_array('all', $permissions, true) || in_array($required, $permissions, true)) {
            return true;
        }

        $prefix = explode('.', $required)[0] ?? '';

        return $prefix !== '' && in_array($prefix.'.*', $permissions, true);
    }
}
