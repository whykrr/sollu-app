<?php

namespace App\Http\Controllers\Pulse;

use App\Http\Controllers\Controller;
use App\Models\CockpitUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class PulseAuthController extends Controller
{
    public function showLoginForm(): View|RedirectResponse
    {
        if (Auth::guard('pulse')->check()) {
            return redirect('/'.ltrim((string) config('pulse.path', 'pulse'), '/'));
        }

        return view('pulse.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');

        if (! Auth::guard('pulse')->attempt($credentials, $remember)) {
            return back()
                ->withErrors(['email' => 'Email atau kata sandi tidak valid.'])
                ->onlyInput('email');
        }

        $user = Auth::guard('pulse')->user();

        if (! $user instanceof CockpitUser || $user->status !== 'active' || ! $this->isEmailAllowed($user->email)) {
            Auth::guard('pulse')->logout();

            return back()
                ->withErrors(['email' => 'Akun Anda tidak memiliki akses ke Laravel Pulse.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->intended('/'.ltrim((string) config('pulse.path', 'pulse'), '/'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('pulse')->logout();
        $request->session()->regenerateToken();

        return redirect()->route('pulse.login');
    }

    private function isEmailAllowed(string $email): bool
    {
        $allowedEmails = array_filter(array_map('trim', explode(',', (string) env('PULSE_ALLOWED_EMAILS', ''))));

        if (empty($allowedEmails)) {
            return true;
        }

        return in_array($email, $allowedEmails, true);
    }
}
