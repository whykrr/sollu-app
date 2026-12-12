# Rule 05: Standar Kode Backend & Rekayasa Laravel

## 1. PHP 8.3 & Laravel 12 Standards
- **Sintaks:** Kurung kurawal `{}` wajib pada seluruh `if`/`foreach`/`while`; constructor promotion (`protected readonly`); explicit parameter & return types; multiline method chaining (`> 1` call wajib baris baru per method); formatting via `vendor/bin/pint --dirty`.
- **Same-Namespace Model Import Guard:** Dilarang menyisipkan `use App\Models\{Class};` keliru untuk relasi yang berada di namespace modul yang sama (mis. `App\Models\Sales\Transaction` tidak boleh `use App\Models\Shift;` karena menimpa `App\Models\Sales\Shift`).
- **Anti-Trap Boolean & Collection:**
  - Wajib `filter_var($setting->value ?? false, FILTER_VALIDATE_BOOLEAN)`; dilarang `(bool) $value` karena `(bool) "false"` bernilai `true`.
  - Dilarang `$colA->keyBy('key')->merge($colB->keyBy('key'))` jika string/numeric key wajib terjaga; gunakan loop `$map->put((string) $key, $item)` atau `replace()`.
- **Model & Security:** Primary key UUIDv7 (`HasUuids`, `Str::uuid()`); definisikan casts via method `casts(): array` (bukan `$casts`); batasi eager load dengan `->limit()`; tolak `.svg` pada upload gambar; saat ubah kolom di migrasi ulangi seluruh atribut kolom lama; daftarkan middleware/exception di `bootstrap/app.php`.

## 2. API, JsonResource & Thin Controller
- **Payload & Resource:** Payload `snake_case`; cast angka/harga/qty ke `(float)` / `(int)`. **Dilarang `parent::toArray($request)`** pada `JsonResource` — definisikan DTO array eksplisit.
- **Thin Controller & Redirect:** Controller hanya handle HTTP request, otorisasi, panggil Service, dan return response (pakai `App\Constants\ResourceMessage` / `FlashDataVariable`). Untuk `store()`/`update()` drawer wajib `redirect()->back(fallback: route(...))` agar query filter tidak hilang.
- **Dual-Response Quick-Create:** `store()` yang melayani Inertia + AJAX dropdown wajib memakai `App\Http\Controllers\Concerns\RespondsWithQuickCreate` (`quickCreateSuccessResponse()` / `quickCreateErrorResponse()`).

## 3. API Versioning & Consultation Gate
- **URI & Header:** Publik API wajib `/v{MAJOR}/{MODULE}/{RESOURCE}` (mis. `/v1/pos/transactions`) dan header `X-API-Version: v{MAJOR}`. Deprecated endpoint wajib header RFC 8594 (`Deprecation: true`, `Sunset`, `Link`, `X-API-Deprecation-Warning`).
- **Hermetic Versioning:** Versi baru (`V2`) wajib menaikkan seluruh Controller & FormRequest ke `API\V2\*` secara mandiri (dilarang import class `V1`).
- **AI Consultation Gate:** Dilarang menaikkan versi atau memaksakan *breaking change* (field `required` baru, ubah tipe/nama field, ubah envelope/header wajib) tanpa persetujuan user.

## 4. Query Optimization, POS Sync & Ketahanan Broadcast
- **Zero N+1 Invariant:**
  - Dilarang menyematkan accessor yang memicu relasi Eloquent ke `$appends` Model.
  - Dilarang query DB (`find`, `first`, `exists`) di dalam loop PHP; preload dengan `keyBy`/`pluck` dan mutasi bulk (`whereIn()->update()`).
  - Observer per-record wajib memoize lookup induk/outlet di static array per request.
  - Delegasikan cek eksistensi/relasi ke SQL (`whereHas`, `whereDoesntHave`, `withExists`, scoped `with()`), jaga kompleksitas $O(1)$ terverifikasi `DB::enableQueryLog()`.
- **Explicit Eager-Load Columns (`relation:col1,col2`):** Seluruh kolom wajib ada secara fisik pada tabel anak (dilarang taruh kolom induk mis. `has_variant` di `productItems:...`) dan wajib sertakan `id` + foreign key relasi (`product_id`).
- **POS Offline-First Force-Accept:** Transaksi offline POS (`single`/`batch`) **dilarang digagalkan** (`422`/`500` DLQ) hanya karena stok cloud 0/kurang; wajib **Force-Accept (200/201)**, potong stok (izinkan minus sementara), catat variansi audit log & kirim notifikasi supervisor asinkron.
- **SKU & Barcode Uniqueness:** Validasi silang per `business_id` (Barcode tidak boleh sama dengan SKU aktif mana pun & sebaliknya) + partial unique index `pgsql` (`WHERE deleted_at IS NULL AND sku != ''`).
- **Broadcasting Resilience (`ShouldRescue`):** Kegagalan Reverb/WebSocket dilarang menggagalkan transaksi bisnis. Event `ShouldBroadcastNow` wajib implement `Illuminate\Contracts\Broadcasting\ShouldRescue`; flusher/observer (`PosNudgeQueueService`, `DB::afterCommit`, `terminating`) wajib bungkus `event()`/`broadcast()` dalam `try { ... } catch (\Throwable $e) { Log::warning(...); }`; prioritaskan `ShouldBroadcast` asinkron kecuali butuh latensi instan.
- **Isolasi Akses Outlet Lintas Cabang:** Endpoint & service lintas outlet (termasuk POS API V2) dilarang menampilkan atau menerima `to_outlet_id` dari seluruh outlet aktif bisnis secara mentah. Untuk user non-root (`!$user->is_root_user`), wajib filter dan validasi terhadap `$user->outlets()` (`is_active = true`).
- **Fresh Business Settings di POS API V2:** `PosDeviceAuthCacheService` meng-cache `OutletDevice` beserta relasi `outlet.business`. Saat membaca mutable `business.settings` (mis. `inventory_conversion`), wajib resolve ulang via `Business::findCached($outlet->business_id)`.
- **Validasi Stok Anti-Race & Form Error 422:** Selain POS offline sync (Force-Accept), seluruh validasi kecukupan stok server-side wajib memanggil `StockAvailabilityService::check()` / `assertAvailable()` di dalam `DB::transaction()` (agregasi SKU + deterministic `ORDER BY ... lockForUpdate()`) dan melempar `InsufficientStockException` (`ValidationException` 422, tidak memicu alert Discord). Controller dengan `catch (\Throwable)` wajib `catch (ValidationException $e) { throw $e; }` lebih dulu.
- **SSOT Kebijakan Stok Minus (`allow_negative_stock`):** Disimpan terpusat di `business.settings['inventory']['allow_negative_stock']` dan dievaluasi via `Outlet::isNegativeStockAllowed()` (fallback legacy `outlet_settings`). Dilarang menambah/menulis toggle `allow_negative_stock` di Sales/POS Settings; tetap keluarkan key `allow_negative_stock` pada payload `PosSettingsPayloadBuilder` & `SalesInvoiceSettingResolver` untuk kompatibilitas klien.
