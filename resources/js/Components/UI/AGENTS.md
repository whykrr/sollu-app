---
trigger: always_on
---

# Standar Komponen Layout UI (`@/Components/UI/`)

Invarian lengkap: `.agents/rules/04-frontend-standards.md` dan skill `domain-drawer-ux` / `domain-table-form-ux`.

## 1. `<MainPage>` & `<MainPageHeader>`
- **5-Slot Non-Scrolling:** `#header` (`<MainPageHeader :title :description>`), `#widgets` (KPI), `#filter` (toolbar `<ActionBar>` yang diekstrak ke `*Filter.vue`), default slot (scrollable `<Table>`), `#footer` (`<Pagination>`).
- **Flat & Spacing:** Dilarang class `shadow*` di dalam `<MainPage>` (gunakan `border-slate-200` + solid bg). Spacing slot `gap-2` / `space-y-2`; padding komponen baru maks `p-3`.

## 2. `<PopUpPage>` & Overlay
- Wajib untuk Create/Edit/Detail/Sub-page (`usePopUpStore`). `.modal-body` sudah ber-padding — child **dilarang** menambah padding luar. Tombol aksi di-teleport ke `#popUpFooter` (`<Teleport v-if="isMounted" to="#popUpFooter">`).
- **Async State Bawaan:** `status` (`idle|loading|ready|error`), `skeleton` (`form|detail|table` via `<DrawerSkeleton>`), `errorTitle`/`errorMessage` (`<DrawerErrorState>` + `@retry`). Saat `loading`/`error`, child belum di-mount.
- **Overlay History (`@/Support/overlay-history.js`):** 1 history entry per sesi drawer; `Escape` cek `!modalStore.activeModal.isVisible && !hasOverlayAbove(overlayId)`.
- **`DropdownOverlay.vue`:** Panel portal untuk seluruh dropdown (`@floating-ui/dom` desktop, bottom sheet mobile `< 640px`). Ditandai `data-dropdown-overlay` agar `useTableKeyboardNav` mempertahankan `activeRowContext` saat dropdown terbuka.

## 3. Toolbar `ActionBar`, Filter & Navigasi
- **`ActionBar.vue`:** Slot `#filters`/`#left`, `#search`, `#tools`, `#create`/`#primary`. (`FilterBar.vue` adalah wrapper transisi.)
- **Kontrol `@/Components/UI/Filter/` (tinggi seragam `30px`):** `FilterPresetDate` (default `'this_month'`), `FilterSegmented`, `FilterDropdown` (Floating UI + `useDropdownKeyboard`), `FilterSearch`, `FilterBadge`, `FilterTrashData`. **Dilarang `<FilterModal>` untuk tabel utama.**
- **Lainnya:** `ActionsDropdown` (menu ringkas), `ExportDropdown`, `Tab` (`pages: [{ label, icon, page, props, badge }]`), `DocumentProgressStepper`. Gunakan directive `v-feature` (komponen `<FeatureLock>` sudah dihapus).
