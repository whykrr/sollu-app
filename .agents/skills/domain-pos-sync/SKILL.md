---
name: domain-pos-sync
description: >-
  Zero-scan reference for Sollu App Backend POS Sync API V2 (/v2/pos/sync/push & /v2/pos/sync/pull).
  Covers hermetic V2 routing on api.sollu.test, per-operation isolated FIFO push, O(1) idempotency
  (pos_sync_idempotency_keys), authoritative post-mutation inventory balances, offline occurred_at
  timestamp preservation, complete delta pull with server_cursor, and lightweight pos_sync_logs
  with 30-day pruning. Activate whenever working on POS sync endpoints, offline stock reconciliation,
  or POS sync debugging/logs.
---

# Domain Skill: Backend POS Sync Engine V2 (Sollu App)

Panduan cepat (*zero-scan*) untuk kontrak **API V2 Sinkronisasi POS** di `sollu-app`.

## 1. Fast-Path File Map
| Komponen | Lokasi File |
| :--- | :--- |
| Routes V2 | `routes/api/v2.php` (didaftarkan di `routes/api.php` prefix `v2`, middleware `api.version:v2`) |
| Controller | `app/Http/Controllers/API/V2/POS/SyncController.php` |
| FormRequests | `app/Http/Requests/API/V2/POS/PushSyncV2Request.php`, `PullSyncV2Request.php` |
| Push Engine | `app/Services/Pos/SyncV2/PosSyncPushService.php` |
| Pull Engine | `app/Services/Pos/SyncV2/PosSyncPullService.php` |
| Models & Migrasi | `app/Models/Pos/PosSyncIdempotencyKey.php`, `app/Models/Pos/PosSyncLog.php`, `database/migrations/2026_12_05_000100_create_pos_sync_v2_tables.php` |
| Pruning Scheduler | `app/Console/Commands/PrunePosSyncLogsCommand.php` (dijadwalkan di `routes/console.php` `03:15`) |
| Realtime Nudge | `app/Events/Pos/PosCatalogNudgeEvent.php`, `app/Services/Pos/PosNudgeQueueService.php` |
| Feature Tests | `tests/Feature/API/V2/PosSyncV2Test.php` |

## 2. Kontrak Endpoint V2 (Subdomain `http://api.sollu.test`)
- **`POST /v2/pos/sync/push`** (`auth:sanctum`, `pos.device`):
  - Input: `{ batch_id?, app_version?, operations: [{ idempotency_key, type, entity_id, occurred_at, payload }] }` (maks 50 ops/batch).
  - Tipe didukung: `shift.open`, `shift.close`, `shift.cash_log`, `transaction.create`, `transaction.void`.
  - **Idempotensi O(1):** Preload `pos_sync_idempotency_keys` per `(outlet_id, idempotency_key)` dalam 1 query → duplikat mengembalikan `status: 'duplicate'` tanpa potong stok ulang.
  - **Isolasi Per-Operasi:** Setiap operasi berjalan dalam `DB::transaction()` independen; 1 item `rejected` **tidak pernah** me-rollback item valid lain di batch.
  - **Force-Accept & Timestamp Offline:** `transaction.create` meneruskan `occurred_at` sebagai `transaction_date` ke `TransactionService::syncOfflineTransaction()` dan tetap menerima stok minus.
  - **Respon Anti-Drift:** Mengembalikan `results[]` per-item + `updated_inventory_balances[]` (1 query untuk item terdampak) + `server_time`.
- **`GET /v2/pos/sync/pull`** (`auth:sanctum`, `pos.device`):
  - Query: `full=1` atau `cursor=<ISO-8601>&entities=<csv>`.
  - Mode `full`: delegasi ke `MasterDataSyncService::getPayload()` + `server_cursor`.
  - Mode `delta`: delegasi ke `DeltaSyncService::getDelta()` **ditambah** delta `categories`, `payment_methods`, `promos`, `customers`, `employees` + `deletions` + `settings` + `server_cursor`.
- **Backward Compatibility:** Seluruh route `/v1/pos/*` tetap dipertahankan utuh.

## 3. Observability Ringan (`pos_sync_logs`)
- `PosSyncPushService` **HANYA** menulis baris ke `pos_sync_logs` jika `failed_ops > 0` atau `anomaly_count > 0` (stok negatif) — batch normal tanpa error tidak menulis log DB.
- Command `pos:prune-sync-logs --days=30 --idempotency-days=90` berjalan otomatis setiap hari pukul `03:15`.

## 4. Verifikasi Cepat
```bash
php artisan test --compact --filter="PosSyncV2Test|PosTransactionSyncTest"
vendor/bin/pint --dirty
```
