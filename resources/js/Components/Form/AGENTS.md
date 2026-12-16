---
trigger: always_on
---

# Standar Komponen Formulir (`@/Components/Form/`)

Dilarang tag HTML mentah `<input>`, `<select>`, atau `<textarea>`. Detail penuh & contoh integrasi tabel: skill **`domain-table-form-ux`**.

## 1. Komponen Resmi & Kontrak Kunci
| Komponen | Kegunaan & Fitur Kunci |
| :--- | :--- |
| **`TextField`** / **`TextareaField`** / **`EmailField`** | Input teks umum / multiline; `TextField` mengekspos `focus()`. |
| **`NumberField`** | Numeric (`inputmode="decimal"`), `data-nav-vertical`, `Enter`/`Escape`/`Home`/`End`/shortcut modifier (`Ctrl/Cmd/Alt`) aktif, prop `selectOnFocus` (wajib di tabel editable; disarankan pada angka default `0`/pre-filled), `expose focus()`. |
| **`PasswordField`** / **`PinField`** | Kata sandi dengan toggle intip / PIN otorisasi. |
| **`DropdownField`** | Berbasis `useFloatingDropdown` + `DropdownOverlay` + `useDropdownKeyboard` (popover desktop, bottom sheet mobile). Backward-compatible (`modelValue: String\|Number\|Boolean`), auto-search bila `options.length > 6`, typeahead bila non-searchable, `expose { focus, open, close }`. |
| **`SearchableDropdownField`** | Master data lokal & inline quick-create (`:searchable="true"`, `:creatable`, `:creating`, `@create`). `useDropdownKeyboard` (Enter pilih item tersorot / fallback create), clear button sibling `tabindex="-1"`, `expose { focus, open, close }`. |
| **`AsyncSelectField`** | Server-side search (`multiple` / single, default 10 terbaru, debounce 300ms, `AbortController` anti-race, `:selected-label`). Props inline-add: `disabledIds`, `disabledBadgeText`, `allowSelectDisabled`, `@duplicate`, `autoFocusTriggerOnClose`, `emitCellAdvance`. `expose { focus, open, close }`. |
| **`AsyncOutletDropdown`** | Dropdown outlet tenant terisolasi. |
| **`CheckboxField`** / **`RadioField`** / **`Switch`** / **`SelectionGroupField`** | Pilihan boolean/tunggal/grup segmented atau multi-checkbox. |
| **`QuillEditor`** | Rich text WYSIWYG. |
| **`DisclosureSection`** | Collapsible 80/20 (auto-open saat error; `watch(() => props.defaultOpen)` bila dinamis). |
| **`FormStepper`** / **`FormTabs`** | Navigasi Tier 3 (Create wizard / Edit tab) dengan `:errors="form.errors"`. |

## 2. 3-Tier Form, Validasi & Spacing
- **Tier 1 (`<= 5` fields):** flat vertikal. **Tier 2 (`6-12`):** inti di atas, opsional di `<DisclosureSection>` (field dependen hanya dirender bila toggle aktif). **Tier 3 (`> 12`):** Create `<FormStepper>` vs Edit `<FormTabs>`.
- **Binding & Error:** Gunakan `v-model="form.field"` dan teruskan error validasi melalui **`:error="form.errors.field"`** (bukan `:feedback`, karena `:feedback` untuk teks bantu netral `text-neutral-500`). Dilarang mengikat `is-invalid` manual.
- **Spacing Drawer:** Antar-input maks `space-y-2` / `gap-2`; padding container maks `p-3`; aksi utama di-teleport ke `#popUpFooter`.

## 3. Universal Tab & Keyboard Focus (Semua Form)
- **Urutan `Tab` linear:** DOM = visual = urutan `Tab`; dilarang `tabindex > 0` atau nested `<button>` (tombol clear `✕` wajib sibling `tabindex="-1"` di dalam `<div class="relative">`).
- **Aksi sekunder `tabindex="-1"`:** tombol clear `✕`, hapus baris, tooltip, dan link helper (`"Pakai terakhir"`).
- **Portal-safe `Escape` & `Tab`:** `Escape` hanya menutup dropdown + restore focus ke trigger. `Tab`/`Shift+Tab` di `#search` portal menutup dropdown & memulihkan fokus ke trigger (tidak kabur ke `<body>`); di dalam `useTableKeyboardNav`, otomatis memajukan/memundurkan sel via `sollu-cell-advance`.
- **Auto-focus & Error:** Auto-focus field awal / search input hanya pada desktop non-coarse pointer (`shouldAutoFocusSearch()`). Collapsed `<DisclosureSection>` tidak boleh tabbable. Saat validasi `422`, section terkait auto-open dan fokus diarahkan ke field invalid pertama (desktop). `Tab` sesudah field terakhir mengalir ke `#popUpFooter`.
- **Guard nilai sementara `NumberField`:** Pada handler `@update:model-value` kustom (mis. delta negatif), tangani `'' | '-' | '.' | '-.'` sebelum `Number(...)`.

## 4. Inline Quick-Create (`SearchableDropdownField` + `useQuickCreate`)
`usePopUpStore` hanya mendukung 1 `PopUpPage` aktif — **dilarang** membuka `PopUpPage` baru dari dalam form. Gunakan `SearchableDropdownField` (`:searchable="true"`, `:creatable="can(...)"`, `:creating="isCreating"`, `@create`) + `@/Composable/useQuickCreate` (`Accept: application/json`, toast otomatis, ekstraksi error `422`/`403`), lalu push item baru ke `ref` lokal & auto-select ke `v-model`.
