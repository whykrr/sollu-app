# Rule 01: Filosofi UX, Prinsip Pengguna & Standar Wording

> **"Jangan membuat user belajar cara kerja aplikasi; buat aplikasi mengikuti cara kerja user."**
> Bahasa antarmuka: **Indonesia** yang ramah, santai, lugas, profesional (*"Kamu"*, *"Tokomu"*, *"Bisnismu"*), tanpa jargon database atau slang berlebihan (*"bgt"*, *"gak jelas"*). Rujukan lengkap: `docs/ux-wording.md`.

## 1. 15 Prinsip UX & Invarian Teknis
1. **Mudah di-Setup:** Onboarding ringkas, default settings per `BusinessType`, form awal minimal.
2. **Mudah Dioperasikan:** Transisi SPA Inertia, shortcut kasir, barcode scanner.
3. **Interface Tidak Ambigu:** Label aksi eksplisit (`"+ Tambah Produk"`, `"Simpan Perubahan"`), badge semantik dari Enum.
4. **Ergonomi Multi-Device:** Target sentuh Mobile `>= 44px` (`.touch-target`), Tablet `>= 36px`, Desktop `>= 28px`/30px; font mobile `>= 16px` (`.form.adaptive`); submit di `#popUpFooter`; halaman standalone (`h-svh`, docked footer).
5. **Sederhana (Zero Shadow):** Bebas `shadow-*` di `<MainPage>` (pakai `border-slate-200` + bg solid), sticky header non-scrolling, kolom sekunder `show: 'md'`.
6. **Bahasa Familiar:** Gunakan *"Sampah"*, *"Pulihkan"*, *"Draf"*, *"Unduh"*; ganti error teknis dengan pesan solutif.
7. **Sistem Konsisten:** `<MainPage>` 5-slot, `ActionBar`, form `@/Components/Form/`.
8. **Smart Default:** Outlet aktif terpilih otomatis, preset tanggal `'this_month'`, auto-generate SKU bila kosong.
9. **Minim Langkah:** Single action `@row-click` (`:action="false"`), live search debounced, ekspor/impor di `<ActionsDropdown label="Opsi Data" />`.
10. **Progressive Disclosure:** 3-Tier Form (`<= 5` flat, `6-12` via `<DisclosureSection>`, `> 12` Create Stepper vs Edit Tabs).
11. **Mencegah Kesalahan:** `useFormDirtyGuard`, dialog konfirmasi aksi destruktif, `:disabled="form.processing"`.
12. **Mudah Diperbaiki:** Soft Deletes (`deleted_at`) & tombol Pulihkan di `FilterTrashData`.
13. **Feedback Instan:** Toast via `ResourceMessage`, skeleton loader async, error validasi inline.
14. **Alur Adaptif:** Opname tanpa hard-lock, Partial GR, split bill kasir.
15. **Wording Konsisten:** Gunakan kosakata operasional lapangan yang tepat.

## 2. Copywriting Do's & Don'ts
| Konteks | ❌ Dilarang | ✅ Gunakan |
| :--- | :--- | :--- |
| **Sapaan** | "Pengguna yang terhormat", "User" | "Kamu", "Tokomu", "Bisnismu" |
| **Empty State CTA** | "Silakan klik tombol di bawah untuk input" | "Yuk, tambah produk pertamamu!" |
| **Validasi** | "Field 'price' is required." | "Harga jual belum diisi nih." |
| **Konfirmasi Hapus** | "Apakah Anda yakin ingin mendelete record?" | "Hapus Produk Ini? Data akan dipindah ke sampah." |
| **Soft Delete / Restore** | "Recycle Bin" / "Record restored." | "Data dipindah ke sampah." / "Data berhasil dikembalikan." |
| **Unduh** | "File downloaded." | "Laporan berhasil diunduh." |
