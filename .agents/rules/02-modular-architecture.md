# Rule 02: Arsitektur Modular Monolith & Isolasi Tenant

## 1. Bounded Contexts & Pemisahan Domain
Modul mandiri: `Inventory`, `Master`, `Sales`, `Customer`, `Employee`, `Promotion`, `Settings`, `Reports`, `Subscription`, `Cockpit`.
- **Konvensi Direktori:** `App\Http\Controllers\App\{Module}\`, `App\Http\Requests\App\{Module}\`, `App\Services\App\{Module}\`, `App\Models\{Module}\`, `routes/app/{module}.php`, `resources/js/Pages/App/{Module}/` (`Components/` bersifat privat per modul).
- **Konvensi Khusus Domain `Sales`:**
  - Lapisan Web, Routing, & UI berada di namespace/direktori `Sales`: `routes/app/sales.php` (`/sales/*`, `sales.*`), `App\Http\Controllers\App\Sales\` (`PosTransactionController`, `SalesInvoiceController`, `InvoiceController`, `ShiftController`), `App\Http\Requests\App\Sales\{Pos,Invoices,Shifts}`, `App\Http\Resources\Sales\`, `App\Jobs\Sales\`, `resources/js/Pages/App/Sales/{Pos,Invoices,Shifts}`.
  - Engine transaksi bersama & API POS (`App\Services\App\Transaction\`, `App\DTOs\Transaction\`, `App\Contracts\Transaction\`, `App\Events\Transaction\`, `App\Http\Controllers\API\V1\POS\`) tetap pada namespace `Transaction` untuk menjaga stabilitas klien POS & listener inventori.
- **Strict Channel Isolation (`Sales`):** Endpoint `/sales/pos` (`PosTransactionController`) wajib membatasi `channel = 'pos'` di `index()` & `show()` (`abort(404)` jika non-POS). Endpoint `/sales/invoices` (`SalesInvoiceController`) wajib membatasi `channel = 'wholesale'` di `index()` & menolak `channel = 'pos'` di `show()` (`abort(404)`).

## 2. Isolasi Multi-Tenant & Multi-Outlet
1. **Tenant Scoping:** Seluruh query & mutasi operasional wajib terisolasi `business_id` (dan `outlet_id`).
2. **SSOT Outlet Resolution:** Dilarang membaca mentah `$request->get('outlet_id')` / `$request->outlet`. Wajib pakai `SelectedOutlet::resolveEffectiveOutletId($request->user(), $request->input('outlet_id') ?: $request->input('outlet'))`.
   - *Prioritas 1 (Sidebar Outlet Spesifik):* ID outlet sidebar mutlak menang (abaikan param URL liar).
   - *Prioritas 2 (Semua Outlet):* Validasi param URL terhadap accessible outlets user; nilai di luar tenant di-sanitize ke `null`, dan query wajib memakai `whereIn('outlet_id', $userAccessibleOutletIds)`.
3. **Model & Memoization:** Gunakan trait `HasOutlet` (`scopeSelectedOutlet`); pakai in-memory memoization `SelectedOutlet::make($user)->get()` dan cache `SummaryUser` (hindari query berulang ke `outlets`).
4. **Clean Navigation on Outlet Switch:** Bersihkan stale query params (`outlet`, `outlet_id`, `page`) sebelum redirect; `SidebarOutlet.vue` wajib `:preserve-state="false"`.
5. **Billing Notifications:** Notifikasi tagihan/langganan/kuota wajib dikirim eksklusif ke Root User (`is_root_user = true`) via `NotificationDispatcherService::sendToRootUser()`, dilarang looping ke seluruh `users`.

## 3. Larangan Keras & Komunikasi Antar-Modul
- **Larangan:** Bypass `SelectedOutlet`, mutasi langsung ke tabel modul lain, import komponen Vue privat lintas modul (pindahkan ke `@/Components/`), *God Service*, serta overfetching di `index()`/`formOptions()` (wajib `select(...)` kolom tabel/dropdown `['id', 'name']`; detail berat dimuat on-demand via `show()`/PopUp).
- **Komunikasi Antar-Modul:** (1) Domain Event & Listener (`Event` → `Listener`), (2) Public Service Contract mengembalikan DTO/primitif (bukan Eloquent Model/Query Builder mentah), (3) `Reports` hanya read-only agregasi.
