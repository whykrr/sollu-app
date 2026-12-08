# Monitoring Server & Container dengan Beszel (VPS 2 GB RAM / 2 vCPU)

Stack monitoring dijalankan terpisah lewat `docker-compose.monitoring.yml` dengan `name: sollu-monitoring` agar Compose project-nya terisolasi dari `docker-compose.prod.yml` meskipun berada di folder yang sama—sehingga deployment aplikasi (`--remove-orphans`) tidak merestart atau memutus pemantauan server.

> [!NOTE]
> Jika sebelumnya container `beszel` dan `beszel-agent` sudah berjalan di project lama (tanpa `name: sollu-monitoring`), jalankan sekali di VPS sebelum deploy berikutnya:
> ```bash
> docker rm -f beszel beszel-agent && docker compose -f docker-compose.monitoring.yml up -d
> ```

## 1. Menjalankan Beszel di VPS

Pastikan network Docker `sollu-network` sudah tersedia, lalu siapkan file `.env.monitoring`:

```bash
cp .env.monitoring.example .env.monitoring
docker compose -f docker-compose.monitoring.yml up -d beszel
```

> **Akses UI secara aman (tanpa membuka port 8090 ke publik):**
> - **Opsi A (SSH Tunnel):** Jalankan dari laptop Anda:
>   `ssh -L 8090:127.0.0.1:8090 user@ip-vps`
>   lalu buka `http://localhost:8090`.
> - **Opsi B (Nginx Proxy Manager):** Buat Proxy Host ke `http://beszel:8090` (karena `beszel` terhubung ke `sollu-network`) dengan SSL dan proteksi akses.

## 2. Menghubungkan Beszel Agent via Unix Socket

1. Buat akun admin di UI Beszel, lalu klik **Add System**.
2. Pada kolom **Host / IP**, isi dengan path Unix socket:
   `/beszel_socket/beszel.sock`
3. Salin nilai **Public Key** dan **Token** ke file `.env.monitoring`:
   ```dotenv
   KEY="ssh-ed25519 AAAA..."
   TOKEN="your-agent-token"
   ```
4. Jalankan ulang stack monitoring agar `beszel-agent` terhubung:
   ```bash
   docker compose -f docker-compose.monitoring.yml up -d
   ```

Agent akan langsung membaca CPU, RAM host, Swap, Disk, Network, serta pemakaian CPU/RAM per container (`sollu-app`, `sollu-redis`, dll.) secara *read-only* lewat `/var/run/docker.sock`.

## 3. Konfigurasi Notifikasi Discord (`> 80% selama 5 menit`)

Beszel menggunakan format **Shoutrrr** untuk mengirim notifikasi webhook:

1. Ambil URL webhook `DISCORD_SERVER_ALERTS_WEBHOOK_URL` dari `.env.prod`:
   `https://discord.com/api/webhooks/<WEBHOOK_ID>/<TOKEN>`
2. Konversi menjadi format Shoutrrr:
   ```text
   discord://<TOKEN>@<WEBHOOK_ID>
   ```
3. Masuk ke UI Beszel → **Settings → Notifications**, tempel URL Shoutrrr tersebut, lalu klik **Test Notification** untuk memverifikasi pesan masuk ke channel Discord.
4. Pada daftar sistem di dashboard Beszel, klik ikon lonceng (**Alerts**), lalu aktifkan aturan berikut:
   - **CPU Usage**: Threshold `80%`, Duration `5 minutes`
   - **Memory Usage**: Threshold `80%`, Duration `5 minutes`
   - *(Opsional disarankan)*: **Status** (alert jika host/agent offline) dan **Disk Usage** (`80%`).

## 4. Catatan Keamanan Redis & Pulse

- Monitoring resource server dan alert Discord sepenuhnya dijalankan oleh Beszel di luar container Laravel (`server:monitor-resources` sudah dihapus dari Laravel agar tidak ada beban cron ataupun duplikasi alert).
- `pulse:check` dan daemon `pulse:work` dihapus dari `supervisord.conf`; sebagai gantinya `pulse:work --stop-when-empty` dijalankan per menit via Laravel Scheduler dengan batas retensi ingest `PULSE_INGEST_KEEP="1 hour"` agar stream Redis Pulse tidak pernah membebani kuota `128mb` (`noeviction`) milik `sollu-redis` untuk session login dan cache aplikasi.
