# Rule 03: PHP Enums SSOT & Dual-Layer Otorisasi

## 1. PHP Enums SSOT (No Magic Strings)
- **Backend Master:** Status, tipe, & kategori didefinisikan di `app/Enums/*.php` dan didistribusikan via `FrontendEnumProvider.php` (`$enums`). Di Vue gunakan `$enums.EnumName.Case` atau `useEnum()` (`enums`, `getOptions`, `getLabel`, `getColor`); dilarang hardcode string literal atau opsi dropdown.
- **Status Transaksi vs Status Bayar:** `TransactionStatus` hanya mencakup lifecycle dokumen (`Draft`, `PendingApproval`, `Completed`, `Cancelled`, `Void`), sedangkan status pelunasan memakai `TransactionPaymentStatus` (`Draft`, `Unpaid`, `Partial`, `Paid`).
- **Entitas Dinamis:** `BusinessType` 100% dari DB (`business_types`, `BusinessType::getAllCached()` / `options()`). Dilarang membuat `BusinessTypeEnum`.
- **Zero-Orphan Permission & Role Template:** Setiap case baru `PermissionEnum` wajib memiliki `label()`, `group()`, `groupLabel()`, dipetakan di `RoleTemplateEnum`, dan lolos `RoleTemplateIntegrityTest.php`.
- **Larangan Wildcard (`.*`):** Dilarang menggunakan wildcard (`business.*`, `product.*`, `transaction.*`, dll.) di DB, seeder, route, controller, FormRequest, maupun test. Seluruh permission harus eksplisit.
- **Standardisasi Namespace Permission:**
  - Kategori: `product.category.{view,create,update,delete}`; Jasa memakai `product.*` (tanpa `service.*`).
  - Pembelian & Pemasok: `purchase.supplier.{view,create,update,delete}` dan `purchase.{view,create,update,validate,delete,receive,return}` (cancel/void $\rightarrow$ `purchase.delete`).
  - Penyesuaian Inventori: `inventory.adjust.{view,create,update,validate,delete}`.
  - Kasir & Transaksi: `transaction.override_price`, `transaction.validation_supervision`, dst. (`business.setting` & `business.update` telah dihapus).

## 2. Root User (`is_root_user = true`)
- **Decoupling Spatie:** Tidak memiliki record `model_has_roles` / `model_has_permissions`. `Gate::before()` return `true`, `UserPermissionCacheService::getPermissions()` return `['*']`, dan model `User` meng-override `hasPermissionTo`, `can`, `hasAnyPermission`, `hasAllPermissions`, `hasDirectPermission` $\rightarrow$ `true`, `getAllPermissions()` $\rightarrow$ `Permission::all()`.
- **Integrasi Frontend Inertia (`useAuth`):** `HandleAppInertiaRequests` menempatkan `is_root_user` langsung pada `page.props.auth.is_root_user` (**bukan** `auth.user.is_root_user`) dan `auth.permissions` bernilai `['*']`. **DILARANG** menulis helper `can()` lokal di komponen Vue; wajib gunakan `useAuth()` (`can`, `canAny`, `canAll`, `isRoot`), `v-can`, atau `$can(...)` dengan case `$enums.PermissionEnum.*`.
- **Strict Permission Parity (Tanpa Fallback Lintas Aksi):** Aksi `Review` / `Approve` / `Reject` wajib terikat ketat ke `*.validate` (dilarang fallback ke `*.view` atau `*.update`), aksi `Edit Draf` ke `*.update`, `Hapus Draf`/`Void` ke `*.delete`, dan `Cetak`/`Lihat` ke `*.view`.
- **Eksklusi Pegawai Web:** `EmployeeController::index` wajib `where('is_root_user', false)`; `show` $\rightarrow$ 404, `update` $\rightarrow$ 403; ekspor mengecualikan & impor menolak email/phone `user_root`. Profil & PIN kasir (6 digit) dikelola mandiri di Pusat Akun (`AccountController`, `PUT /settings/profile/pin`).
- **Supervisi & Bypass SoD:** Selalu berwenang `transaction.validation_supervision`. Jika `user_root` sendiri yang menjadi kasir aktif (`empty($supervisorPin)`), validasi PIN di-bypass; jika kasir lain meminta otorisasi ke `user_root`, wajib verifikasi PIN via `Hash::check()`. Di inventori, `user_root` bypass mutlak seluruh SoD tanpa bergantung `allow_owner_bypass`.

