<?php

namespace App\Http\Controllers\App\Settings;

use App\Auth\MultiDeviceSessionGuard;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Helpers\SummaryUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\User\AccountChangePasswordRequest;
use App\Http\Requests\App\User\AccountChangePinRequest;
use App\Http\Requests\App\User\AccountUpdateRequest;
use App\Http\Requests\App\User\ChangePhotoRequest;
use App\Models\User;
use App\Models\UserRememberToken;
use App\Services\Auth\RememberTokenService;
use App\Services\Core\ImageOptimizerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function __construct(
        protected ActivityLoggerInterface $auditLogger,
        protected ImageOptimizerService $imageOptimizerService,
        protected RememberTokenService $rememberTokenService
    ) {}

    public function index(Request $req)
    {
        $user = User::find(Auth::id());
        $guard = Auth::guard('business');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        return inertia('Settings/Account/Detail', [
            'profile' => $user,
            'devices' => $this->rememberTokenService->listActiveDevices($user, 'business', $currentTokenId),
        ]);
    }

    public function save(AccountUpdateRequest $req)
    {
        $user = Auth::user();
        $before = [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
        ];

        /**
         * @var User
         */
        $user->name = $req->validated('name');
        $user->email = $req->validated('email');
        $user->phone = $req->validated('phone');
        $user->save();

        Cache::delete("auth:user:{$user->id}:info");
        SummaryUser::cacheDelete($user->id);

        $this->auditLogger->log(
            module: AuditModuleEnum::AUTH->value,
            action: 'account.profile_updated',
            description: 'Memperbarui informasi profil akun',
            subject: $user,
            causer: $user,
            properties: [
                'old' => $before,
                'new' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                ],
            ]
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function changePassword(AccountChangePasswordRequest $req)
    {
        $user = User::find(Auth::id());

        // check current password
        if (! password_verify($req->validated('current_password'), $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi saat ini tidak valid!',
            ]);
        }

        /**
         * @var User
         */
        $user->password = $req->validated('new_password');
        $user->save();

        Cache::forget("auth:user:{$user->id}:info");
        SummaryUser::cacheDelete($user->id);

        $guard = Auth::guard('business');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        $this->rememberTokenService->revokeAllExcept($user, 'business', $currentTokenId);

        if ($guard instanceof MultiDeviceSessionGuard) {
            $guard->refreshCurrentDeviceRememberCookie($user);
        }

        $this->auditLogger->log(
            module: AuditModuleEnum::AUTH->value,
            action: 'account.password_changed',
            description: 'Mengubah kata sandi akun dan mencabut sesi perangkat lain',
            subject: $user,
            causer: $user
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Kata sandi berhasil diperbarui dan sesi di perangkat lain telah dikeluarkan.'
        );
    }

    public function changePin(AccountChangePinRequest $req)
    {
        /** @var User $user */
        $user = User::find(Auth::id());

        $user->pin = Hash::make($req->validated('pin'));
        $user->save();

        SummaryUser::cacheDelete($user->id);
        Cache::delete("auth:user:{$user->id}:info");
        Cache::forgetPattern('pos:outlet:*:employees');

        $this->auditLogger->log(
            module: AuditModuleEnum::AUTH->value,
            action: 'account.pin_updated',
            description: 'Memperbarui PIN kasir akun',
            subject: $user,
            causer: $user
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'PIN kasir berhasil diperbarui.'
        );
    }

    public function savePhoto(ChangePhotoRequest $request)
    {
        $user = User::find(Auth::id());

        $oldPhoto = $user->photo;
        $path = $this->imageOptimizerService->optimizeAndStore(
            $request->file('photo'),
            'user/photo',
            'avatar'
        );

        $this->imageOptimizerService->delete($oldPhoto);

        $user->photo = $path;
        $user->save();

        Cache::delete("auth:user:{$user->id}:info");
        SummaryUser::cacheDelete($user->id);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function removePhoto(Request $req)
    {
        $user = User::find(Auth::id());

        $this->imageOptimizerService->delete($user->photo);

        $user->photo = null;
        $user->save();

        Cache::delete("auth:user:{$user->id}:info");
        SummaryUser::cacheDelete($user->id);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::DELETE_SUCCESS
        );
    }

    public function revokeDevice(Request $req, string $tokenId): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::guard('business')->user();
        $guard = Auth::guard('business');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        if ($currentTokenId !== null && $currentTokenId === $tokenId) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Untuk keluar dari perangkat yang sedang digunakan, silakan gunakan tombol Keluar.'
            );
        }

        /** @var UserRememberToken|null $token */
        $token = UserRememberToken::query()
            ->where('id', $tokenId)
            ->forOwner($user, 'business')
            ->whereNull('revoked_at')
            ->first();

        if (! $token) {
            abort(404, 'Perangkat tidak ditemukan.');
        }

        $this->rememberTokenService->revokeToken($token);

        $this->auditLogger->log(
            module: AuditModuleEnum::AUTH->value,
            action: 'auth.device_revoked',
            description: "Mencabut sesi perangkat {$token->device_name}",
            subject: $user,
            causer: $user,
            properties: [
                'token_id' => $token->id,
                'device_name' => $token->device_name,
                'ip_address' => $token->ip_address,
            ]
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            "Perangkat {$token->device_name} berhasil dikeluarkan."
        );
    }

    public function revokeOtherDevices(Request $req): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::guard('business')->user();
        $guard = Auth::guard('business');
        $currentTokenId = $guard instanceof MultiDeviceSessionGuard
            ? $guard->getCurrentRememberTokenId()
            : null;

        $revokedCount = $this->rememberTokenService->revokeAllExcept($user, 'business', $currentTokenId);

        if ($guard instanceof MultiDeviceSessionGuard) {
            $guard->bumpCurrentSessionIssuedAt((string) $user->id);
        }

        $this->auditLogger->log(
            module: AuditModuleEnum::AUTH->value,
            action: 'auth.other_devices_revoked',
            description: 'Mengeluarkan semua sesi di perangkat lain',
            subject: $user,
            causer: $user,
            properties: [
                'revoked_count' => $revokedCount,
            ]
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Semua sesi di perangkat lain berhasil dikeluarkan.'
        );
    }
}
