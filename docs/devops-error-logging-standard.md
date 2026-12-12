# Standar DevOps: Production Error Tracking & Logging (Sollu)

Dokumen ini merangkum standar operasional dan arsitektur tracking error log di production untuk ekosistem **Sollu** (`sollu-app` & `sollu-pos-client`), dirancang agar **ringan di server** (0 MB RAM tambahan untuk log aggregator di VPS) namun memberikan visibilitas penuh bagi **User** dan **Developer**.

---

## 1. Konteks Infrastruktur Saat Ini

Berdasarkan konfigurasi production di [docker-compose.prod.yml](../docker-compose.prod.yml), [docker-compose.monitoring.yml](../docker-compose.monitoring.yml), dan [supervisord.conf](../docker/supervisord.conf):

| Komponen | Alokasi Memori | Kondisi Logging Saat Ini |
| :--- | :--- | :--- |
| `sollu-app` (PHP-FPM, Nginx, Queue, Reverb, Cron) | `1200m` (`memswap: 2400m`) | `php-fpm`, `nginx`, `cron` ke `/dev/stdout` & `/dev/stderr` (Docker `json-file` 10MB × 3). `queue-*` dan `reverb` ke `storage/logs/*.log` (10MB × 3). |
| `sollu-redis` & `sollu-redis-cache` | `128m` + `128m` | Docker `json-file` 10MB × 3. |
| `beszel` & `beszel-agent` | `64m` + `48m` | Monitoring resource container (CPU/RAM/Disk), bukan log/exception tracker. |
| Volume Persisten | `sollu-storage-private`, `sollu-storage-public` | `storage/logs` belum di-mount ke volume persisten (hilang setiap redeploy container). |

Karena budget RAM container terbatas (`1200m`), menjalankan stack log self-hosted seperti Grafana+Loki+Alloy (~250–400 MB) atau GlitchTip (~300–500 MB) di VPS yang sama berisiko memicu OOM pada PHP-FPM atau Queue Worker.

---

## 2. Arsitektur Standar: Hybrid Ringan (0 MB RAM Tambahan)

```mermaid
flowchart LR
    User["User / POS Client"] -->|"HTTP Request + X-Trace-Id"| Nginx["Nginx / PHP-FPM"]
    Nginx -->|"Response + X-Trace-Id / Error Ref"| User
    Nginx -->|"Unhandled / 5xx Exception"| Handler["ExceptionHandler + LogTraceContextProcessor"]
    Queue["Queue Worker / Reverb"] -->|"Failed Job / Exception"| Handler

    Handler -->|"1. Async / Shutdown (Non-Blocking)"| Sentry["Sentry Free Tier (SaaS)"]
    Handler -->|"2. Structured JSON (Level >= warning)"| Stderr["stderr / daily JSON (10MB x 3)"]
    Handler -->|"3. Queued + Rate-Limited (5xx / Critical)"| Discord["Discord Webhook Alert"]
```

### Tiga Pilar Utama
1. **Sentry Free Tier (Primary Exception & Stack Trace Store)**
   - Menampung seluruh unhandled exception, stack trace lengkap, breadcrumbs, dan konteks tenant (`business_id`, `outlet_id`, `user_id`, `trace_id`) di luar VPS (**0 MB RAM tambahan**).
2. **Structured JSON Log (`stderr` + `json_daily`)**
   - Menggunakan [LogTraceContextProcessor.php](../app/Logging/Processors/LogTraceContextProcessor.php) pada channel `stderr` / `json_daily` di [logging.php](../config/logging.php) agar log container (`docker logs`) dan file log terstruktur JSON serta mudah di-grep berdasarkan `trace_id`.
3. **Discord Critical Alert (Real-time Push Notification)**
   - Memanfaatkan channel `discord` / [DiscordWebhookService.php](../app/Services/Discord/DiscordWebhookService.php) hanya untuk alert **critical/5xx** yang sudah di-deduplikasi, bukan sebagai tempat pembuangan semua log.

---

## 3. Korelasi Error: `Trace ID` untuk User & Developer

Agar keluhan user (*"aplikasi error saat simpan transaksi"*) bisa langsung ditemukan developer dalam hitungan detik:

1. **Propagasi `X-Trace-Id` per Request / Job:**
   - **HTTP Inbound:** Jika request membawa header `X-Trace-Id` (misalnya dari `sollu-pos-client` atau reverse proxy), `LogTraceContextProcessor::setTraceId()` menggunakannya; jika tidak, generate UUID baru di awal request.
   - **HTTP Outbound:** Middleware selalu menyisipkan header `X-Trace-Id` pada setiap HTTP response (sukses maupun error).
   - **Queue Worker Isolation:** `LogTraceContextProcessor::resetTraceId()` **wajib** dipanggil di event `JobProcessing` / `JobProcessed` / `JobFailed` agar `trace_id` antar-job tidak bocor karena worker berjalan long-lived (`--max-jobs=500`).
