<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk Laravel Pulse — {{ config('app.name') }}</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #0f172a;
            color: #e2e8f0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
        }
        .card {
            width: 100%;
            max-width: 400px;
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 12px;
            padding: 2rem;
        }
        .badge {
            display: inline-block;
            font-size: 0.75rem;
            font-weight: 600;
            color: #818cf8;
            background: rgba(99, 102, 241, 0.12);
            padding: 0.25rem 0.625rem;
            border-radius: 9999px;
            margin-bottom: 0.75rem;
        }
        h1 {
            margin: 0 0 0.25rem;
            font-size: 1.25rem;
            font-weight: 700;
            color: #f8fafc;
        }
        .subtitle {
            margin: 0 0 1.5rem;
            font-size: 0.875rem;
            color: #94a3b8;
        }
        .field { margin-bottom: 1rem; }
        label {
            display: block;
            font-size: 0.8125rem;
            font-weight: 500;
            color: #cbd5e1;
            margin-bottom: 0.375rem;
        }
        input[type="email"], input[type="password"] {
            width: 100%;
            padding: 0.625rem 0.75rem;
            background: #0f172a;
            border: 1px solid #334155;
            border-radius: 8px;
            color: #f8fafc;
            font-size: 0.875rem;
            outline: none;
        }
        input[type="email"]:focus, input[type="password"]:focus {
            border-color: #6366f1;
        }
        .remember {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 1.25rem;
            font-size: 0.8125rem;
            color: #94a3b8;
        }
        .error {
            background: rgba(239, 68, 68, 0.12);
            border: 1px solid rgba(239, 68, 68, 0.35);
            color: #fca5a5;
            border-radius: 8px;
            padding: 0.625rem 0.75rem;
            font-size: 0.8125rem;
            margin-bottom: 1rem;
        }
        button[type="submit"] {
            width: 100%;
            padding: 0.6875rem 1rem;
            background: #6366f1;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-size: 0.875rem;
            font-weight: 600;
            cursor: pointer;
        }
        button[type="submit"]:hover { background: #4f46e5; }
    </style>
</head>
<body>
    <div class="card">
        <span class="badge">Monitoring</span>
        <h1>Laravel Pulse</h1>
        <p class="subtitle">Masuk menggunakan akun internal untuk memantau performa aplikasi.</p>

        @if ($errors->any())
            <div class="error">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('pulse.login.attempt') }}">
            @csrf

            <div class="field">
                <label for="email">Email</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="email">
            </div>

            <div class="field">
                <label for="password">Kata Sandi</label>
                <input id="password" type="password" name="password" required autocomplete="current-password">
            </div>

            <label class="remember">
                <input type="checkbox" name="remember" value="1" {{ old('remember') ? 'checked' : '' }}>
                <span>Ingat sesi ini</span>
            </label>

            <button type="submit">Masuk ke Pulse</button>
        </form>
    </div>
</body>
</html>
