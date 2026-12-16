---
trigger: always_on
---

# Katalog Komponen Bawaan (`resources/js/Components/`)

Prioritaskan komponen bawaan berikut sebelum membuat elemen baru. Invarian lengkap: `.agents/rules/04-frontend-standards.md`, skill `domain-drawer-ux`, dan skill `domain-table-form-ux`.

## Aturan Inti
- Dilarang raw `<input>`, `<select>`, `<textarea>`, atau `<table>` mentah di `<MainPage>`. Error validasi form wajib via `:error="form.errors.field"`.
- Zero Shadow di dalam `<MainPage>`, spacing scale 2 (`gap-2`, `space-y-2`), padding komponen baru maks `p-3`, tinggi `size="sm"` / filter `30px`.
- Multi-device (`docs/ui-ergonomics.md`): touch Mobile `>= 44px`, Tablet `>= 36px`, Desktop `>= 28px`/30px; anti-zoom iOS `>= 16px` mobile; drawer `100dvh` + `#popUpFooter`.
- Universal Tab/Focus di semua form & tabel: urutan `Tab` linear, dilarang `tabindex > 0` atau nested `<button>`, aksi sekunder `tabindex="-1"`, focus ring `ring-inset` tanpa `transition-all`.

## Katalog Ringkas
- **Layout & Drawer (`@/Components/UI/`):** `MainPage` (5-slot), `MainPageHeader`, `PopUpPage` (zero child padding, `#popUpFooter`, `overlay-history`), `PopUpContainer`, `DrawerSkeleton` (`form|detail|table`), `DrawerErrorState`, `DropdownOverlay` (`data-dropdown-overlay`, popover desktop / bottom sheet mobile), `DocumentProgressStepper`, `Tab`, `Card`, `CardFade`, `ActionBar`, `FilterBar`, `ActionsDropdown`, `ExportDropdown`.
- **Filter (`@/Components/UI/Filter/`):** `FilterPresetDate`, `FilterSegmented`, `FilterDropdown` (Floating UI + `useDropdownKeyboard`), `FilterSearch`, `FilterBadge`, `FilterTrashData`. *(Dilarang `<FilterModal>` untuk tabel utama.)*
- **Formulir (`@/Components/Form/`):** `TextField` (`expose focus`), `TextareaField`, `NumberField` (`inputmode="decimal"`, `data-nav-vertical`, `selectOnFocus`, shortcut-safe, `expose focus`), `PasswordField`, `PinField`, `EmailField`, `DropdownField` (Floating UI + auto-search `> 6` + typeahead), `SearchableDropdownField` (`creatable`/`useQuickCreate`), `AsyncSelectField` (`AbortController`, `multiple`, `disabledIds`/`allowSelectDisabled`/`@duplicate`), `AsyncOutletDropdown`, `Switch`, `CheckboxField`, `RadioField`, `SelectionGroupField`, `QuillEditor`, `GroupTextIconField`, `GroupDropdownIconField`, `DisclosureSection`, `FormStepper`, `FormTabs`.
- **Tabel & Item (`@/Components/Tables/`, `@/Components/DataGrid/`, `@/Components/Inventory/`):** `Table` (`sortable`, `@row-click` / `#actions`, empty state terpusat), `DrawerTableContainer` (tanpa `tabindex="0"`, Hybrid Breakpoint, `activeRowContext`, scroll cues), `InlineItemAddRow` (`<tr data-nav-row="add">`), `DraggableTable`, `Pagination` (`#footer`), `DataGrid`, `ItemPickerModal` (`extraParams` bulk picker).
- **KPI & Tombol (`@/Components/Widgets/`, `@/Components/Cards/`, `@/Components/Button/`):** `Widget`, `WidgetMini`, `WidgetChart`, `WidgetProgress`, `CardTransparent`, `ButtonBack`, `ButtonGroupArchive`, `ButtonIconGroupArchive`.
- **Modal & Notifikasi (`@/Components/Modals/`, `@/Components/Notifications/`):** `ModalContainer` (`useModalStore`), `ToastContainer`, `FeatureLockedModal`, `ImportCsvModal`, `ReasonPromptModal`.
