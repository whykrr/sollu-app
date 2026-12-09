<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePulse
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('pulse')->check()) {
            return redirect()->guest(route('pulse.login'));
        }

        return $next($request);
    }
}
