<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\User;

use App\Constants\FlashDataVariable;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\User\ResetPasswordRequest;
use App\Models\User;
use App\Notifications\PasswordHasBeenReset;
use App\Services\Auth\RememberTokenService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Response;

class ForgotPasswordController extends Controller
{
    public function __construct(
        protected ActivityLoggerInterface $auditLogger,
        protected RememberTokenService $rememberTokenService
    ) {}

    public function index(Request $request): Response
    {
        return inertia('User/ForgotPassword');
    }

    public function sendEmailReset(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => [
                'required',
                'email',
                Rule::exists('users', 'email')->whereNull('deleted_at'),
            ],
        ]);

        $status = Password::sendResetLink(
            $request->only('email')
        );

        return $status === Password::RESET_LINK_SENT
            ? back()->with([FlashDataVariable::SUCCESS->value => __($status)])
            : back()->withErrors(['email' => __($status)]);
    }

    public function reset(Request $request): Response
    {
        return inertia('User/ResetPassword', [
            'token' => (string) ($request->query('token') ?? ''),
            'email' => (string) ($request->query('email') ?? ''),
        ]);
    }

    public function doReset(ResetPasswordRequest $request): RedirectResponse
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $webUsers = User::query()
                    ->where('email', $user->email)
                    ->whereNotNull('password')
                    ->get();

                $targets = $webUsers->isNotEmpty() ? $webUsers : collect([$user]);

                foreach ($targets as $targetUser) {
                    $targetUser->forceFill([
                        'password' => Hash::make($password),
                    ])->setRememberToken(Str::random(60));

                    $targetUser->save();

                    Cache::forget("auth:user:{$targetUser->id}:info");
                    Cache::forgetPattern("auth:user:{$targetUser->id}:*");
                    $this->rememberTokenService->revokeAll($targetUser, 'business');

                    $this->auditLogger->log(
                        module: AuditModuleEnum::AUTH->value,
                        action: 'auth.password_reset',
                        description: "Pengguna {$targetUser->name} berhasil mengatur ulang kata sandi",
                        subject: $targetUser,
                        causer: $targetUser,
                        businessId: $targetUser->business_id
                    );
                }

                $user->notify(new PasswordHasBeenReset);
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()
                ->route('login')
                ->with(FlashDataVariable::SUCCESS->value, __($status));
        }

        $errorField = match ($status) {
            Password::INVALID_TOKEN => 'token',
            Password::INVALID_USER => 'email',
            default => 'password',
        };

        return back()->withErrors([$errorField => __($status)]);
    }
}
