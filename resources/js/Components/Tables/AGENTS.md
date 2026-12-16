---
trigger: always_on
---

# Standar Komponen Tabel (`@/Components/Tables/`)

## 1. Tabel Halaman Utama (`<Table>` di `<MainPage>`)
- **Dilarang `<table>` mentah & empty state manual** di `<MainPage>` (empty state sudah ditangani terpusat di `Table.vue`).
- **Single Action vs Multiple Actions:**
  - *Single action:* `@row-click="openDetail"` dengan `:action="false"` (default, tampil elipsis). Dilarang `:action="true"` hanya untuk 1 tombol.
  - *Multiple actions (`>= 2` tombol):* `:action="true"` + `<template #actions="{ row }">`. Jangan duplikasi tombol cetak/ekspor antara `#actions` dan `DetailPopUp`.
- **Sortable Header (`headers` + Backend):**
  - Frontend: set `sortable: true` pada `headers` (kolom sekunder pakai `show: 'md'`/`'lg'`), teruskan `:sort="params?.sort ?? 'updated_at'"` & `:sort-direction="params?.direction ?? 'desc'"`. `Table.vue` otomatis melakukan toggle `asc`/`desc` & `router.get(..., { page: 1, sort, direction }, { preserveState: true, preserveScroll: true })`.
  - Backend: model pakai trait `App\Trait\SortableModel` + `protected array $sortable = [...]`; `FormRequest` validasi `sort` & `direction` (`in:asc,desc`); Controller rantai `->sortable(...)` & kirim `params`.
- **Pagination & Filter Sync:** Taruh `<Pagination :meta="items.meta || items" />` di `<template #footer>`. Sync filter live dengan `debounce(..., 500)` + `page: 1` + `{ preserveState: true, preserveScroll: true }`.

## 2. Tabel di Dalam Side Drawer (`DrawerTableContainer`, `InlineItemAddRow`, ERP Flow)
Untuk seluruh tabel data/line-item di dalam `<PopUpPage>`, ikuti satu standar baku (rincian penuh & contoh kode di skill **`domain-table-form-ux`**):
- **Single-Line Horizontally-Scrollable Table** (dilarang *stacked cards*): bungkus `<table>` dengan `<DrawerTableContainer aria-label="..." :active-row-context="activeRowContext">`. **Dilarang `tabindex="0"`** pada wrapper scroll (menjebak `Tab`) dan **dilarang** nested vertical scroll (`max-h-*`, `overflow-y-auto`).
- **Header & Baris:** `<thead>` tanpa `sticky top-0`; `<tbody>` single-line (`whitespace-nowrap align-top`), nama panjang `max-w-[220px] truncate` + `:title`. Kontrol input `size="sm"` tanpa `label` + `:error` inline; ringkasan total di luar `<table>`.
- **Hybrid Inline Entry:** Form pilih-item selalu menampilkan `<InlineItemAddRow>` (`<tr data-nav-row="add">`) di bawah `<tbody>` (tambah via `push()`) + tombol sekunder **`Pilih Banyak`** (`ItemPickerModal` + `extraParams`).
- **Keyboard ERP (`useTableKeyboardNav`):** Pasang `ref="tableBodyRef"` (multi-tabel: `:ref="el => (nav.tableBodyRef.value = el)"`), `data-nav-row="idx"`, `:select-on-focus="true"` pada `NumberField`, dan `tabindex="-1"` pada tombol hapus/helper.
- **Hybrid Breakpoint:** Ponsel `< 640px` non-sticky + Active-Row Context Bar (`sm:hidden`) + input `min-h-[38px]`/`1rem`; Tablet `>= 640px` `.table-sticky-col` sticky opaque + divider `[data-scrolled-x="true"]` + input `h-[30px]`/`text-xs`.
