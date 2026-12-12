---
name: domain-inventory
description: >-
    Knowledge and standards for Inventory Domain in Sollu App. Covers InventoryItem, InventoryBalance
    (Moving Average), InventoryMovement ledger, StockAvailabilityService (anti-race stock guard & 422 errors),
    centralized negative stock policy (allow_negative_stock), StockAdjustment, StockOpname, StockTransfer,
    PurchaseOrder, GoodsReceipt, PurchaseReturn, Stock Freeze Guard, Segregation of Duties (SoD), and Fast-Path Directory Cheatsheet.
    Activate whenever working on inventory, stock availability/validation, negative stock policy, stock costing,
    transfers, opname, goods receipt, supplier returns, or inventory settings.
---

# Domain Skill: Modul Inventori (Inventory Domain)

Panduan dan aturan baku rekayasa perangkat lunak khusus **Modul Inventory** pada **Sollu App**.

---

## 1. Ringkasan Domain & Matriks Entitas

Semua entitas inventori berada dalam namespace backend `App\Models\Inventory\` dan terisolasi secara multi-tenant (`business_id` dan `outlet_id`).

```
┌──────────────────────────────────────────────────────────────────────────────────┐
│                             Inventory Domain Map                                 │
├────────────────────────┼─────────────────────────────────────────────────────────┤
│ InventoryItem          │ Master item inventori (bahan baku, barang jadi, SKU)     │
│ InventoryBalance       │ Saldo stok berjalan per Outlet (current_stock, costs)    │
│ InventoryMovement      │ Buku besar mutasi stok immutable (in, out, diff, cogs)  │
│ StockAdjustment (+Item)│ Penyesuaian stok draf/approval (waste, expired, damage) │
│ StockOpname (+Item)    │ Stock opname fisik, selisih sistem vs aktual, audit     │
│ StockTransfer (+Item)  │ Transfer stok hybrid (direct 1-step, in-transit 2-step) │
│ StockConversion (+Item)│ Konversi stok antar-SKU (dalam/lintas outlet) → lihat domain-stock-conversion │
│ PurchaseOrder (+Item)  │ Pengadaan PO dari Supplier (ordered, received, layers)  │
│ GoodsReceipt (+Item)   │ Penerimaan fisik PO bertahap / multi-GR di outlet       │
│ PurchaseReturn (+Item) │ Retur barang pembelian ke pemasok terikat GR item       │
│ Supplier               │ Data vendor/pemasok dan kebijakan `return_period_days`  │
│ Outlet.is_stock_frozen │ Status pembekuan transaksi stok outlet saat audit       │
└────────────────────────┴─────────────────────────────────────────────────────────┘
```

### Tabel Relasi & Field Kunci

| Model | Tabel Database | Kunci Partisi Multi-Tenant | Karakteristik Kunci |
| :--- | :--- | :--- | :--- |
| `InventoryItem` | `inventory_items` | `business_id` | SKU, Barcode, UOM/Satuan, Minimum Stock, Tipe (Bahan Baku / Produk Jadi). |
| `InventoryBalance` | `inventory_balances` | `business_id`, `outlet_id` | `current_stock`, `average_cost`, `last_cost`, `total_value`. |
| `InventoryMovement` | `inventory_movements` | `business_id`, `outlet_id` | Immutable Ledger ($timestamps = false): `movement_type`, `qty_change`, `stock_before`, `stock_after`, `unit_cost`, `total_cost`, `balance_value_after`. |
| `StockAdjustment` | `stock_adjustments` | `business_id`, `outlet_id` | Status transition: `Draft` (`Draf`) $\rightarrow$ `PendingApproval` (`Pengajuan`, `requires_approval = true`) $\rightarrow$ `Approved` (`Selesai`) / `Rejected` (`Ditolak`) / `Voided` (`Dibatalkan`). Mode fleksibel/bypass: langsung `Approved` (`Selesai`, `requires_approval = false`). |
| `StockOpname` | `stock_opnames` | `business_id`, `outlet_id` | Status transition: `InProgress` $\rightarrow$ `PendingApproval` $\rightarrow$ `Approved` / `Rejected`. |
| `StockTransfer` | `stock_transfers` | `business_id` (`from_outlet_id`, `to_outlet_id`) | Hybrid mode: `direct` (1-Step) vs `two_step` (2-Step). Status: `Pending` $\rightarrow$ `Approved` $\rightarrow$ `InTransit` $\rightarrow$ `Completed` / `Rejected` / `Void`. Audit fields: `shipped_at`, `shipped_by`, `received_at`, `voided_at`, `voided_by`, `void_reason`. |
| `StockTransferItem`| `stock_transfer_items` | N/A (via transfer) | `qty`, `qty_received`, `unit_cost` (HPP pengiriman), `qty_difference` (selisih transit), `difference_reason`. |
| `PurchaseOrder` | `purchase_orders` | `business_id`, `outlet_id` | Status transition: `Draft` $\rightarrow$ `Ordered` $\rightarrow$ `Received` / `Partial` / `Cancelled` / `Void`. |
| `GoodsReceipt` | `goods_receipts` | `business_id`, `outlet_id` | Relasi ke `purchase_order_id`, nomor penerimaan `receipt_number`, pencatatan tanggal penerimaan `received_at`. |
| `PurchaseReturn` | `purchase_returns` | `business_id`, `outlet_id` | Relasi ke `purchase_order_id`, nomor retur `return_number`, item terikat `goods_receipt_item_id`. |
| `Supplier` | `suppliers` | `business_id` | Master vendor pemasok dengan batasan `return_period_days` (hari). |

---

## 2. Enums sebagai Single Source of Truth (No Magic Strings)

DILARANG KERAS menggunakan string literal untuk memvalidasi tipe atau status inventori.

### Matriks Enum Resmi Modul Inventori

| Enum PHP (`app/Enums/`) | Kasus / Nilai yang Tersedia | Penggunaan Utama |
| :--- | :--- | :--- |
| `InventoryMovementType` | `PurchaseIn`, `AdjustmentIn`, `AdjustmentOut`, `OpnameSurplus`, `OpnameDeficit`, `TransferIn`, `TransferOut`, `SalesOut`, `Waste`, `ReturnIn`, `ReturnOut`, `InitialStock` | Jenis mutasi pada buku besar `InventoryMovement`. |
| `AdjustmentReason` | `Damage`, `Lost`, `Expired`, `Correction`, `Waste`, `Other` | Alasan penyesuaian stok pada `StockAdjustment`. |
| `AdjustmentStatus` | `Draft` (`Draf`), `PendingApproval` (`Pengajuan`), `Approved` (`Selesai`), `Rejected` (`Ditolak`), `Voided` (`Dibatalkan`) | Status siklus hidup `StockAdjustment`. |
| `StockOpnameStatus` | `InProgress`, `PendingApproval`, `Approved`, `Rejected` | Status siklus hidup `StockOpname`. |
| `StockTransferMode` | `DIRECT` (`direct`), `TWO_STEP` (`two_step`) | Mode mutasi antar-outlet: 1-Langkah instan vs 2-Langkah Kirim-Terima. |
| `StockTransferStatus` | `Pending`, `Approved`, `InTransit`, `Completed`, `Rejected`, `Void` | Status siklus hidup `StockTransfer`. |
| `PurchaseOrderStatus` | `Draft`, `Ordered`, `Received`, `Partial`, `Cancelled`, `Void` | Status pengadaan barang `PurchaseOrder`. |
| `FeatureEnum` (Gating) | `DOUBLE_AUTHORIZATION` (`double_authorization`) | Prasyarat paket SaaS untuk mengaktifkan validasi supervisi / SoD. |

---

## 3. Invarian Kritis Costing Engine & COGS (Valuasi Stok)

Semua operasi penambahan, pengurangan, atau penyesuaian stok **WAJIB** melalui `App\Services\App\Inventory\InventoryCostingService`.

### 3.1. Aturan Stok Masuk (`recordIncomingStock`)
1. **Pembaruan Saldo (`InventoryBalance`):**
   - Hitung Moving Average baru: jika `current_stock <= 0`, gunakan `incoming_cost`; selain itu `new_avg = ((current_stock * current_avg) + (incoming_qty * incoming_cost)) / (current_stock + incoming_qty)`.
   - Update `current_stock += incoming_qty`, `average_cost = new_avg`, `last_cost = incoming_cost`, `total_value = max(0, current_stock * new_avg)`.
2. **Pencatatan Ledger (`InventoryMovement`):**
   - Catat baris dengan `qty_change = +incoming_qty`, `unit_cost = incoming_cost`, `total_cost = incoming_qty * incoming_cost`, serta relasi polimorfik `reference`.

### 3.2. Aturan Stok Keluar (`recordOutgoingStock`)
1. **Alokasi HPP / COGS:**
   - **Moving Average (Metode Tunggal):** Gunakan `average_cost` saat ini (fallback `last_cost`) dikalikan `qty`.
2. **Pembaruan Saldo:**
   - `current_stock -= outgoing_qty`, `total_value = max(0, current_stock * current_avg)`.
3. **Pencatatan Ledger:**
   - Catat baris dengan `qty_change = -outgoing_qty`, `unit_cost = unit_cogs`, `total_cost = total_cogs`.

### 3.3. Aturan Mutasi Stok Antar-Outlet (`StockTransferService`)
Mendukung model hybrid standar industri (Accurate, Jurnal, Odoo):

1. **Mode 1-Step (`StockTransferMode::DIRECT` / Transfer Langsung):**
   - **Tanpa Supervisi (Fleksibel):** Sekali simpan langsung mengeksekusi `recordOutgoingStock(fromOutlet, TransferOut)` dan `recordIncomingStock(toOutlet, TransferIn)` secara atomik. Status langsung `Completed`.
   - **Dengan Supervisi:** Dibuat sebagai `Pending`. Saat supervisor menyetujui (`approveTransfer`), kedua mutasi dieksekusi secara atomik dan status menjadi `Completed`.
2. **Mode 2-Step (`StockTransferMode::TWO_STEP` / Kirim & Terima):**
   - **Pengiriman (`shipTransfer`):** Memotong stok outlet asal seketika via `recordOutgoingStock(fromOutlet, TransferOut)`. Menyimpan `unit_cost` pada baris item transfer. Status menjadi `InTransit`. Menghilangkan anomali *phantom stock* di pengirim.
   - **Penerimaan (`completeTransfer`):** Outlet tujuan menerima kuantitas riil via `recordIncomingStock(toOutlet, TransferIn)` menggunakan `unit_cost` saat barang dikirim. Jika ada selisih hilang/rusak di jalan, tercatat pada `stock_transfer_items.qty_difference` dan `difference_reason`. Status menjadi `Completed`.
3. **Mesin Pembalik / Reversal Engine (`voidTransfer`):**
   - **Status `Pending` / `Approved`:** Pembatalan draf tanpa pergerakan stok. Status `Void`.
   - **Status `InTransit`:** Mengembalikan kuantitas stok ke outlet asal (`recordIncomingStock(fromOutlet, TransferIn)`). Status `Void`.
   - **Status `Completed`:** Memvalidasi saldo outlet tujuan mencukupi ($\ge$ `qty_received`), lalu mengeksekusi mutasi pembalik simetris (potong tujuan `TransferOut`, kembalikan ke asal `TransferIn`). Status `Void`.

### 3.4. Aturan Penerimaan Barang, Retur, & Void Purchase (`GoodsReceiptService` & `PurchaseReturnService`)
1. **Penerimaan Barang (`GoodsReceiptService`):**
   - Mendukung penerimaan bertahap (*partial receiving*). Setiap penerimaan menghasilkan dokumen `GoodsReceipt` dan memicu `recordIncomingStock(..., InventoryMovementType::PurchaseIn)` sesuai kuantitas riil yang diterima.
   - Status PO diperbarui otomatis: `Partial` jika belum seluruh item diterima, dan `Received` jika seluruh kuantitas terpenuhi.
2. **Retur Pembelian (`PurchaseReturnService`):**
   - Retur barang WAJIB merujuk pada `goods_receipt_item_id` aktif dan tidak melebihi selisih kuantitas yang diterima dikurangi retur sebelumnya.
   - Validasi batas periode retur (`Supplier.return_period_days`): retur ditolak jika melebihi batas waktu sejak tanggal penerimaan.
   - Retur memicu `recordOutgoingStock(..., InventoryMovementType::ReturnOut)` untuk memotong saldo stok fisik dan mengurangi kuantitas layer terkait.
3. **Void Purchase Order & Void Goods Receipt:**
   - Void Goods Receipt membalikkan stok masuk dengan menerbitkan mutasi keluar pembalik.
   - Pembatalan seluruh PO (`PurchaseStatus::Voided`) mengunci transaksi dari seluruh aksi lanjutan.

### 3.5. Aturan Baku Stok Awal (Initial Stock & Grace Period Invariant)
1. **Wajib Costing Engine:**
   - Seluruh inisialisasi stok awal **WAJIB** melalui `InventoryCostingService::recordIncomingStock()` atau `InventoryCostingService::updateInitialStock()`.
   - **DILARANG KERAS** memanipulasi database secara langsung pada `inventory_balances` yang membypass `InventoryCostingService` dan ledger `InitialStock`.
2. **Invarian Grace Period:**
   - Pembaruan kuantitas atau HPP stok awal hanya diizinkan jika item belum pernah memiliki mutasi operasional lanjutan selain `InitialStock`. Jika sudah ada mutasi operasional, stok awal **Terkunci** (*readonly*) dan revisi fisik WAJIB melalui Penyesuaian Stok (*Stock Adjustment*).

---

## 4. Pembekuan Stok Outlet & Kebijakan Supervisi / SoD

### 4.1. Pembekuan Stok Outlet (Stock Freeze Guard)
Outlet dapat dibekukan (`is_stock_frozen = true`) untuk keperluan stock opname atau audit fisik.
1. Semua mutasi stok (Penyesuaian Stok, Transfer, PO Receive, Void) WAJIB memeriksa status pembekuan via `$this->stockFreezeService->assertNotFrozen($outlet)`.
2. Middleware route: `stock.not.frozen`.
3. Transfer stok memeriksa outlet relevan secara kontekstual (asal dan/atau tujuan sesuai aksi yang dieksekusi).

### 4.2. Kebijakan Supervisi & Pemisahan Tugas (Segregation of Duties / SoD)
Dievaluasi terpusat via `App\Services\App\Inventory\InventorySodService`:
1. **Hierarki Evaluasi Gating:**
   - **Tier Plan:** `$business->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)`.
   - **Master Toggle SSOT:** `$business->settings['inventory_sod']['is_enabled']` (fallback `false` jika `null`).
   - Jika salah satu tidak aktif $\rightarrow$ **Mode Fleksibel Aktif** (alur validasi supervisi dipotong, dokumen dapat langsung diterapkan/disetujui).
2. **Otorisasi Supervisi:**
   - Pengguna yang melakukan validasi, persetujuan, penolakan, atau pembatalan dokumen wajib memiliki hak akses supervisi (`PermissionEnum::INVENTORY_..._VALIDATE`).
3. **Pemisahan Tugas (SoD Rules):**
   - **Adjustment:** Draf creator dilarang menyetujui drafnya sendiri.
   - **Opname:** Petugas hitungan fisik dilarang menyetujui opname.
   - **Transfer Approval:** Pengaju transfer dilarang menyetujui transfer.
   - **Transfer Receive:** Pengirim dilarang mengeksekusi penerimaan di outlet tujuan.
   - **PO Receive:** Pembuat PO dilarang mencatat penerimaan fisik barang.
   - **Bypass Akun Utama (Root User):** Pengguna dengan `is_root_user === true` memiliki hak bypass mutlak dari seluruh aturan SoD di atas dan validasi wewenang supervisi, terlepas dari apakah flag `allow_owner_bypass` toko bernilai aktif atau tidak.
   - **DILARANG KERAS** menulis pengecekan manual di controller. WAJIB panggil `InventorySodService`.

### 4.3. Validasi Ketersediaan Stok, Anti-Race Lock & Kebijakan Stok Minus

1. **SSOT Pengecekan Stok (`StockAvailabilityService`):**
   - Semua pemotongan stok server-side (Sales Invoice, Stock Adjustment/Transfer/Conversion, Purchase Return, GR/PO Void, POS online guard) **WAJIB** menggunakan `App\Services\App\Inventory\StockAvailabilityService` (`check()` / `assertAvailable()`), dilarang cek `current_stock` ad-hoc atau memakai flag bypass TOCTOU di luar transaksi.
   - Kirim daftar `App\DTOs\Inventory\StockDemandItem` (skip otomatis jika `trackInventory = false`, `inventoryItemId === ''`, atau `qty <= 0`). Service mengagregasi permintaan per `inventory_item_id` (mencegah duplikat SKU/komponen resep lolos parsial) lalu membandingkan saldo dengan toleransi `epsilon = 0.0001`.
2. **Anti-Race Condition & Anti-Deadlock Lock:**
   - Wajib dieksekusi di dalam `DB::transaction()`. `lockBalances()` / `lockMultipleOutletBalances()` menormalkan & mengurutkan UUID secara deterministik (`ORDER BY inventory_item_id ASC` / `ORDER BY outlet_id, inventory_item_id ASC`) sebelum `lockForUpdate()`, dan hasil `$balances` diteruskan sebagai `preloadedBalances` ke `InventoryCostingService`.
   - `InventoryCostingService::resolveLockedBalance()` mengunci row via `lockForUpdate()`. Jika baris `InventoryBalance` belum ada, pembuatan awal dijalankan dalam nested `DB::transaction()` (PostgreSQL savepoint) dan menangkap `UniqueConstraintViolationException|QueryException` untuk fallback `lockForUpdate()->firstOrFail()`.
3. **Form Validation Error `422` (Anti-Discord Alert):**
   - Kekurangan stok **WAJIB** melempar `App\Exceptions\Transaction\InsufficientStockException` (`extends Illuminate\Validation\ValidationException`, HTTP `422`, key default `'items'`, tersedia factory `forItem()` dan `forShortages()`) agar `ExceptionHandler::shouldAlertDiscord()` tidak mengirim alert ke Discord.
   - Controller yang memiliki `catch (\Throwable)` **WAJIB** menangkap dan melempar ulang `ValidationException` terlebih dahulu (`catch (ValidationException $e) { throw $e; }`) sebelum fallback error generik.
4. **Kebijakan Stok Minus Terpusat (`allow_negative_stock`):**
   - **SSOT Bisnis:** `business.settings['inventory']['allow_negative_stock']` (default `false` jika belum dikonfigurasi), diakses melalui `Business::getInventoryStockSettings()`, `Business::isNegativeStockAllowed(): ?bool`, dan `Outlet::isNegativeStockAllowed(): bool` (memiliki fallback ke legacy `outlet_settings` kategori `'pos'`/`'sales'` hanya saat setting bisnis masih `null`).
   - **Mutasi Tunggal & Realtime Sync:** Hanya diubah melalui `InventorySettingController::updateStock()` (`UpdateInventoryStockSettingRequest`, route `settings.inventory.stock.update`, tab *Kebijakan Stok* di `Settings/Inventory/Index.vue`). Perubahan `Business` otomatis memicu `UserCacheObserver` untuk mengirim `PosCatalogNudgeEvent` (`setting`) ke semua outlet.
   - **Kompatibilitas Klien:** Toggle penulisan dihapus dari Sales & POS Settings, tetapi `PosSettingsPayloadBuilder` dan `SalesInvoiceSettingResolver` tetap menyertakan key `allow_negative_stock` (dibaca dinamis dari `Outlet::isNegativeStockAllowed()`).

---

## 5. Komunikasi Lintas Modul & Integrasi Penjualan (Decoupling)

1. **LARANGAN KERAS MUTASI LANGSUNG:** Modul POS / Kasir / Penjualan dilarang mutasi langsung ke `inventory_balances` atau `inventory_movements`.
2. **Pemotongan Stok:** Transaksi memanggil `InventoryDeductionService` atau melempar Domain Event (`TransactionCompleted`).
3. **Resep / Bahan Baku:** Diproses secara transaksional per bahan penyusun dengan mencatat movement `InventoryMovementType::SalesOut`.

---

## 6. Standar Backend & Frontend Khusus Inventori

1. **Thin Controller:** Controller di `app/Http/Controllers/App/Inventory/` hanya menangani HTTP request, otorisasi, memanggil Service, dan merender respons.
2. **Database Transaction:** Setiap mutasi di Service Layer WAJIB dibungkus `DB::transaction(function () { ... })`.
3. **Anti Over-Fetching:** `index()` HANYA paginasi ringkasan. Detail cost layer & riwayat pergerakan dimuat on-demand via `show()` / PopUp drawer.
4. **Layout Halaman:** Menggunakan `<MainPage>`, `ActionBar` diekstrak ke `{Entity}Filter.vue`, single action row click `@row-click="openDetail"` dengan `:action="false"` (atau `:action="true"` hanya jika terdapat aksi status kontekstual seperti `Edit` / `Review`; hindari duplikasi tombol Cetak di tabel jika sudah tersedia di `DetailPopUp`).
5. **Stepper Dokumen Kondisional:** Pada `AdjustmentDetailPopUp.vue`, render `<DocumentProgressStepper>` (`Draf` $\rightarrow$ `Pengajuan` $\rightarrow$ `Selesai`) hanya jika `requires_approval === true` atau berstatus `Rejected`/`Voided` (agar dokumen tanpa persetujuan yang di-Void tetap menampilkan Alert Banner Void).
6. **Otorisasi & Permission Penyesuaian Stok (`FeatureEnum::STOCK_ADJUSTMENTS`):** `view` (`inventory.adjust.view` $\rightarrow$ lihat & cetak PDF), `create` (`inventory.adjust.create` $\rightarrow$ buat), `update` (`inventory.adjust.update` $\rightarrow$ edit & ajukan draf), `delete` (`inventory.adjust.delete` $\rightarrow$ hapus draf & void dokumen selesai), `validate` (`inventory.adjust.validate` $\rightarrow$ setujui/tolak pengajuan). Gunakan `useAuth().can` agar `is_root_user` (`['*']`) selalu terdukung.

---

## 7. Peta Alur Cepat Modul Inventori (Anti-Scan Cheatsheet & Directory Map)

Gunakan tabel ini sebagai panduan langsung untuk menghindari pencarian luas (*full codebase scan*) saat mengerjakan fitur inventori.

| Sub-Fitur | Route File & Prefix | Controller | Form Request | Service Layer Utama | PopUp / View Frontend |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Penyesuaian Stok** | `routes/app/inventories.php`<br>`/inventories/adjustments` | `StockAdjustmentController` | `StoreStockAdjustmentRequest`<br>`UpdateStockAdjustmentRequest`<br>`RejectStockAdjustmentRequest` | `StockAdjustmentService` | `Adjustment/Index.vue`<br>`Adjustment/Components/AdjustmentDetailPopUp.vue` |
| **Stock Opname** | `routes/app/inventories.php`<br>`/inventories/stock-opnames` | `StockOpnameController` | `StoreStockOpnameRequest`<br>`UpdateStockOpnameRequest` | `StockOpnameService` | `StockOpname/Index.vue`<br>`StockOpname/Components/OpnameDetailPopUp.vue` |
| **Mutasi Stok (Transfer)** | `routes/app/inventories.php`<br>`/inventories/stock-transfers` | `StockTransferController` | `StoreStockTransferRequest`<br>`ProcessStockTransferRequest`<br>`VoidStockTransferRequest` | `StockTransferService` | `Transfer/Index.vue`<br>`Transfer/Components/TransferDetail.vue`<br>`Transfer/Components/TransferForm.vue`<br>`Transfer/Components/TransferReceiveForm.vue` |
| **Konversi Stok** | `routes/app/inventories.php`<br>`/inventories/conversions` | `StockConversionController` | `StoreStockConversionRequest`<br>`UpdateStockConversionRequest` | `StockConversionService` | `Conversion/Index.vue`<br>Lihat skill `domain-stock-conversion` |
| **Pengadaan & GR** | `routes/app/inventories.php`<br>`/inventories/purchases` | `StockPurchasesController` | `StorePurchaseOrderRequest`<br>`StoreGoodsReceiptRequest` | `PurchaseOrderService`<br>`GoodsReceiptService`<br>`PurchaseReturnService` | `Purchase/Index.vue`<br>`Purchase/Components/Detail.vue` |
| **Pembekuan Stok** | `routes/app/inventories.php`<br>`/inventories/outlets/{outlet}/freeze` | `OutletFreezeController` | N/A (Inline toggle) | `StockFreezeService` | `Components/Inventory/FreezeStockPopUp.vue` |
| **Pengaturan Inventori (Stok & SoD)** | `routes/app/settings.php`<br>`/settings/inventory` (`settings.inventory.stock.update`) | `InventorySettingController` | `UpdateInventoryStockSettingRequest`<br>`UpdateInventorySodSettingRequest` | `InventorySodService` | `Pages/App/Settings/Inventory/Index.vue` |
| **Validasi & Lock Stok** | Internal Service | N/A | N/A | `StockAvailabilityService`<br>DTO: `StockDemandItem`, `StockCheckResult`, `StockShortage`<br>Exception: `InsufficientStockException` (422) | Error form inline key `items` |
| **Costing & Buku Besar** | Internal Service | N/A | N/A | `InventoryCostingService` | Relasi ke `InventoryMovement`, `InventoryBalance` |

### State Transitions Cepat:
- **Adjustment:** `Draft` (bisa edit/hapus) $\rightarrow$ `PendingApproval` (`Pengajuan`, `requires_approval = true`) $\rightarrow$ `Approved` (`Selesai`, mutasi terbit) / `Rejected` $\rightarrow$ `Voided` (reversal). Fleksibel/bypass: langsung simpan & terapkan (`Approved` / `Selesai`, `requires_approval = false`, tanpa stepper).
- **Opname:** `InProgress` $\rightarrow$ `PendingApproval` $\rightarrow$ `Approved` (rekonsiliasi varian terbit). Fleksibel: langsung selesaikan opname.
- **Transfer 1-Step:** `Pending` $\rightarrow$ `Approved` $\rightarrow$ `Completed` (mutasi asal & tujuan tuntas). Fleksibel: langsung `Completed`.
- **Transfer 2-Step:** `Pending` $\rightarrow$ `Approved` $\rightarrow$ `InTransit` (asal terpotong) $\rightarrow$ `Completed` (tujuan terima + selisih).
- **Void Transfer:** Dari `InTransit` (kembalikan asal) atau `Completed` (storno simetris asal $\leftrightarrow$ tujuan) $\rightarrow$ `Void`.
