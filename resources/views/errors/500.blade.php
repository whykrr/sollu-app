@php
    $traceId = \App\Logging\Processors\LogTraceContextProcessor::getTraceId();
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gangguan Sistem (500) - Sollu</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background-color: #f8fafc;
            color: #0f172a;
            min-height: 100svh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
        }
        .card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 1rem;
            max-width: 480px;
            width: 100%;
            padding: 2rem;
            text-align: center;
        }
        .badge {
            display: inline-block;
            background: #fef2f2;
            color: #dc2626;
            border: 1px solid #fecaca;
            font-size: 0.75rem;
            font-weight: 700;
            padding: 0.25rem 0.75rem;
            border-radius: 9999px;
            margin-bottom: 1rem;
        }
        h1 { font-size: 1.25rem; font-weight: 700; margin-bottom: 0.5rem; }
        p { font-size: 0.9375rem; color: #475569; line-height: 1.6; margin-bottom: 1.5rem; }
        .trace-box {
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 0.5rem;
            padding: 0.75rem 1rem;
            margin-bottom: 1.5rem;
            text-align: left;
        }
        .trace-label {
            font-size: 0.75rem;
            font-weight: 600;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 0.25rem;
        }
        .trace-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
        }
        .trace-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.8125rem;
            color: #0f172a;
            word-break: break-all;
        }
        .btn-copy {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 0.375rem;
            padding: 0.25rem 0.625rem;
            font-size: 0.75rem;
            font-weight: 600;
            color: #334155;
            cursor: pointer;
            flex-shrink: 0;
        }
        .btn-copy:hover { background: #e2e8f0; }
        .actions { display: flex; gap: 0.75rem; justify-content: center; }
        .btn {
            display: inline-block;
            padding: 0.625rem 1.25rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
        }
        .btn-primary { background: #0f172a; color: #ffffff; }
        .btn-secondary { background: #ffffff; color: #0f172a; border-color: #cbd5e1; }
    </style>
</head>
<body>
    <div class="card">
        <span class="badge">Error 500</span>
        <h1>Terjadi Gangguan pada Sistem</h1>
        <p>
            Maaf, permintaan Anda tidak dapat diproses saat ini. Tim teknis kami telah menerima laporan otomatis.
            Jika masalah berlanjut, silakan kirimkan <strong>Kode Referensi Error</strong> di bawah ini ke tim dukungan.
        </p>

        <div class="trace-box">
            <div class="trace-label">Kode Referensi Error</div>
            <div class="trace-row">
                <code class="trace-code" id="trace-id">{{ $traceId }}</code>
                <button type="button" class="btn-copy" onclick="copyTraceId(this)">Salin</button>
            </div>
        </div>

        <div class="actions">
            <a href="javascript:history.back()" class="btn btn-secondary">Kembali</a>
            <a href="/" class="btn btn-primary">Ke Beranda</a>
        </div>
    </div>

    <script>
        function copyTraceId(btn) {
            const text = document.getElementById('trace-id').innerText;
            if (navigator.clipboard) {
                navigator.clipboard.writeText(text).then(() => {
                    btn.innerText = 'Tersalin';
                    setTimeout(() => { btn.innerText = 'Salin'; }, 2000);
                });
            }
        }
    </script>
</body>
</html>