2. **Visibilitas ke End-User:**
   - **Web App (Inertia / Blade):** Saat terjadi error 500 atau kegagalan tak terduga di production, tampilkan pesan ramah user disertai **Kode Referensi Error (`trace_id`)** (misal: *"Terjadi gangguan sistem. Kode Referensi: `8f3c1a2b-...`"*).
   - **JSON API (`api.sollu.test`):** Error response (`500`, `503`, dll.) menyertakan field `trace_id` di payload JSON selain header `X-Trace-Id`.
   - **POS Client (`sollu-pos-client`):** Saat mengirim error via `ErrorLoggingService` (`/v1/pos/logs/error`) atau menampilkan dialog error ke kasir, sertakan `trace_id` dari response API atau UUID lokal agar bisa dicocokkan dengan log backend.

---

## 4. Standar Performa & Non-Blocking (Tidak Membebani Server)

| Aspek | Standar Production | Alasan |
| :--- | :--- | :--- |
| **Log Level (`LOG_LEVEL`)** | `warning` atau `error` (bukan `debug`) | Menghindari I/O disk & CPU berlebih dari log `info`/`debug` di traffic tinggi. |
| **Sentry Sampling** | `errors: 100%`, `traces_sample_rate <= 0.1` (10%), `profiles_sample_rate: 0` | Menghemat kuota free tier & mencegah overhead CPU/network pada setiap request normal. |
| **Pengiriman Sentry** | Non-blocking / post-response (`app()->terminating()` atau async transport dengan timeout ketat <= 2 detik) | Keterlambatan jaringan ke `sentry.io` tidak boleh memperlambat response ke user. |
| **Discord Alerting** | **Wajib lewat Queue** + **Rate-Limit / Deduplikasi** (misal 1 alert per fingerprint exception tiap 5–10 menit via Redis cache lock) | Mencegah HTTP timeout ke Discord memblokir PHP-FPM dan mencegah banjir spam saat terjadi spike error. |
| **Error yang Diabaikan (Ignore List)** | Jangan kirim ke Sentry/Discord: `401`, `403`, `404`, `419` (CSRF expired), `422` (`ValidationException`), `429` (`ThrottleRequestsException`) | Error validasi/auth normal bukan bug server dan akan menghabiskan kuota event Sentry. |
| **Telescope** | **Dilarang aktif di production** (tetap `dont-discover` & `require-dev`) | Telescope menulis ribuan baris query/request ke database dan sangat membebani I/O & storage. |
| **Laravel Pulse** | Tetap gunakan `ingest.driver = redis` dengan pruning otomatis (`Pulse::trim()` + `PULSE_STORAGE_KEEP`) | Sudah ringan dan terjadwal di `routes/console.php`. |

---

## 5. Standar Keamanan (PII Scrubbing) & Retensi Disk

### A. Strict PII & Secret Scrubbing
Sebelum event dikirim ke Sentry, Discord, atau ditulis ke log JSON, field berikut **wajib di-redact (`[REDACTED]`)**:
- Kredensial & Auth: `password`, `password_confirmation`, `current_password`, `pin`, `token`, `access_token`, `refresh_token`, `authorization`, `cookie`, `x-xsrf-token`.
- Kunci Pembayaran / Integrasi: `server_key`, `client_key`, `webhook_secret`, `signature_key` (Midtrans, dll.).
- **Context Aman yang Dipertahankan:** `trace_id`, `environment`, `runtime`, `route`, `method`, `url` (tanpa query string sensitif), `user_id`, `business_id`, `outlet_id`.

### B. Rotasi & Retensi Log (Anti Disk Full)
1. **Docker Container Logs:** Pertahankan konfigurasi `json-file` dengan `max-size: "10m"` dan `max-file: "3"` di semua service (maksimal 30 MB per container).
2. **Supervisor Worker Logs:** Pertahankan `maxbytes=10MB` dan `backups=3` di [supervisord.conf](../docker/supervisord.conf).
3. **Laravel Daily Logs:** Gunakan `LOG_DAILY_DAYS=7` (atau maksimal `14`), dan jika ingin log tetap bertahan setelah redeploy container, mount volume khusus `/var/www/html/storage/logs` pada `docker-compose.prod.yml`.
4. **Laravel Pulse:** Pertahankan retensi via `PULSE_STORAGE_KEEP="14 days"` (atau `"7 days"` jika disk VPS terbatas) yang diproses otomatis oleh `Pulse::trim()` / `pulse:work`.

---

## 6. Checklist Kesiapan Production (Runbook Singkat)

- [ ] `.env` production: `APP_DEBUG=false`, `LOG_LEVEL=warning` (atau `error`), `LOG_STACK=stderr,daily` (atau `json_daily`).
- [ ] Sentry DSN terpasang di `.env` production dengan `traces_sample_rate <= 0.1` dan `send_default_pii = false` + scrubber aktif.
- [ ] `X-Trace-Id` dikembalikan di HTTP response & UI error page/toast menampilkan Kode Referensi Error.
- [ ] `LogTraceContextProcessor::resetTraceId()` dipanggil pada setiap siklus Queue Worker.
- [ ] Alert Discord hanya aktif untuk `error`/`critical` (5xx & failed jobs) melalui Queue dengan deduplikasi Redis lock.
