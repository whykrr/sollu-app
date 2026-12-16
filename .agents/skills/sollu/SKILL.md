---
name: sollu
description: >-
    Comprehensive standards and guidelines for Sollu App (Laravel 12, PHP 8.3, Vue 3, Inertia.js 1.2, Tailwind CSS v4).
    Covers Core Architecture, Modular Monolith, Backend (Controllers, Services, Models, FormRequests, Constants),
    Frontend (Vue 3, PopUpPage, Form Fields, Table Filters), PHP Enums as Single Source of Truth, RBAC (Spatie Permissions),
    SaaS Feature Plan Gating, Code Quality (Pint, ESLint, DoD), Pragmatic 5-Layer Testing, Web Integration & E2E Testing,
    Async Excel (Export/Import), Blade DomPDF, and API Documentation. MUST trigger whenever working on any Sollu App features.
---

# Sollu App Comprehensive Engineering Guidelines

Referensi arsitektur & implementasi terpadu **Sollu App**. Seluruh aturan wajib & invarian inti berada di `.agents/rules/01..08` (`01-ux-and-wording`, `02-modular-architecture`, `03-auth-and-enums`, `04-frontend-standards`, `05-backend-standards`, `06-tooling-and-testing`, `07-git-and-changelog`, `08-database-and-migrations`). Skill ini melengkapi dengan cheatsheet struktur, workflow registrasi, dan pola implementasi spesifik.

---

## 1. Tech Stack, Routing Subdomain & State Boundary

- **Stack:** Laravel 12 (PHP 8.3), Vue 3 (`<script setup>`), Inertia.js 1.2, Tailwind CSS v4, Vite 6, Pinia, Ziggy, Spatie Permission, FontAwesome 6, Swiper 11, Quill 2, Chart.js 4, vue-i18n 11.
- **Subdomain & Guard:**
  - `app.sollu.test` (`guard: business`, `web`): Merchant Web App (`routes/app.php` & `routes/app/*.php`).
  - `cockpit.sollu.id` (`guard: cockpit`, `web`): Internal Admin (`routes/cockpit.php`).
  - `api.sollu.test` (`guard: sanctum`, `api`): POS Device APIs & Webhooks (`routes/api.php`, `routes/api/v1.php`).
- **Bahasa:** UI & error message **wajib Indonesia**; komentar kode, docstring, nama simbol, & aturan arsitektur **wajib Inggris**.
- **State vs Cache:**
  - Pilihan UI per perangkat (*Selected Outlet*, *Active Tab*, *Filter*) wajib di `session()` Laravel (`SelectedOutlet` memakai static memoization `$resolvedCache`; switch outlet wajib bersihkan stale query params & `:preserve-state="false"`).
  - Global `Cache::` / Redis hanya untuk performa query berupa array/primitif (dilarang simpan Eloquent Model); invalidasi via Eloquent Observer (`UserCacheObserver`), bukan manual `cacheDelete()` di controller/service.

---

## 2. Modular Monolith & Bounded Contexts

### 2.1. Bounded Context Directory Matrix

