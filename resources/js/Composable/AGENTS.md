---
trigger: always_on
---

# Referensi Composable (`resources/js/Composable/`)

Gunakan composable resmi berikut agar logika lifecycle, auth, enum, dropdown, dan navigasi keyboard tetap DRY di seluruh aplikasi:

| Composable | Kontrak & Aturan Wajib |
| :--- | :--- |
| **`useFormDirtyGuard`** | Wajib di setiap form `<PopUpPage>`/modal: `const { handleCancel, forceClose, isDirty } = useFormDirtyGuard({ form })` (atau `(form, isReady)`). Tombol **Batal** wajib `@click="handleCancel"` (dilarang `popUpStore.close()` langsung); `onSuccess` wajib `forceClose()`. Async edit load dengan `watch` pembersih: isi `form.*` → `await nextTick()` → `form.defaults()` → `isReady.value = true`. |
| **`useAuth`** | Mengakses `user`, `business`, `outlets`, `selectedOutlet`, `roles`, `isOwner`, `can(perm)`, `canAny(perms)`, dan `hasFeature(name)` (sanitasi script; gating template pakai `v-feature`). |
| **`useEnum`** | SSOT PHP Enums: `{ enums, getOptions, getLabel, getColor } = useEnum()`. Dilarang magic string status/tipe. |
| **`useFloatingDropdown`** | Engine `@floating-ui/dom` (desktop popover / mobile bottom sheet `< 640px`), `close({ restoreFocus })`, capture-phase `Escape`, dan `shouldAutoFocusSearch()` (guard desktop non-coarse pointer). Dipakai `DropdownField`, `SearchableDropdownField`, `AsyncSelectField`, `FilterDropdown`. |
| **`useDropdownKeyboard`** | Navigasi keyboard ARIA seragam (`ArrowUp`/`ArrowDown`, `Home`/`End`, `Enter`, `Escape`, 500ms typeahead, `activeDescendantId`, `scrollIntoView({ block: 'nearest' })`). |
| **`useTableKeyboardNav`** | Navigasi ERP/Spreadsheet untuk `DrawerTableContainer` (auto-bind `keydown`/`focusin`/`focusout`/`sollu-cell-advance` pada `tableBodyRef`, `Enter`/`Shift+Enter`, `ArrowUp`/`ArrowDown` vertikal, `activeRowContext`, `rowNavClass`, duplicate highlight, sticky-aware horizontal auto-scroll). Rincian di skill `domain-table-form-ux`. |
| **`useMasterFormOptionsCache`** | Cache form-options bersama lintas drawer (`inFlightPromise` **tanpa** meneruskan `AbortSignal` per-pemanggil; lihat skill `domain-drawer-ux`). |
| **`useQuickCreate`** | Helper AJAX inline quick-create (`Accept: application/json`, toast otomatis, ekstraksi error `422`/`403`) untuk `SearchableDropdownField` (`creatable`). |
