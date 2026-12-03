# Rule 04: Standar Antarmuka Frontend & Ergonomi UI

## 1. Layout `<MainPage>`, Zero Shadow & `ActionBar`
- **5-Slot Baku `<MainPage>`:** `#header` (`MainPageHeader`), `#widgets` (KPI cards), `#filter` (`ActionBar`), default slot (konten scrollable/`<Table>`), `#footer` (`<Pagination>`). Header, widget, dan filter wajib non-scrolling.
- **Zero Shadow Invariant:** Dilarang class `shadow*` di dalam `<MainPage>`; gunakan border (`border-slate-200`) + solid bg (`bg-white`/`bg-slate-50`). Shadow hanya untuk overlay melayang (`z-50` popover, modal, toast).
- **Spacing:** Antarkomponen/slot `<MainPage>` & jarak input form maksimal scale 2 (`gap-2`, `space-y-2`); margin/padding komponen baru maksimal scale 3 (`p-3`).
- **Ekstraksi `ActionBar`:** Toolbar filter wajib diekstrak ke `Components/{Entity}Filter.vue` / `Filter.vue` (dilarang inline di `Index.vue` atau filter modal popup). Slot: `#filters`/`#left` (kiri), `#search`, `#tools` (`<ActionsDropdown label="Opsi Data" />`), `#create`/`#primary` (paling kanan).
- **Tinggi Seragam 30px:** Semua kontrol filter (`FilterSearch`, `FilterDropdown`, `FilterPresetDate`, `ExportDropdown`, `FilterSegmented`) & komponen form `:size="'sm'"` wajib tinggi `30px` (`h-[30px]`, `text-xs leading-4`, dilarang `sm:text-sm` pada trigger).

## 2. `<Table>`, 3-Tier Form & `useFormDirtyGuard`
- **Tabel (`@/Components/Tables/Table.vue`):** Dilarang `<table>` mentah dan empty state manual.
  - *Single Action:* Wajib `@row-click="openDetail"` dengan `:action="false"`.
  - *Multiple Actions (`>= 2` tombol):* Set `:action="true"` + `<template #actions="{ row }">`.
  - *Sort:* Set `sortable: true` pada header dan teruskan `:sort` + `:sort-direction`.
- **3-Tier Forms (`@/Components/Form/`):** Dilarang `<input>`/`<select>`/`<textarea>` mentah.
  - Tier 1 (`<= 5` fields): vertikal flat; Tier 2 (`6-12`): 80/20 via `<DisclosureSection>`; Tier 3 (`> 12`): Create `<FormStepper>` vs Edit `<FormTabs>`, tombol di `#popUpFooter`.
  - **Collapsible Reactivity:** Komponen collapsible dengan `defaultOpen` dinamis wajib punya `watch(() => props.defaultOpen, val => { if (val) isOpen.value = true })`.
- **Dirty Guard (`useFormDirtyGuard`):**
  - Gunakan `const isReady = ref(false); const { handleCancel } = useFormDirtyGuard(form, isReady)`.
  - Tombol Batal wajib panggil `handleCancel` (bukan `popUpStore.close()`); `onSuccess` wajib panggil `forceClose()`.
  - Tombol simpan: `:disabled="form.processing || !form.isDirty"` (pengecualian: konfirmasi penerimaan transfer, finalisasi opname tanpa selisih, pelunasan pas).
  - Setelah hidrasi data awal (`watch` / `onMounted` axios), wajib panggil `form.defaults()` sebelum `isReady.value = true`; guard seluruh `watch()` mutasi form dengan `if (!isReady.value) return`. Submit wajib `{ preserveScroll: true, preserveState: true }`.

## 3. Ergonomi Multi-Device & Standalone Viewport
- **Touch & Anti-Zoom:** Mobile `>= 44px` (`.touch-target`), Tablet `>= 36px`, Desktop `>= 28px`/30px; font input mobile `>= 16px` (`.form.adaptive` / `text-base sm:text-xs`); kolom sekunder pakai `show: 'md'`/`'lg'`.
- **Standalone Pages (Auth/Onboarding):** Container `h-screen h-svh max-h-svh w-full overflow-hidden`, 3-bagian flex column: Header (`shrink-0`), Content (`flex-1 min-h-0 flex flex-col justify-center overflow-y-auto no-scrollbar`, dilarang `my-auto`), Docked Footer (`shrink-0`, `safe-pb`, tombol `>= 44px`). `app.blade.php` wajib `viewport-fit=cover` & `<body class="... overscroll-y-none">`.

## 4. Drawer (`usePopUpStore`), Dialog (`useModalStore`), Modal Kredensial & Focus Ring
- **Drawer vs Modal:** Formulir/detail/pembayaran wajib via `usePopUpStore` (`<PopUpPage>`, zero child outer padding). Konfirmasi/alert wajib via `useModalStore` (`ModalContainer.vue`) — dilarang tag `<Modal :show="...">` lokal.
  - Properti wajib `confirmText` & `cancelText` (dilarang `confirmButtonText`); tipe `'danger' | 'warning' | 'info' | 'confirm' | 'success'` (dilarang `'error'`). Konten review kustom: `modalStore.open({ component: markRaw(...), ... })`.
- **Kredensial & Async In-Modal:**
  - Modal kredensial sekali tampil wajib `closeOnBackdrop: false`, kotak `bg-slate-50 border-slate-200 select-all font-mono font-bold`.
  - Salin ke clipboard wajib punya fallback `<textarea>` + `document.execCommand('copy')` untuk HTTP non-secure (`http://app.sollu.test`), plus feedback visual + `toastStore.success()`.
  - Jangan chain `modalStore.confirm` $\rightarrow$ `modalStore.open` untuk proses async (gunakan 1 komponen modal multi-state).
  - Modal flash pasca-drawer (`EmployeeCredentialsModal.vue`) dirender di `Index.vue` (pantau `[flash, () => popUpStore.activePopUp.isVisible]`), bukan di dalam `<PopUpPage>`. `<Modal>` kustom di atas drawer wajib intersep `Escape` (`capture: true`, `e.stopImmediatePropagation()`).
- **Focus Ring & Anti-Flash Transition:** Semua form control & kartu selektor scrollable wajib `outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main` dan `transition-colors duration-200 ease-in-out`. **DILARANG `transition-all`** pada kontrol formulir.
- **Template Access Helpers:** Gunakan `v-can`, `v-feature` (`.hide` di sidebar, `.mask` di settings; jangan panggil `usePlanFeature` manual di script), serta `$can(...)`, `$hasFeature(...)`, `$feature(...)`.