| Bounded Context | Web Controller & Request | Service & Models | Routes | Frontend Inertia Pages |
| :--- | :--- | :--- | :--- | :--- |
| **`Inventory`** | `App\Http\Controllers\App\Inventory\`<br>`App\Http\Requests\App\Inventory\` | `App\Services\App\Inventory\`<br>`App\Models\Inventory\` | `routes/app/inventories.php` | `resources/js/Pages/App/Inventory/` |
| **`Master`** | `App\Http\Controllers\App\Master\`<br>`App\Http\Requests\App\Master\` | `App\Services\App\Master\`<br>`App\Models\Master\` | `routes/app/masters.php` | `resources/js/Pages/App/Master/` |
| **`Sales`** *(Web)* / **`Transaction`** *(Shared Engine)* | `App\Http\Controllers\App\Sales\` (`PosTransactionController`, `SalesInvoiceController`, `InvoiceController`, `ShiftController`)<br>`App\Http\Requests\App\Sales\{Pos,Invoices,Shifts}\`<br>`App\Http\Resources\Sales\`, `App\Jobs\Sales\` | `App\Services\App\Transaction\`<br>`App\DTOs\Transaction\`, `App\Events\Transaction\`<br>`App\Models\Sales\` (`Transaction`, `Shift`, `TransactionInvoice`, dll.) | `routes/app/sales.php` (`/sales/pos`, `/sales/invoices`, `/sales/shifts`) | `resources/js/Pages/App/Sales/{Pos,Invoices,Shifts}/` |
| **`Promotion`** | `App\Http\Controllers\App\PromotionController` | `App\Services\App\PromoService`<br>`App\Models\Promo*` | `routes/app/promotions.php` | `resources/js/Pages/App/Promotion/` |
| **`Customer`** | `App\Http\Controllers\App\CustomerController` | `App\Services\App\CustomerService`<br>`App\Models\Master\Customer` | `routes/app/customers.php` | `resources/js/Pages/App/Customer/` |
| **`Employee`** | `App\Http\Controllers\App\EmployeeController` | `App\Services\App\EmployeeService`<br>`App\Models\User`, `Role`, `Permission` | `routes/app/employees.php` | `resources/js/Pages/App/Employee/` |
| **`Outlet` & `Settings`** | `App\Http\Controllers\App\Settings\` | `App\Services\App\Outlet\`<br>`App\Models\Outlet*`, `OutletSetting` | `routes/app/settings.php` | `resources/js/Pages/App/Settings/` |
| **`Reports`** | `App\Http\Controllers\App\Reports\` | `App\Services\App\Reports\` (read-only) | `routes/app/reports.php` | `resources/js/Pages/App/Reports/` |
| **`Subscription`** | `App\Http\Controllers\App\Settings\*` | `App\Services\App\SubscriptionService`<br>`App\Models\Subscription*`, `Invoice` | `routes/app/settings.php` | `resources/js/Pages/App/Settings/Subscription/` |
| **`Cockpit`** | `App\Http\Controllers\Cockpit\` | `App\Services\Cockpit\`<br>`App\Models\Cockpit*` | `routes/cockpit.php` | `resources/js/Pages/Cockpit/` |

> [!IMPORTANT]
> **Sales Subdomain Isolation:** `/sales/pos` (`FeatureEnum::POS`) wajib scope ketat `channel = 'pos'` (`index` & `show`); `/sales/invoices` (`FeatureEnum::INVOICE_DEBT`) wajib scope ketat `channel = 'wholesale'` (`index`) dan menolak `channel = 'pos'` (`404` di `show`); `/sales/shifts` memakai `FeatureEnum::SHIFT_CASHIER`. Jangan tambahkan `use App\Models\Shift;` di `App\Models\Sales\Transaction` karena menimpa `App\Models\Sales\Shift`.

### 2.2. Komunikasi Antar-Modul & Fitur Baru
1. **Event-Driven (Asinkron/Sinkron):** Modul A dispatch Domain Event (mis. `TransactionCompleted`), Modul B menangkap via Listener (mis. `DeductStockOnTransactionListener`).
2. **Public Service Contract (Sinkron):** Return DTO/array/primitif murni (mis. `PromoEvaluationService::evaluateItemDiscount(...)`); dilarang return Eloquent Model/Query Builder mentah.
3. **Checklist Fitur Baru (Modular-First):** Tentukan Bounded Context $\rightarrow$ route di `routes/app/{module}.php` $\rightarrow$ FormRequest & thin Controller $\rightarrow$ Service (`<= 500` baris, atau Split-File Single Action `Create...Service.php` jika `> 500`) $\rightarrow$ Vue di `Pages/App/{Module}/{Index,Components/*PopUp,Components/Filter}.vue` $\rightarrow$ tests di `tests/Unit/` & `tests/Feature/{Module}/`.

---

## 3. Backend Implementation Cheatsheet (Laravel 12 & PHP 8.3)

### 3.1. Diagnostik Wajib (`laravel-boost`)
- Sebelum coding: verifikasi API framework via `search-docs` & struktur tabel/FK via `database-schema`. Saat error: cek `last-error` / `read-log-entries`.

### 3.2. Model Ordering & `SortableModel`
1. Traits (`HasFactory, HasUuids, SoftDeletes, SortableModel`) $\rightarrow$ 2. Properties (`$fillable`, `$hidden`, `$sortable`, `$appends` *tanpa* relasi!) $\rightarrow$ 3. `casts(): array` $\rightarrow$ 4. Notification methods $\rightarrow$ 5. Relationships (`BelongsTo` $\rightarrow$ `HasMany` $\rightarrow$ `BelongsToMany` $\rightarrow$ `HasOne`, explicit return type) $\rightarrow$ 6. Scopes (`scopeFilters`, `scopeSortable`) $\rightarrow$ 7. Helpers + PHPDoc `@property-read`.
- Semua model tabel UI wajib `App\Trait\SortableModel` + whitelist `protected array $sortable = [...]`.

### 3.3. FormRequest (`BaseInertiaFormRequest`) & Controller Index Pattern
- Naming: `Get{Entity}Request`, `Store{Entity}Request`, `Update{Entity}Request`. `Get*` wajib validasi `'sort' => ['nullable', 'string']`, `'direction' => ['nullable', 'in:asc,desc']`, `'perpage' => ['nullable', 'integer', 'min:1', 'max:100']`.
- **Index Pattern:** Wajib `select([...])` + `filters()` + `sortable()` + `with(['rel:id,name'])` (hanya kolom tampil) + `withCount()` untuk hitung relasi + `paginate()` + `appends($request->query())` / `withQueryString()`. Offload detail lengkap ke `show()` (JSON) dan dropdown besar ke `formOptions()` / `AsyncSelectField`.
- **Constants Wajib (Zero Hardcoded Flash/Error):** `ResourceMessage::{CREATE,UPDATE,DELETE,RESTORE,PURGE}_SUCCESS`, `AuthorizationMessage::{CANT_ACCESS_PAGE,CANT_ACCESS_DATA}`, `ErrorMessage::{DATABASE_ERROR,DATA_NOT_FOUND,PAGE_NOT_FOUND,TOO_MANY_REQUESTS,SERVER_ERROR}`, `FlashDataVariable::{SUCCESS,WARNING,FAILED}->value`.
- **Dead Code Hygiene:** Hapus unused `use`, dead helpers, commented-out code, obsolete routes/FormRequests; format dengan `vendor/bin/pint --dirty`.

---

## 4. Frontend Implementation Cheatsheet (Vue 3 & Tailwind v4)

*(Invarian lengkap di `04-frontend-standards.md`; zero-scan drawer & tabel/form/dropdown di skill `domain-drawer-ux` dan `domain-table-form-ux`.)*

- **Urutan File Vue:** `<template>` dahulu, lalu `<script setup>`.
  - *Import order:* Vue core $\rightarrow$ Inertia $\rightarrow$ Third-party (`lodash`, `FontAwesomeIcon`) $\rightarrow$ `@/Components/` $\rightarrow$ Stores/Composables $\rightarrow$ `./Components/`.
  - *Script order:* `defineOptions` $\rightarrow$ `defineProps`/`defineEmits` $\rightarrow$ Stores/Composables $\rightarrow$ `ref`/`reactive` $\rightarrow$ `computed` $\rightarrow$ Methods $\rightarrow$ `watch` $\rightarrow$ Lifecycle.
- **Katalog `@/Components/`:**
  - *UI/Filter:* `MainPage`, `MainPageHeader`, `PopUpPage`, `PopUpContainer`, `DrawerSkeleton`, `DrawerErrorState`, `DropdownOverlay`, `DocumentProgressStepper`, `Card`, `CardFade`, `ExportDropdown`, `Tab`, `ActionBar`, `FilterBar`, `FilterPresetDate`, `FilterSegmented`, `FilterDropdown`, `FilterActions`, `FilterSearch`, `FilterBadge`, `FilterTrashData`. *(Catatan: `<FeatureLock>` & `<FeatureLockOverlay>` sudah dihapus; gunakan directive `v-feature`.)*
  - *Form:* `TextField`, `TextareaField`, `NumberField`, `PasswordField`, `PinField`, `EmailField`, `DropdownField`, `SearchableDropdownField`, `AsyncSelectField`, `AsyncOutletDropdown`, `DisclosureSection`, `FormStepper`, `FormTabs`, `Switch`, `CheckboxField`, `RadioField`, `SelectionGroupField`, `QuillEditor`, `GroupTextIconField`, `GroupDropdownIconField`.
  - *Table/Inventory/Widgets/Modal:* `Table`, `DrawerTableContainer`, `InlineItemAddRow`, `Pagination`, `DraggableTable`, `ItemPickerModal`, `Widget`, `WidgetChart`, `WidgetProgress`, `ButtonBack`, `ButtonGroupArchive`, `ModalContainer`, `ToastContainer`, `FeatureLockedModal`, `ImportCsvModal`.
- **Utility `app.css`:** `.form`, `.form.sm` (`h-[30px]`, `text-xs leading-4`), `.form.lg`, `.form.adaptive`, `.form-group.sm`, `.btn` (`.btn-xs`, `.btn-sm`, `.btn`, `.btn-lg`, `.btn-flat`), `.badge`, `.pill`, `.touch-target`.
- **Filter `updateQuery`:** Merge `route().params` + `filterForm`, hapus preset default `'this_month'` atau key kosong, `page: 1`, lalu `router.get(location.pathname, query, { preserveState: true, preserveScroll: true })`; debounce search 400–500ms.

---

## 5. Workflows: Enum, RBAC & SaaS Feature Plan

- **Enum Baru:** Buat backed enum di `app/Enums/{Name}.php` (`label()`, `color()`, `values()`, `options()`) $\rightarrow$ daftarkan di `app/Support/Enums/FrontendEnumProvider.php` (`$frontendEnums`). (`BusinessType` & metadata `features` dikelola di DB, bukan Enum).
- **Permission Baru:** Tambah case di `PermissionEnum.php` (`label()`, `group()`, `groupLabel()`) $\rightarrow$ petakan di `RoleTemplateEnum.php` & `RoleProvisioningService.php` $\rightarrow$ jalankan `php artisan db:seed --class="Database\Seeders\Production\RolePermissionSeeder"` & `php artisan sollu:normalize-rbac`.
- **SoD Authorization:** Evaluasi inventori wajib melalui `InventorySodService` (hormati `business->settings['inventory_sod']`, dilarang hardcode `created_by === $user->id`); supervisi B2B/POS via `TransactionSodService`.
- **Feature SaaS Baru:** Tambah case di `FeatureEnum.php` $\rightarrow$ metadata di `FeatureSeeder.php` $\rightarrow$ relasi paket di `SubscriptionPlanSeeder.php` / `plan_features` (`SubscriptionPlan::systemFeatures()`, dilarang hardcode di `PlanEnum.php`) $\rightarrow$ pasang `plan.feature:...` di route & `v-feature` di UI.
  - Custom Plan B2B didukung via `subscription_plans` (`business_id`, `is_public: false`).
  - Route ekspor/impor dikontrol murni via RBAC (`PermissionEnum`), **dilarang** dipasang `plan.feature`.

---

## 6. E2E Testing (Dusk) & Headless Chrome Visual Verification

- **Laravel Dusk:** Dev URL `http://app.sollu.test/`, eksekusi `php artisan dusk`. Verifikasi `<MainPage>`, `<FilterSearch>`, `<PopUpPage>` (zero child padding + `#popUpFooter`), `<Modal>` (`useModalStore`), dan nol console/HTTP 500/422 errors.
- **Headless Chrome (macOS Mobile Viewport):** Jalankan dengan `BypassSandbox: true` (akses Mach bootstrap Crashpad), tunggu minimal 2000ms pasca `Page.loadEventFired` untuk mounting Vue 3/Inertia, dan bersihkan debugbar DOM (`document.querySelectorAll('.phpdebugbar').forEach(el => el.remove())`) sebelum screenshot.

---

## 7. Async Excel (Export/Import) & DomPDF

- **Ekspor Async (`AbstractExcelExportJob`):** Buat di `app/Jobs/{Module}/Export{Entity}Job.php`; implement `getQuery()`, `getHeaders()`, `mapRow($row)`, `getModuleName()`, `getFileName()` (`'[entity]_export_' . time() . '.xlsx'`). Otomatis UTF-8 BOM, chunk 500, simpan di `storage/app/public/exports/`, kirim `ExcelExportCompleted`.
- **Impor Async (`AbstractExcelImportJob`):** Buat di `app/Jobs/{Module}/Import{Entity}Job.php`; implement `getModuleName()`, `processRow(array $row)` (lempar `Exception` jika gagal). Auto delimiter `,`/`;`, skip BOM, kumpulkan error ke `failed_import_[timestamp].xlsx`. Template unduhan boleh streamed langsung dengan BOM (`chr(0xEF).chr(0xBB).chr(0xBF)`).
- **DomPDF (`Barryvdh\DomPDF\Facade\Pdf`):** Blade di `resources/views/pdf/` wajib `@include('pdf.partials.header', ['business', 'outlet', 'title', 'subtitle'])`. Layout multi-kolom pakai `<table>` (`border-collapse: collapse;`), `page-break-inside: avoid;` pada `<tr>`/card, dan format angka/tanggal di Controller/Service sebelum ke Blade.

---

## 8. API Documentation & Reference Domains

- **API Docs (`docs/`):** Setiap perubahan `routes/api.php`, `FormRequest`, JSON `Controller`, atau `JsonResource` wajib memperbarui `docs/postman_collection.json` dan `docs/openapi.yaml` (konfirmasi ke user jika berkas belum ada). Terapkan Hermetic Versioning & AI Consultation Gate (`05-backend-standards.md`).
- **Notifications, Audit & Payment Methods:**
  - Notifikasi wajib mewarisi `App\Notifications\BaseNotification` dan dikirim via `NotificationDispatcherService` (`sendToUser`, `sendToBusiness`, `sendToOutlet`, `sendToRootUser`). Retensi: `php artisan notifications:prune --days=365` harian pukul 02:30 WIB (`routes/console.php`). Rincian lengkap di `domain-notifications` & `domain-audit-log`.
  - Standar `PaymentMethod` (`is_active`, `outlet_payment_method.is_enabled`, `scopeActiveForOutlet()`, `scopeOrderedByIndustryStandard()`, `is_system`, `reference_policy`, `open_cash_drawer`, `qr_image_path`) ada di `08-database-and-migrations.md`.
