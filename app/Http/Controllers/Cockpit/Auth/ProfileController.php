<?php

namespace App\Http\Controllers\Cockpit\Auth;

use App\Auth\MultiDeviceSessionGuard;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cockpit\Auth\ProfilePasswordUpdateRequest;
use App\Http\Requests\Cockpit\Auth\ProfileUpdateRequest;
use App\Models\CockpitUser;
use App\Models\UserRememberToken;
use App\Services\Auth\RememberTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function __construct(
        protected RememberTokenService $rememberTokenService
    ) {}

    /**
     * Update the authenticated cockpit user's profile name.
     */
    public function updateProfile(ProfileUpdateRequest $request)
    {
        /** @var CockpitUser $user */
        $user = Auth::guard('cockpit')->user();

        $user->update([
            'name' => $request->validated('name'),
        ]);

        Cache::forget("auth:user:{$user->id}:info");

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    /**
     * Update the authenticated cockpit user's password.
     */
    public function updatePassword(ProfilePasswordUpdateRequest $request)
    {
        /** @var CockpitUser $user */
        $user = Auth::guard('cockpit')->user();

        if (! Hash::check($request->validated('current_password'), $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi saat ini tidak valid!',
            ]);
        }

        $user->update([
            'password' => Hash::make($request->validated('new_password')),
        ]);

        Cache::forget("auth:user:{$user->id}:info");

        $guard = Auth::guard('cockpit');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        $this->rememberTokenService->revokeAllExcept($user, 'cockpit', $currentTokenId);

        if ($guard instanceof MultiDeviceSessionGuard) {
            $guard->refreshCurrentDeviceRememberCookie($user);
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Kata sandi berhasil diperbarui dan sesi di perangkat lain telah dikeluarkan.'
        );
    }

    /**
     * List active remembered devices for the authenticated cockpit user.
     */
    public function devices(Request $request): JsonResponse
    {
        /** @var CockpitUser $user */
        $user = Auth::guard('cockpit')->user();
        $guard = Auth::guard('cockpit');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        return response()->json([
            'devices' => $this->rememberTokenService->listActiveDevices($user, 'cockpit', $currentTokenId),
        ]);
    }

    /**
     * Revoke a specific remembered device belonging to the authenticated cockpit user.
     */
    public function revokeDevice(Request $request, string $tokenId): JsonResponse
    {
        /** @var CockpitUser $user */
        $user = Auth::guard('cockpit')->user();
        $guard = Auth::guard('cockpit');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        if ($currentTokenId !== null && $currentTokenId === $tokenId) {
            return response()->json([
                'message' => 'Untuk keluar dari perangkat yang sedang digunakan, silakan gunakan tombol Keluar.',
            ], 422);
        }

        /** @var UserRememberToken|null $token */
        $token = UserRememberToken::query()
            ->where('id', $tokenId)
            ->forOwner($user, 'cockpit')
            ->whereNull('revoked_at')
            ->first();

        if (! $token) {
            return response()->json([
                'message' => 'Perangkat tidak ditemukan.',
            ], 404);
        }

        $this->rememberTokenService->revokeToken($token);

        return response()->json([
            'message' => "Perangkat {$token->device_name} berhasil dikeluarkan.",
        ]);
    }

    /**
     * Revoke all other active sessions and remembered devices for the authenticated cockpit user.
     */
    public function revokeOtherDevices(Request $request): JsonResponse
    {
        /** @var CockpitUser $user */
        $user = Auth::guard('cockpit')->user();
        $guard = Auth::guard('cockpit');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        $revokedCount = $this->rememberTokenService->revokeAllExcept($user, 'cockpit', $currentTokenId);

        if ($guard instanceof MultiDeviceSessionGuard) {
            $guard->bumpCurrentSessionIssuedAt((string) $user->id);
        }

        return response()->json([
            'message' => 'Semua sesi di perangkat lain berhasil dikeluarkan.',
            'revoked_count' => $revokedCount,
        ]);
    }
}
