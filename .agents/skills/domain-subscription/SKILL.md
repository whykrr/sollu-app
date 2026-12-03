---
name: domain-subscription
description: >-
    Knowledge and standards for Subscription, Trial, and Billing Quotas in Sollu App.
    Covers Subscription, SubscriptionPlan, SubscriptionOutlet, One-Trial Policy, Multi-Outlet
    quota reconciliation, deferred outlet addition checkout & proration, downgrade conflict wizard,
    payment wall (subscription_lock), and testing practices.
    Activate whenever creating, modifying, or testing subscriptions, plans, trials, billing,
    prorated outlet checkout, or outlet quota limits.
---

# Domain Skill: Subscription, Trial & Quota Management

Pedoman baku domain langganan (*subscription*), kuota cabang, kebijakan uji coba (*trial*), dan penguncian tagihan (*payment wall*) di **Sollu App**.

---

## 1. Single Source of Truth Status Langganan & Trial

1. **Eliminasi Kolom Legacy:**
   - Kolom `trial_end_at` pada tabel `businesses` telah di-drop dan dilarang digunakan kembali.
   - Status langganan dan trial **100% bersumber dari tabel `subscriptions`** yang berelasi ke `SubscriptionPlan`.
2. **Kondisi Aktif Valid:**
   - Subscription berstatus `SubscriptionStatus::Active` (`'active'`).
   - Tanggal `expired_at` bernilai `null` atau di masa depan (`expired_at >= now()`).
3. **Penyimpanan Cache & Invalidation:**
   - `Business::getActiveSubscriptionWithPlan()` di-cache selama 1 jam (`business:{id}:active_subscription`).
   - **Wajib Invalidate:** Setiap mutasi status subscription atau pergantian paket wajib memanggil `Business::clearActiveSubscriptionCache($business->id)`.

---

## 2. One-Trial Policy & Eliminasi Trial saat Upgrade

1. **One-Trial Session:**
   - Kolom boolean `businesses.has_used_trial` menandai apakah suatu bisnis pernah menikmati masa uji coba.
   - Merchant yang memiliki `has_used_trial = true` tidak boleh diberikan masa trial kedua pada paket apapun.
2. **Eliminasi Trial Seketika saat Upgrade:**
   - Jika merchant yang sedang aktif masa trial memutuskan untuk upgrade atau berganti paket berbayar, subscription trial lama **langsung diubah menjadi `canceled` (`canceled_at = now()`)**.
   - Sisa hari trial gugur seketika, dan subscription baru dibuat dalam status berbayar reguler (`is_trial = false`).

---

## 3. Kuota Multi-Outlet, Checkout Prorate & Downgrade

1. **Batas Kuota Paket (`max_outlets`):**
   - `micro = 1`, `basic = 5`, `pro = null` (*unlimited*, integer $\ge 1$ menandakan batas maksimum).
   - Evaluasi kuota menghitung `active_outlets + pending_outlet_addition_invoices < max_outlets` saat **checkout penambahan cabang** (`OutletAdditionEligibilityService`) maupun **aktivasi ulang cabang nonaktif** (`ManageOutletStatusService::toggleStatus`).
   - Pesan batas kuota harus dinamis ke tier paket berikutnya (`basic` $\rightarrow$ sarankan `pro`, bukan hardcoded ke `basic`).
