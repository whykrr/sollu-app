<?php

namespace App\Http\Middleware;

use App\Auth\MultiDeviceSessionGuard;
use App\Services\Auth\RememberTokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePulse
{
    public function __construct(
        protected RememberTokenService $rememberTokenService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('pulse');

        if (! $guard->check()) {
            return redirect()->guest(route('pulse.login'));
        }

        if ($guard instanceof MultiDeviceSessionGuard) {
            $isRevoked = $this->rememberTokenService->isSessionRevoked(
                'pulse',
                (string) $guard->id(),
                $guard->getCurrentRememberTokenId(),
                $guard->getCurrentSessionIssuedAt()
            );

            if ($isRevoked) {
                $guard->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()
                    ->route('pulse.login')
                    ->withErrors(['email' => EnsureDeviceSessionIsValid::REVOKED_MESSAGE]);
            }
        }

        return $next($request);
    }
}
