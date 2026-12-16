---
trigger: always_on
---

# Standar Frontend Vue 3 / Inertia / Tailwind v4 (`resources/js/`)

Aturan induk lengkap ada di `.agents/rules/04-frontend-standards.md`. Referensi zero-scan: skill **`domain-drawer-ux`** (async drawer & overlay history) dan **`domain-table-form-ux`** (Tab/focus semua form, dropdown `@floating-ui/dom`, tabel drawer & keyboard ERP).

- **Layout `<MainPage>` (Flat & Non-Scrolling):** 5 slot (`#header` `MainPageHeader`, `#widgets`, `#filter` `ActionBar`, default scrollable/`<Table>`, `#footer` `<Pagination>`). Zero Shadow (`shadow*` dilarang di dalam `<MainPage>`). Spacing antar-slot & input maks scale 2 (`gap-2`, `space-y-2`); padding komponen baru maks scale 3 (`p-3`). Ekstrak filter ke `Components/{Entity}Filter.vue` / `Filter.vue` (dilarang inline atau `<FilterModal>`). Tinggi filter & form `size="sm"` wajib `30px` (`h-[30px] text-xs leading-4`).
- **Tabel:** Halaman utama wajib `@/Components/Tables/Table.vue` (single action `@row-click` + `:action="false"`, multi action `>= 2` pakai `:action="true"` + `#actions`, anti-redundansi tombol cetak/ekspor, `sortable: true` + `:sort`/`:sort-direction`, empty state terpusat). Tabel di `<PopUpPage>` wajib `DrawerTableContainer` + Hybrid Breakpoint + Hybrid Inline Entry (`domain-table-form-ux`).
- **Formulir & Universal Tab/Focus:** Dilarang `<input>`/`<select>`/`<textarea>` mentah. Bind `v-model` & error validasi wajib via `:error="form.errors.field"` (bukan `:feedback`). Terapkan 3-Tier (`<= 5` flat, `6-12` `<DisclosureSection>`, `> 12` `<FormStepper>` create / `<FormTabs>` edit). Urutan DOM = visual = `Tab` linear di **semua** form (dilarang `tabindex > 0`, `tabindex="0"` pada wrapper non-interaktif, atau nested `<button>`); aksi sekunder `tabindex="-1"`; dropdown wajib `@floating-ui/dom` + `DropdownOverlay` + `useDropdownKeyboard`; auto-focus awal desktop-only.
- **Drawer & Modal:** Form/detail/sub-page via `usePopUpStore` (`<PopUpPage>`, zero child outer padding, sticky `#popUpFooter`, `loader`/`requestKey`/`skeleton` tanpa pre-open `axios.get`, LIFO `overlay-history`). Konfirmasi singkat via `useModalStore`. Wajib `useFormDirtyGuard({ form })` (`handleCancel` pada Batal, `forceClose()` pada `onSuccess`; async edit load: isi `form.*` → `await nextTick()` → `form.defaults()` → `isReady = true`).
- **Enum, Access & Tombol:** Pakai `$enums` / `useEnum()`, `v-feature` (`.hide` sidebar, `.mask` settings; `useAuth().hasFeature()` hanya untuk sanitasi script), `v-can` / `useAuth().can()` (dilarang cek `is_root_user` lokal), `<DocumentProgressStepper>` berbasis `requires_approval` DB. Modifier tombol: `.btn-xs`, `.btn-sm`, `.btn`, `.btn-lg`.
- **Hygiene:** Hapus dead code; jalankan `npx eslint` / `npm run fix:eslint` & pastikan `npm run build` sukses.
