# Rule 07: Git Workflow, Semantic Versioning & Changelog

## 1. Changelog & Versioning
- **Keep a Changelog v1.1.0:** `CHANGELOG.md` wajib memiliki section `## [Unreleased]` untuk perubahan yang sudah di-commit sebelum rilis.
- **SemVer (`vMAJOR.MINOR.PATCH`):** `MAJOR` (breaking arsitektur/DB), `MINOR` (fitur backward-compatible), `PATCH` (bugfix).
- **Kategori Rilis:** `Added` (`feat:`), `Changed` (`refactor:`, `perf:`), `Deprecated`, `Removed` (`refactor!:`), `Fixed` (`fix:`), `Security` (`fix(auth):`).
- **Git Tag SSOT Baseline:** Setiap rilis pada `CHANGELOG.md` wajib berpasangan dengan annotated tag (`git tag -a vX.Y.Z -m "..."`), yang otomatis mengunci (*freeze*) seluruh file migrasi di dalamnya (Rule 08).

## 2. Prosedur Rilis
1. Verifikasi: `vendor/bin/pint --dirty`, `npm run lint`, `php artisan test --compact`, dan MCP `audit_migration_compatibility`.
2. Pindahkan item `[Unreleased]` ke `## [vX.Y.Z] - YYYY-MM-DD`.
3. Commit `chore(release): bump version to vX.Y.Z and update changelog`, buat tag `git tag -a vX.Y.Z -m "Release vX.Y.Z"`, lalu `git push origin master --tags`.
4. Seluruh perubahan skema setelah tag dipotong wajib menggunakan file migrasi baru (`php artisan make:migration`).
