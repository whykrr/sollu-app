# Rule 06: Standar MCP Tooling & Pengujian (Testing)

## 1. MCP Tooling & Git
- **Git MCP (`git-core`):** Prioritaskan MCP Git (`status`, `add`, `commit`, `checkout`, `stash_save`, `stash_pop`); format commit `type(scope): subject`.
- **Inspector (`sollu-project`) & Boost (`laravel-boost`):** Gunakan `check_enum_integrity`, `trace_feature_stack`, `audit_tenant_isolation`, `inspect_inventory_state`, `lint_agent_rules`, `audit_migration_compatibility`, `audit_variant_integrity`, serta `database-schema`, `last-error`, `search-docs`.

## 2. Pragmatic 5-Layer Testing & Anti-Test Proliferation
- **Augment over Proliferate:** Perubahan pada class/endpoint eksisting wajib menambah test case ke file test pasangan yang ada (dilarang membuat file ad-hoc seperti `BugfixXTest.php`). File baru hanya untuk Class/Controller/Bounded Context baru.

| Layer | Direktori | Fokus & Aturan Wajib |
| :--- | :--- | :--- |
| **1. Unit** | `tests/Unit/` | Pure stateless logic, math/HPP, DTO, Enum integrity. `PHPUnit\Framework\TestCase`, **tanpa** DB/SQLite/`RefreshDatabase` & tanpa mock Eloquent rumit ($< 1\text{ms}$). |
| **2. Feature** | `tests/Feature/` | 1 HTTP endpoint: FormRequest, Controller, `business_id`/`outlet_id` isolation, RBAC + `plan.feature`, Inertia/JSON payload (`RefreshDatabase` SQLite `:memory:`). |
| **3. Integration** | `tests/Integration/` & `tests/Feature/Services/` | Service/Jobs/cross-domain. Wajib `RefreshDatabase` nyata (dilarang mock query Eloquent); pakai Laravel Fakes (`Event::fake()`, `Queue::fake()`, `Notification::fake()`, `Storage::fake()`). |
| **4. Browser/E2E** | `tests/Browser/` | Critical user journey via Laravel Dusk; nol uncaught JS error. |
| **5. Regression** | Domain test / `tests/Regression/` | Reproduksi bug spesifik sebelum fix (TDD). |

- **Feature Test Guard (`Sales` & Multi-Tenant SQLite):** Route yang memakai `plan.feature:invoice_debt` wajib melampirkan `FeatureEnum::INVOICE_DEBT` pada `BusinessType->features`, `active_features`, dan `Plan->systemFeatures()` di `setUp()`. Tenant sekunder (`Business::create(...)`) pada SQLite wajib menyertakan `business_type_id` valid (`NOT NULL`).

## 3. TDD Workflow, Test Blast Radius & Kualitas 0% Error
- **Dual-Loop TDD:** *Inner Loop* (targeted `--filter=...` dari Red $\rightarrow$ Green) lalu wajib *Outer Loop* (**Test Blast Radius** penuh sebelum selesai):
  - Controller/FormRequest/Route $\rightarrow$ seluruh `tests/Feature/<Domain>/`.
  - Service/Logic $\rightarrow$ test service + `tests/Feature/Services/<Domain>/` + Feature Controller pemanggilnya.
  - Skema DB/Migrasi/Event $\rightarrow$ domain suite + Cross-Domain Integration (mis. `B2bCrossDomainIntegrationTest.php`).
  - Trait/Middleware/Core $\rightarrow$ seluruh Feature Test konsumennya.
- **Kualitas Uji:** Anti-brittle mocking; uji isolasi Tenant A vs Tenant B (`assertForbidden`/`404`/`assertDatabaseMissing`); uji rollback atomik `DB::transaction` pada exception path; uji nilai batas (`0`, negatif, desimal ekstrem, stok 0); verifikasi side-effects via Laravel Fakes.
- **Open Question Test Alignment:** Sebelum mengeksekusi pengujian fitur baru/enhancement, ajukan matriks skenario (Happy Path, Edge Cases, Validation/Exception, Tenant Isolation & Auth, Cross-Domain Side Effects) untuk diselaraskan dengan user.

## 4. Definition of Done (DoD) & Sandbox Protocol
- **DoD:** `vendor/bin/pint --dirty` & `npm run lint` bersih; `npm run build` sukses; seluruh Test Blast Radius lolos 100%; migrasi terverifikasi `migrate -> rollback -> migrate` + `audit_migration_compatibility`; nol console error.
- **Sandbox (`BypassSandbox: true`):** Perintah yang mengakses PostgreSQL lokal (`127.0.0.1:5432`) atau git lock (`.git/index.lock`) seperti `php artisan migrate`, `test`, `db:seed`, `git commit/checkout/stash` wajib dijalankan dengan `BypassSandbox: true`.
- **Strict Phased Execution:** Jika rencana dipecah per fase, kerjakan dan verifikasi satu fase aktif hingga selesai sebelum lanjut fase berikutnya.
