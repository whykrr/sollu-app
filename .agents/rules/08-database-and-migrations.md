# Rule 08: Skema Database, Migrasi Reversibel & Payment Method

## 1. Immutabilitas Migrasi Berbasis Git Tag (Production Baseline)
- **Locked Migrations:** File migrasi yang sudah masuk dalam Git Tag rilis stabil terakhir bersifat **MUTLAK IMMUTABLE** (dilarang edit `up()`/`down()`, rename, atau hapus — memicu *schema drift* di produksi). File baru di fase *Unreleased* boleh diamandemen sebelum tag berikutnya dipotong.
- **Perubahan Skema Baru:** Wajib via `php artisan make:migration ...` dan lolos MCP `audit_migration_compatibility`.

## 2. Simetri Rollback Mutlak (`up()` vs `down()`) & Backward Compatibility
Setiap migrasi wajib bidirectional dengan urutan terbalik (LIFO):
- `create` $\leftrightarrow$ `dropIfExists` (drop FK anak dahulu); `dropIfExists` $\leftrightarrow$ `create` ulang lengkap semua kolom/index/FK.
- Tambah kolom $\leftrightarrow$ `dropColumn([...])` (dilarang `removeColumn()`); `dropColumn` $\leftrightarrow$ definisikan ulang kolom beserta tipe/nullability/default.
- `renameColumn` $\leftrightarrow$ `renameColumn` balik; `foreign` $\leftrightarrow$ `dropForeign(['col_id'])` sebelum drop kolom.
- **Additive & Expand-and-Contract:** Kolom baru pada tabel aktif wajib `nullable()` atau punya `default(...)` (dilarang `NOT NULL` tanpa default). Pola 3 fase: (1) *Expand* (dual-write/fallback), (2) *Migrate* (DML idempoten), (3) *Contract* (drop struktur lama di rilis berikutnya). Reverse ETL wajib dilakukan di `down()` sebelum drop tabel/kolom baru; bungkus DML dengan `DB::transaction()`.
- **Data Repair & Permission Maintenance:**
  - Dilarang substring matching naif (`str_contains`) pada token pendek (`S`, `M`, `L`) saat memperbaiki varian.
  - Perbaikan data/pivot & pembersihan permission deprecated wajib memakai tabel backup sementara (`*_repair_backup` / `permissions_deprecated_backup`) di `up()`, lalu restore di `down()` (`INSERT INTO ... SELECT ... ON CONFLICT DO NOTHING`) sebelum drop tabel backup.
  - `RolePermissionSeeder` murni idempoten `upsert` `PermissionEnum::cases()` (dilarang `delete`/`truncate`); sinkronisasi role `owner` tenant lama dilakukan via migrasi baru.

## 3. Multi-Database Guard, Verifikasi Rollback & Larangan Seeder
- **PostgreSQL vs SQLite (`RefreshDatabase`):** DDL khusus PostgreSQL (`fullText`, GIN/GiST, partial index) wajib di-guard `if (DB::getDriverName() !== 'sqlite') { ... }` secara simetris pada `up()` dan `down()`.
- **Larangan Seeder di Migrasi:** Dilarang memanggil Production Seeder (`FeatureSeeder`, `RolePermissionSeeder`) di dalam migrasi karena merusak isolasi test `RefreshDatabase`.
- **Verifikasi Wajib:** Jalankan `php artisan migrate && php artisan migrate:rollback --step=1 && php artisan migrate` + `audit_migration_compatibility` + `php artisan test`.

## 4. Standar Payment Method
- **Two-Tier Status:** Global HQ `payment_methods.is_active` (arsip non-destructif) + cabang `outlet_payment_method.is_enabled` (kasir memakai `scopeActiveForOutlet($outletId)`).
- **Proteksi & Urutan Deterministik:** Metode inti (`CASH`) memiliki `is_system = true` (kebal hapus & ubah `type`). Tanpa `sort_order` manual; urutkan via `scopeOrderedByIndustryStandard()`: `CASH (1) -> QRIS (2) -> EDC (3) -> EWALLET (4) -> BANK_TRANSFER (5) -> CUSTOM (6)`, lalu `is_system DESC, name ASC`.
- **Atribut Kasir:** `reference_policy` (`PaymentReferencePolicy`: `optional|mandatory|hidden`, EDC default `mandatory`), `open_cash_drawer` (boolean), `instructions`, `account_number`, `account_name`, `qr_image_path`.
