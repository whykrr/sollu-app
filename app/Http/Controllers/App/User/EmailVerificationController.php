<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\User;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Helpers\SummaryUser;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\EmailVerifiedNotification;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Inertia\Response;

class EmailVerificationController extends Controller
{
    public function notice(Request $request): Response|RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user('business') ?? $request->user();

        if ($user && $user->hasVerifiedEmail()) {
            return redirect()->route('overview');
        }

        return inertia('User/VerifyEmail', [
            'email' => $user?->email,
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user('business') ?? $request->user();
        $user?->refresh();

        return response()->json([
            'verified' => (bool) $user?->hasVerifiedEmail(),
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user('business') ?? $request->user();

        if ($user && $user->hasVerifiedEmail()) {
            return redirect()->route('overview');
        }

        $user?->sendEmailVerificationNotification();

        return back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EMAIL_VERIFICATION_SENT
        );
    }

    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        /** @var User|null $user */
        $user = User::query()->find($id);

        if (! $user || ! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            if (Auth::guard('business')->check()) {
                return redirect()->route('verification.notice')->with(
                    FlashDataVariable::FAILED->value,
                    AuthorizationMessage::EMAIL_VERIFICATION_INVALID
                );
            }

            abort(403, AuthorizationMessage::EMAIL_VERIFICATION_INVALID);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));

            SummaryUser::cacheDelete($user->id);
            Cache::forgetPattern("auth:user:{$user->id}:*");

            $user->notify(new EmailVerifiedNotification);
        }

        /** @var User|null $authenticatedUser */
        $authenticatedUser = Auth::guard('business')->user();

        if ($authenticatedUser && (string) $authenticatedUser->id === (string) $user->id) {
            return redirect()->route('overview')->with(
                FlashDataVariable::SUCCESS->value,
                ResourceMessage::EMAIL_VERIFIED_SUCCESS
            );
        }

        return redirect()->route('login')->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::EMAIL_VERIFIED_LOGIN_PROMPT
        );
    }
}
