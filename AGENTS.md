# Sollu App - AI Agent Guidelines

## 1. Project Stack
- **Backend:** Laravel 12, PHP 8.3 (strict types, constructor promotion, `casts(): array`).
- **Frontend:** Vue 3 (`<script setup>`), Inertia.js 1.2 SPA, Tailwind CSS v4, Pinia, Ziggy, FontAwesome 6.
- **Database:** PostgreSQL 16+ (multi-tenant `business_id` & `outlet_id`, table partitioning); SQLite `:memory:` for tests.
- **Realtime & Queue:** Laravel Reverb, Laravel Horizon (Redis), Laravel Pulse.

## 2. Core Rules (`.agents/rules/`)
- `01-ux-and-wording.md`: 15 UX principles, copywriting Do's/Don'ts, `docs/ux-wording.md`.
- `02-modular-architecture.md`: Bounded contexts (`Sales` web vs shared `Transaction` engine), `SelectedOutlet`, channel/tenant isolation, anti-overfetching.
- `03-auth-and-enums.md`: PHP Enums SSOT (`$enums`), no wildcard `.*`, `is_root_user`, `v-can` vs `v-feature` parity, `SummaryUser`/`UserCacheObserver`, POS vs web auth.
- `04-frontend-standards.md`: `MainPage` 5-slot, Zero Shadow, `ActionBar` 30px, 3-Tier forms, `useFormDirtyGuard`, `useModalStore`/`usePopUpStore`, `h-svh`, `ring-inset`.
- `05-backend-standards.md`: PHP 8.3 chaining, `casts()`, `filter_var`, `ResourceMessage`, Hermetic API versioning, O(1) queries, Force-Accept POS sync, `ShouldRescue`.
- `06-tooling-and-testing.md`: MCP (`git-core`, `sollu-project`, `laravel-boost`), 5-layer testing, Anti-Test Proliferation, Test Blast Radius, DoD, `BypassSandbox: true`.
- `07-git-and-changelog.md`: SemVer, Conventional Commits, Keep a Changelog, Git Tag SSOT baseline.
- `08-database-and-migrations.md`: Git Tag migration immutability, rollback symmetry, Expand-and-Contract, backup repair tables, `PaymentMethod` standards.

## 3. On-Demand Skills (`.agents/skills/`)
- **Domains:** `sollu`, `domain-drawer-ux`, `domain-table-form-ux`, `domain-pos-sync`, `domain-product`, `domain-inventory`, `domain-stock-conversion`, `domain-subscription`, `domain-access-and-feature-gating`, `domain-notifications`, `domain-audit-log`.
- **Stack:** `inertia-vue-development`, `laravel-best-practices`, `tailwindcss-development`, `query-optimization`, `testing-best-practices`, `configuring-horizon`, `echo-development`, `pulse-development`, `telescope-debugging`.

## 4. Essential Commands
- **Format & Lint:** `vendor/bin/pint --dirty` | `npm run lint` & `npm run format` | `npm run build`
- **Tests & Migrations:** `php artisan test --compact --filter=TestName` | `php artisan migrate:rollback --step=1 && php artisan migrate`
- **MCP:** `laravel-boost` (`database-schema`, `last-error`, `search-docs`) & `sollu-project` (`check_enum_integrity`, `trace_feature_stack`, `audit_tenant_isolation`, `inspect_inventory_state`, `lint_agent_rules`, `audit_migration_compatibility`, `audit_variant_integrity`).

## 5. Execution & Clarification Protocol
- **First Turn & `/goal` (READ-ONLY):** Dilarang memodifikasi, membuat, atau menghapus file sebelum artefak `/plan` disetujui.
- **Explore & Plan First:** Awali tugas baru dengan eksplorasi kode & pembuatan `/plan` terstruktur (asumsi, dependensi, batasan arsitektur).
- **Explicit Approval Before Mutation:** Tunggu persetujuan eksplisit (*"Lanjutkan"* / *"Eksekusi"* / Proceed) sebelum menulis/mengubah file atau menjalankan perintah mutasi.
- **Active Clarification:** Jika ada kontrak API, domain scope, atau edge case yang ambigu, jangan menebak—ajukan daftar pertanyaan terstruktur beserta rekomendasi opsi terbaik.
