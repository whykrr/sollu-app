---
name: domain-stock-conversion
description: >-
  Zero-scan reference for Stock Conversion (Konversi Stok) in Sollu App (Backend + Cloud Web + POS API V2).
  Covers different-SKU conversion, PSAK 14 cost conservation, 4-way flexible workflow (Direct/WithReceipt x SoD),
  cross-outlet access & catalog rules, bidirectional templates, Dual-Gate HPP visibility, and exact file map.
  Activate whenever working on stock conversions, conversion templates, or conversion settings.
---

# Domain Skill: Konversi Stok (Stock Conversion)

Modul terpadu pemecahan/penggabungan stok **antar-SKU berbeda** (*different-SKU*, bukan multi-unit item) di **dalam 1 outlet** maupun **lintas outlet**.

## 1. Alur Dokumen Fleksibel (4-Way Matrix)
Dikendalikan oleh `Business::getStockConversionMode()` (`workflow_mode`: `direct` | `with_receipt`) dan `InventorySodService::isSupervisionEnabledFor($business, 'stock_conversion')`:

| SoD Supervisi | Mode `direct` (Opsi 1) | Mode `with_receipt` (Opsi 2) |
| :--- | :--- | :--- |
| **Nonaktif / Bypass** | `Draft` → `Completed` (keluar & masuk atomik) | `Draft` → `WaitingReceipt` (potong asal) → `Completed` (terima tujuan) |
| **Aktif** | `Draft` → `PendingApproval` → `Completed` | `Draft` → `PendingApproval` → `WaitingReceipt` → `Completed` |

- `Rejected` & `Voided`: berlaku untuk penolakan supervisor atau pembatalan dokumen (dari `WaitingReceipt` mengembalikan asal; dari `Completed` memvalidasi saldo tujuan lalu membalikkan simetris).

## 2. Invarian Teknis & Keamanan Wajib
1. **Konservasi Nilai PSAK 14 (`InventoryCostingService`):**
   - `total_source_cost = source_qty * unit_cogs` (dari `recordOutgoingStock`, `InventoryMovementType::ConversionOut`).
   - `target_unit_cost = total_source_cost / target_qty` → masuk ke `recordIncomingStock` (`InventoryMovementType::ConversionIn`).
   - Pada `with_receipt`, `target_unit_cost` di-snapshot saat `WaitingReceipt` agar penerimaan di tujuan menggunakan HPP pengirim saat barang keluar (termasuk jika ada selisih `qty_received < target_qty`, tercatat di `qty_difference` & `difference_reason`).
2. **Isolasi Lintas Outlet & Akses User:**
   - Lintas outlet hanya aktif jika `Business::isCrossOutletConversionEnabled()` (`settings.inventory_conversion.allow_cross_outlet`).
   - **Akses Outlet & Paksa `with_receipt`:** User non-root yang hanya punya akses ke 1 outlet (`from_outlet_id`) **tetap bisa** melihat semua outlet aktif bisnis sebagai `to_outlet_id` (dan mencari katalog tujuan + stok referensi di `searchItems()`). Bila user tidak memiliki akses ke `to_outlet_id`, dokumen otomatis dipaksa memakai mode `WITH_RECEIPT` (`WaitingReceipt` $\rightarrow$ konfirmasi terima oleh user berakses `to_outlet_id`).
   - **Otorisasi Siklus Hidup:** `Draft`/`PendingApproval`/`approve`/`reject` dibatasi ke user berakses `from_outlet_id`; `receive` dibatasi ke user berakses `to_outlet_id`; `void` status `Completed` lintas outlet mewajibkan akses ke **kedua outlet** (`from_outlet_id` & `to_outlet_id`) atau `is_root_user`.
   - **Katalog Tujuan Ketat:** Barang tujuan harus `item_type === 'raw_material'` ATAU memiliki `outlet_product.is_enabled = true` di `to_outlet_id`. Anti-same-SKU (`source_inventory_item_id !== target_inventory_item_id`).
3. **Dual-Gate HPP Visibility (`Business::canUserViewConversionHpp($user)`):**
   - HPP hanya tampil/dikirim jika `settings.inventory_conversion.show_hpp === true` **DAN** user memiliki `PermissionEnum::INVENTORY_VIEW_COST` (`is_root_user` bypass). Jika false, redaksi field cost di `show()`, `searchItems()`, `PosStockConversionService`, dan PDF.
4. **Template Rasio & Pencarian:**
   - `StockConversionTemplate` bersifat tenant-wide (`business_id`), mendukung `is_bidirectional` (balik arah `⇄`), dan disaring otomatis berdasarkan katalog outlet asal/tujuan.
   - Eager-load `items.template` di `show()` wajib menyertakan `source_inventory_item_id,target_inventory_item_id` untuk deteksi `_reversed`.
5. **POS API V2 Fresh Settings:**
   - Di `PosStockConversionService`, selalu resolve business lewat `Business::findCached($outlet->business_id)` (jangan mengandalkan `$device->outlet->business` yang ter-cache di `PosDeviceAuthCacheService`).

## 3. Fast-Path File Map (`sollu-app`)
| Layer | Lokasi File |
| :--- | :--- |
| **Enums & Permissions** | `app/Enums/StockConversionStatus.php`, `StockConversionMode.php`, `InventoryMovementType.php` (`ConversionIn`/`ConversionOut`), `FeatureEnum::STOCK_CONVERSIONS`, `PermissionEnum::INVENTORY_CONVERSION_*` & `INVENTORY_VIEW_COST` |
| **Models** | `app/Models/Inventory/StockConversion.php`, `StockConversionItem.php`, `StockConversionTemplate.php`, `app/Models/Business.php` (`getInventoryConversionSettings()`) |
| **Web Services** | `app/Services/App/Inventory/StockConversionService.php`, `StockConversionTemplateService.php` |
| **Web Controllers & Routes** | `app/Http/Controllers/App/Inventory/StockConversionController.php`, `StockConversionTemplateController.php`, `routes/app/inventories.php` (`/inventories/conversions*`) |
| **PDF** | `resources/views/pdfs/inventory/conversion-detail.blade.php` |
| **POS API V2** | `app/Services/Pos/SyncV2/PosStockConversionService.php`, `PosSyncPushService.php`, `app/Http/Controllers/API/V2/POS/{StockConversionController,StockConversionTemplateController}.php`, `routes/api/v2.php` |
| **Vue 3 UI** | `resources/js/Pages/App/Inventory/Conversion/{Index.vue,Components/{ConversionFormPopUp,ConversionDetailPopUp,ConversionReceivePopUp,ConversionTemplateManagerPopUp,Filter}.vue}` |
| **Settings UI** | `resources/js/Pages/App/Settings/Inventory/Index.vue`, `app/Http/Controllers/App/Settings/InventorySettingController.php` |
| **Tests** | `tests/Feature/Inventory/StockConversionTest.php`, `tests/Feature/API/V2/PosStockConversionApiTest.php` |
