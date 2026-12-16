# Rule 04: Standar Antarmuka Frontend & Ergonomi UI

## 1. Layout `<MainPage>`, Zero Shadow & `ActionBar`
- **5-Slot `<MainPage>`:** `#header` (`MainPageHeader`), `#widgets` (KPI), `#filter` (`ActionBar`), default (scrollable/`<Table>`), `#footer` (`<Pagination>`). Header, widget, dan filter wajib non-scrolling.
- **Zero Shadow Invariant:** Dilarang `shadow*` di dalam `<MainPage>`; pakai `border-slate-200` + solid bg (`bg-white`/`bg-slate-50`). Shadow hanya untuk overlay melayang (`z-50` popover, modal, toast).
- **Spacing:** Antar-slot `<MainPage>` & jarak input form maks scale 2 (`gap-2`, `space-y-2`); padding/margin komponen baru maks scale 3 (`p-3`).
- **Ekstraksi `ActionBar`:** Ekstrak ke `Components/{Entity}Filter.vue` / `Filter.vue` (dilarang inline di `Index.vue` atau filter modal). Slot: `#filters`/`#left`, `#search`, `#tools` (`<ActionsDropdown label="Opsi Data" />`), `#create`/`#primary` (paling kanan).
- **Tinggi Seragam 30px:** Semua kontrol filter (`FilterSearch`, `FilterDropdown`, `FilterPresetDate`, `ExportDropdown`, `FilterSegmented`) & form `:size="'sm'"` wajib `h-[30px]`, `text-xs leading-4` (dilarang `sm:text-sm` pada trigger).

## 2. `<Table>`, 3-Tier Form, Unified Dropdown & `useFormDirtyGuard`
- **Tabel Utama (`@/Components/Tables/Table.vue`):** Dilarang `<table>` mentah & empty state manual di `<MainPage>`.
  - Single action: `@row-click="openDetail"` + `:action="false"`. Multi action (`>= 2`): `:action="true"` + `<template #actions="{ row }">`.
  - Anti-redundansi: aksi cetak/ekspor cukup di 1 lokasi (utamakan footer/header `PopUpPage`). Sort: `sortable: true` + `:sort` + `:sort-direction`.
- **3-Tier Forms (`@/Components/Form/`):** Dilarang `<input>`/`<select>`/`<textarea>` mentah. Error validasi wajib via `:error="form.errors.field"` (bukan `:feedback` yang netral).
  - Tier 1 (`<= 5` fields): flat vertikal; Tier 2 (`6-12`): 80/20 via `<DisclosureSection>`; Tier 3 (`> 12`): Create `<FormStepper>` vs Edit `<FormTabs>`, aksi di `#popUpFooter`.
  - Collapsible dengan `defaultOpen` dinamis wajib punya `watch(() => props.defaultOpen, val => { if (val) isOpen.value = true })`.
- **Unified Dropdown Stack (`@floating-ui/dom`):** `DropdownField`, `SearchableDropdownField`, `AsyncSelectField`, & `FilterDropdown` wajib memakai `useFloatingDropdown` + `DropdownOverlay` + `useDropdownKeyboard` (floating popover desktop, bottom sheet mobile). Dilarang raw `<select>`, popover `absolute` manual, atau nested `<button>` clear (`✕` wajib sibling `tabindex="-1"`). `AsyncSelectField` wajib `AbortController`. Detail di skill `domain-table-form-ux`.
- **Universal Tab & Keyboard Focus (Semua Form Tier 1/2/3 & Tabel):**
  - Urutan DOM = visual = `Tab` linear (dilarang `tabindex > 0` atau `tabindex="0"` pada wrapper non-interaktif). Aksi sekunder (clear `✕`, hapus baris, tooltip, link `"Pakai terakhir"`) wajib `tabindex="-1"`.
  - `Escape` dropdown hanya menutup dropdown + restore focus ke trigger (capture `stopImmediatePropagation`). `Tab`/`Shift+Tab` di `#search` portal menutup dropdown & memulihkan fokus (tidak kabur ke `<body>`).
  - Auto-focus awal hanya desktop non-coarse pointer (`shouldAutoFocusSearch()`). Collapsed `<DisclosureSection>` tidak ikut urutan `Tab`. `NumberField` tidak memblokir `Enter`/`Escape`/`Home`/`End`/shortcut modifier (`Ctrl/Cmd/Alt`), `inputmode="decimal"`, `selectOnFocus` (wajib di tabel editable). Error `422` membuka section & memfokuskan field invalid pertama (desktop); `Tab` setelah field terakhir mengalir ke `#popUpFooter`.
- **Dirty Guard (`useFormDirtyGuard`):**
  - `const isReady = ref(false); const { handleCancel, forceClose } = useFormDirtyGuard(form, isReady)`.
  - Tombol Batal panggil `handleCancel` (bukan `popUpStore.close()`); `onSuccess` panggil `forceClose()`. Submit: `{ preserveScroll: true, preserveState: true }`.
  - Disable simpan: `:disabled="form.processing || !form.isDirty"` (pengecualian: terima transfer, opname tanpa selisih, pelunasan pas).
  - Async edit load via `axios` dengan `watch` pembersih: isi `form.*` → `await nextTick()` → `form.defaults()` → `isReady.value = true`; guard seluruh `watch()` mutasi dengan `if (!isReady.value) return`.