## 3. Dual-Layer Authorization (RBAC vs SaaS Feature Plan)
| Dimensi | User RBAC (`PermissionEnum`) | Tenant SaaS Feature (`FeatureEnum`) |
| :--- | :--- | :--- |
| **Target / Kontrol** | User/Employee (`v-can`, `permission:...`) | Business/Tenant (`v-feature`, `plan.feature:...`) |
| **UI Behaviour** | Sembunyikan elemen (`display: none`, `aria-hidden`) | `v-feature.hide` di sidebar; Content Page: Hide jika di luar `BusinessType` / dimatikan di personalisasi (`is_personalized`), Masking gembok + `FeatureLockedModal` (capture-phase) jika valid tapi belum di paket. |

- **Invarian Gating:**
  - Komponen `<FeatureLock>` & `<FeatureLockOverlay>` telah **dieliminasi total**; wajib directive `v-feature` (atau `useAuth().hasFeature()` saat sanitasi script).
  - Route middleware mendukung OR logic: `plan.feature:feat_a,feat_b`.
  - **Sidebar–Route Gate Parity:** Key `FeatureEnum` pada item `Sidebar/main.js` wajib selaras 1:1 dengan middleware `plan.feature:` pada `routes/app/*.php` (contoh modul `Sales`: `POS` untuk `/sales/pos`, `INVOICE_DEBT` untuk `/sales/invoices`, `SHIFT_CASHIER` untuk `/sales/shifts`).
  - Operasional ekspor/impor dikontrol murni via RBAC (`permission:`), **bukan** `plan.feature`.
- **Caching Zero-Redundant Query:** Gunakan `Business::findCached($id)` (hindari lazy-load `$user->business`); middleware `plan.feature` membaca `SummaryUser::make($user)->cached()['features']` (Tier 1) atau `Business::activePlanFeatures()` (Tier 2). Mutasi `Business`, `Subscription`, `SubscriptionPlan`, `Feature`, `BusinessType` wajib terhubung ke `UserCacheObserver` (`Business::clearCache()`, `SummaryUser::cacheDelete()`).
- **Pemisahan Lisensi Fitur vs Pengaturan Operasional:** `FeatureEnum` tidak boleh dijadikan key kolom setting; gunakan key operasional eksplisit di `businesses.settings`/`outlet_settings` (default `false` bila belum ada), proteksi toggle dengan `v-feature.mask`, tolak `403` di controller bila `true` tanpa fitur, dan evaluasi runtime dengan `$business->hasFeature(...) && (bool) $settingValue` (*graceful downgrade*).

## 4. Penempatan Otorisasi & Auth Karyawan
- **Single Point of Enforcement:** Jika endpoint memakai FormRequest, RBAC wajib di `FormRequest::authorize()` (tanpa `$this->authorize()` ulang di controller); jika tanpa FormRequest, wajib `$this->authorize()` di baris pertama controller. Runtime memoization + Redis (`CACHE_TTL = 3600`) via `UserPermissionCacheService`.
- **Granular Cache Invalidation (`UserCacheObserver`):** Model `User` hanya hapus permission cache jika `business_id`, `is_root_user`, atau `deleted_at` berubah (profil/PIN/password cukup `SummaryUser`); `Outlet` tidak menghapus permission cache; `Role`/`Permission` invalidasi penuh.
- **Scoped Uniqueness (`users`):** Unique komposit `['business_id', 'email']` dan `['business_id', 'phone']` (PostgreSQL membolehkan banyak `NULL` tanpa bentrok). `RegisterRequest` hanya menolak email/phone milik `is_root_user = true` aktif (`deleted_at IS NULL`).
- **Kasir POS (`has_web_access = false`) vs Staf Web (`has_web_access = true`):**
  - Kasir POS: `email = null`, `password = null`, login via Device Lock + PIN 6 digit, diblokir di `LoginController` web.
  - Staf Web: wajib `email`, default password `NamaKota + 4 angka` (`EmployeeService::generateDefaultPassword()`), **tanpa** kirim notifikasi `NewEmployee`; kredensial di-flash via `FlashDataVariable::EMPLOYEE_CREDENTIALS` untuk `EmployeeCredentialsModal.vue` atau file `ExcelImportCompleted`. Saat `has_web_access` dimatikan, kosongkan `password` & `email_verified_at` ke `null`.
  - **Reset Password Instan:** `POST /employees/{user}/reset-password` (khusus `user_root` / `user.update`, tolak `is_root_user` & non-web user HTTP 422), audit `AuditModuleEnum::EMPLOYEES`, return JSON `{ success: true, password }`. Multi-tenant email diarahkan ke `User/SelectBusiness.vue`.
