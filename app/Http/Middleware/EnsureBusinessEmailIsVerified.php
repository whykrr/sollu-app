<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Constants\AuthorizationMessage;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBusinessEmailIsVerified
{
    /**
     * Handle an incoming request and redirect unverified business users to the email verification gate.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('business') ?? $request->user();

        if ($user instanceof User && ! empty($user->email) && ! $user->hasVerifiedEmail()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => AuthorizationMessage::EMAIL_UNVERIFIED,
                ], 403);
            }

            return redirect()->route('verification.notice');
        }

        return $next($request);
    }
}