2. **Penambahan Outlet Prorate (*Deferred Creation*):**
   - **Eligibility:** Khusus langganan berbayar aktif (`status = active`, `is_trial = false`, dan bukan *grace period* / `expired_at` lewat). Maksimal **1** invoice `outlet_addition` berstatus `open` aktif per bisnis.
   - **Zero Pre-Payment Row:** `POST /settings/outlets/checkout` menyimpan draf ke session `outlet_addition_checkout` (scoped `business_id`); `GET /settings/outlets/checkout` menampilkan pratinjau (*Belum Dibuat*), rincian prorate, dan metode bayar (`SystemSetting::isMidtransEnabled()` & `SubscriptionManualPaymentMethod` aktif); `POST /settings/outlets` menerbitkan `Invoice` (`metadata['outlet_payload']`) **tanpa insert ke tabel `outlets`**.
   - **Prorate (`BillingEngine::calculateOutletProrationDetails`):** Sisa hari `ceil` minimal `1` hari selama `expired_at` di masa depan; pembagi siklus baku `30` (bulanan) / `365` (tahunan); hasil dibulatkan ke Rupiah bulat (`round(..., 0)`).
   - **Aktivasi & Pembatalan:** Hanya saat pembayaran terverifikasi atau total Rp 0 (`CompleteInvoiceService::execute()`), `CreateOutletService::provisionPaidOutlet()` membuat `Outlet` (`is_active = true`), menjalankan `OutletProvisioningService::provisionAll()`, mengikat `outlet_user` (root + pembuat) & `subscription_outlets`, mencatat `outlet_id` ke metadata item (idempotensi), mengirim `OutletActivatedNotification`, dan membersihkan cache `Business`/`SummaryUser`. `CancelInvoiceService` mem-void invoice `outlet_payload` tanpa menyentuh `outlets` (tetap mendukung soft-delete fallback jika metadata legacy memiliki `outlet_id`).
3. **Rekonsiliasi saat Downgrade:**
   - Jika cabang aktif melebihi kuota tujuan, merchant **wajib memilih cabang yang tetap aktif** via `selected_outlet_ids`.
   - Sisa cabang diubah menjadi `is_active = false` dan `subscription_outlets` ditandai `deactivated_at = now()`.
   - **Integritas Data:** Data penjualan, inventori, dan stok cabang nonaktif **TIDAK BOLEH DIHAPUS**. Invoice recurring hanya menghitung outlet aktif.

---

## 4. Payment Wall Informatif (`subscription_lock`)

1. **Shared Prop Inertia:**
   - Disediakan melalui `HandleAppInertiaRequests::share` dengan struktur:
     ```php
     'subscription_lock' => [
         'is_locked' => bool,
         'lock_reason' => 'payment_pending' | 'trial_expired' | 'subscription_expired' | null,
         'invoice_url' => string | null,
         'plans_url' => string | null,
     ]
     ```
2. **Pengecualian Rute (Exempt Routes):**
   - Halaman Billing (`/settings/billing/*`) dan Profil (`/settings/profile/*`) **bebas dari pemblokiran modal** agar merchant dapat menyelesaikan pembayaran atau berganti paket tanpa hambatan.
   - Pada halaman operasional toko, `SubscriptionLockModal.vue` tampil memandu pemilik toko menyelesaikan pembayaran.

---

## 5. Konvensi Pengujian & Traps

1. **Route Model Binding & Urutan Route Outlet:**
   - Parameter `{outlet}` mengikat UUID (`id`), bukan `slug`.
   - Route statis (seperti `GET /settings/outlets/checkout`) **wajib** dideklarasikan sebelum wildcard `GET /settings/outlets/{outlet}` di `routes/app/settings.php`.
2. **Pengujian POS Device:**
   - Endpoint POS canonical berada di domain `api.sollu.test` (`config('domain.api')`) dengan header `X-DEVICE-UUID` dan `X-HARDWARE-SIGNATURE`.
   - Daftarkan device ke cache via `app(PosDeviceAuthCacheService::class)->putDevice($device)` sebelum `Sanctum::actingAs($device, ['pos:access'])`.
3. **Outlet Inactive Guard:**
   - Jika outlet dinonaktifkan (`is_active = false`), endpoint POS device wajib menolak dengan HTTP 403 dan JSON `error_code: OUTLET_INACTIVE`.
4. **Pengujian Inertia App (`BaseInertiaFormRequest` & `page_paths`):**
   - Kegagalan `BaseInertiaFormRequest::authorize()` menghasilkan redirect (`302`) + flash `failed`, bukan HTTP `403` JSON.
   - Feature test halaman Inertia App wajib menyetel `config(['inertia.testing.page_paths' => [resource_path('js/Pages/App')]])`.
