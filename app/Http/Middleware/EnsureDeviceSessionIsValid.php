<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\MultiDeviceSessionGuard;
use App\Constants\FlashDataVariable;
use App\Services\Auth\RememberTokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureDeviceSessionIsValid
{
    public const string REVOKED_MESSAGE = 'Sesi Anda telah berakhir atau dicabut dari perangkat lain. Silakan masuk kembali.';

    public function __construct(
        protected RememberTokenService $rememberTokenService
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$guards): Response
    {
        if ($request->session()->has('impersonated_by')) {
            return $next($request);
        }

        $guards = empty($guards) ? [(string) config('auth.defaults.guard', 'business')] : $guards;

        foreach ($guards as $guardName) {
            $guard = Auth::guard($guardName);

            if (! $guard instanceof MultiDeviceSessionGuard || ! $guard->check()) {
                continue;
            }

            $userId = (string) $guard->id();
            $tokenId = $guard->getCurrentRememberTokenId();
            $issuedAt = $guard->getCurrentSessionIssuedAt();

            if ($this->rememberTokenService->isSessionRevoked($guardName, $userId, $tokenId, $issuedAt)) {
                $guard->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                    return response()->json([
                        'message' => self::REVOKED_MESSAGE,
                    ], 401);
                }

                $loginRoute = match ($guardName) {
                    'cockpit' => 'cockpit.login',
                    'pulse' => 'pulse.login',
                    default => 'login',
                };

                return redirect()
                    ->route($loginRoute)
                    ->with(FlashDataVariable::FAILED->value, self::REVOKED_MESSAGE);
            }
        }

        return $next($request);
    }
}