## 3. Ergonomi Multi-Device & Standalone Viewport
- **Touch & Anti-Zoom:** Mobile `>= 44px` (`.touch-target`), Tablet `>= 36px`, Desktop `>= 28px`/30px; font input mobile `>= 16px` (`.form.adaptive` / `text-base sm:text-xs`); kolom sekunder `<Table>` pakai `show: 'md'`/`'lg'`.
- **Standalone Pages (Auth/Onboarding):** `h-screen h-svh max-h-svh w-full overflow-hidden`, flex column 3 bagian: Header (`shrink-0`), Content (`flex-1 min-h-0 flex flex-col justify-center overflow-y-auto no-scrollbar`, dilarang `my-auto`), Docked Footer (`shrink-0`, `safe-pb`, tombol `>= 44px`). `app.blade.php` wajib `viewport-fit=cover` & `overscroll-y-none`.

## 4. Drawer (`usePopUpStore`), Dialog (`useModalStore`), Tabel Drawer & Focus Ring
- **Drawer vs Modal:** Form/detail/pembayaran via `usePopUpStore` (`<PopUpPage>`, zero child outer padding). Konfirmasi/alert via `useModalStore` (`ModalContainer.vue`) — dilarang `<Modal :show="...">` lokal. Props wajib `confirmText` & `cancelText`, tipe `'danger' | 'warning' | 'info' | 'confirm' | 'success'` (dilarang `'error'` & `modalStore.addNotification(...)`). Review kustom: `modalStore.open({ component: markRaw(...), ... })`.
- **Tabel Side Drawer (`DrawerTableContainer` + Hybrid Breakpoint + Hybrid Inline Entry):**
  - Wajib **Single-Line Horizontally-Scrollable Table** (dilarang *stacked cards*). Bungkus `<table>` dengan `<DrawerTableContainer aria-label="..." :active-row-context="activeRowContext">` (**tanpa `tabindex="0"`** dan **tanpa** nested vertical scroll `max-h-*`/`overflow-y-auto`). `size: 'xl' | '2xl'` untuk form lebar.
  - `<thead>`: `bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap` (tanpa `sticky top-0`). `<tbody>`: single-line (`whitespace-nowrap`, `align-top`), nama panjang `max-w-[220px] truncate` + `:title`. Input sel: `@/Components/Form/` `size="sm"` **tanpa `label`** + `:error` inline; ringkasan total di luar `<table>`.
  - **Hybrid Inline Entry & ERP Flow:** Form pilih-item tampilkan `<InlineItemAddRow>` di bawah `<tbody>` (tambah via `push()`) + tombol sekunder **`Pilih Banyak`** (`ItemPickerModal` + `extraParams`); hubungkan `useTableKeyboardNav` (`Enter`/`Shift+Enter`, `ArrowUp`/`ArrowDown` vertikal pada `NumberField`, `sollu-cell-advance`, `:ref="el => (nav.tableBodyRef.value = el)"` untuk multi-tabel).
  - **Hybrid Breakpoint:** Ponsel `< 640px` non-sticky + Active-Row Context Bar (`sm:hidden`) + input `min-h-[38px]`/`1rem`; Tablet `>= 640px` `.table-sticky-col` sticky opaque + divider `[data-scrolled-x="true"]` + input `h-[30px]`/`text-xs`. Rincian lengkap di skill `domain-table-form-ux`.
- **Kredensial & Async In-Modal:** Kredensial sekali tampil wajib `closeOnBackdrop: false`, kotak `bg-slate-50 border-slate-200 select-all font-mono font-bold`, clipboard fallback `<textarea>` + `document.execCommand('copy')` (HTTP non-secure) + `toastStore.success()`. Jangan chain `modalStore.confirm` → `modalStore.open` untuk async (1 modal multi-state). Flash modal pasca-drawer dirender di `Index.vue`; modal kustom di atas drawer wajib intersep `Escape` (`capture: true`, `stopImmediatePropagation()`).
- **Focus Ring & Transition:** `outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out`. **Dilarang `transition-all`** pada kontrol form.
- **Template Access & Stepper Dokumen:** Pakai `v-can`, `v-feature` (`.hide` sidebar, `.mask` settings), `$can(...)`, `$hasFeature(...)`, `$feature(...)`. `<DocumentProgressStepper>` hanya jika atribut historis DB `requires_approval || status === Rejected || status === Voided`.
- **Async Drawer & Overlay History (`domain-drawer-ux`):** Dilarang `axios.get()` sebelum `popUpStore.open()` atau `*Wrapper.vue`; wajib `loader({ signal })`, `requestKey`, `skeleton: 'form' | 'detail' | 'table'`, `errorTitle` (tanpa meneruskan `AbortSignal` ke shared `inFlightPromise`). `<PopUpPage>`/`<Modal>` otomatis LIFO via `@/Support/overlay-history.js` (1 history entry per sesi drawer, dirty guard repush, `Escape` cek `!hasOverlayAbove(overlayId)`, override `:close-on-back` untuk modal kritis).
