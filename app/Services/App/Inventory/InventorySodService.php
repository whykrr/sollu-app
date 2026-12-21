<?php

namespace App\Services\App\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Models\Business;
use App\Models\Inventory\LandedCost;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockConsumption;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Inventory\StockOpname;
use App\Models\Inventory\StockTransfer;
use App\Models\Sales\SalesReturn;
use App\Models\User;

class InventorySodService
{
    /**
     * Default konfigurasi SoD inventori yang aman dan fleksibel.
     *
     * @return array<string, mixed>
     */
    public function defaultSettings(): array
    {
        return [
            'enabled' => false,
            'allow_owner_bypass' => true,
            'allow_non_owner_rejected_edit' => false,
            'allow_non_owner_rejected_delete' => false,
            'rules' => [
                'stock_adjustment' => true,
                'stock_opening_balance' => true,
                'stock_consumption' => true,
                'stock_opname' => true,
                'stock_transfer_approval' => true,
                'stock_transfer_receive' => true,
                'stock_conversion_approval' => true,
                'stock_conversion_receive' => true,
                'purchase_order_approval' => true,
                'purchase_order_receive' => true,
                'landed_cost' => true,
                'sales_return' => true,
                'direct_purchase_allowed' => true,
            ],
        ];
    }

    /**
     * Cek apakah alur validasi supervisi aktif (SSOT).
     * Syarat: Bisnis memiliki fitur plan DOUBLE_AUTHORIZATION DAN toggle merchant = true.
     * Default dan fallback jika null adalah false.
     */
    public function isSupervisionEnabled(?Business $business): bool
    {
        if (! $business) {
            return false;
        }

        $hasDoubleAuth = $business->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)
            || in_array(FeatureEnum::DOUBLE_AUTHORIZATION, $business->getAvailablePlanFeatures(), true);

        if (! $hasDoubleAuth) {
            return false;
        }

        $raw = $business->settings['inventory_sod'] ?? $business->settings['inventory_supervision'] ?? null;
        if ($raw === null) {
            return false;
        }

        return (bool) ($raw['enabled'] ?? false);
    }

    /**
     * Dapatkan konfigurasi SoD aktif untuk merchant.
     *
     * @return array<string, mixed>
     */
    public function getSettings(?Business $business): array
    {
        if (! $business) {
            return $this->defaultSettings();
        }

        $raw = $business->settings['inventory_sod'] ?? $business->settings['inventory_supervision'] ?? [];
        $defaults = $this->defaultSettings();
        $isSupervision = $this->isSupervisionEnabled($business);

        return [
            'enabled' => $isSupervision,
            'allow_owner_bypass' => (bool) ($raw['allow_owner_bypass'] ?? $defaults['allow_owner_bypass']),
            'allow_non_owner_rejected_edit' => filter_var(
                $raw['allow_non_owner_rejected_edit'] ?? $defaults['allow_non_owner_rejected_edit'],
                FILTER_VALIDATE_BOOLEAN
            ),
            'allow_non_owner_rejected_delete' => filter_var(
                $raw['allow_non_owner_rejected_delete'] ?? $defaults['allow_non_owner_rejected_delete'],
                FILTER_VALIDATE_BOOLEAN
            ),
            'rules' => array_merge($defaults['rules'], (array) ($raw['rules'] ?? [])),
        ];
    }

    /**
     * Cek apakah SoD aktif secara global untuk merchant (alias untuk isSupervisionEnabled).
     */
    public function isSodEnabled(?Business $business): bool
    {
        return $this->isSupervisionEnabled($business);
    }

    /**
     * Cek apakah pemilik usaha (Owner / business.*) diizinkan bypass SoD.
     */
    public function allowsOwnerBypass(?Business $business): bool
    {
        return $this->getSettings($business)['allow_owner_bypass'];
    }

    /**
     * Cek apakah pengguna selain pemilik diizinkan merevisi dokumen berstatus Ditolak.
     * Default/fallback: false (hanya pemilik & akun utama / root user).
     */
    public function allowsNonOwnerRejectedEdit(?Business $business): bool
    {
        return $this->getSettings($business)['allow_non_owner_rejected_edit'];
    }

    /**
     * Cek apakah pengguna selain pemilik diizinkan menghapus dokumen berstatus Ditolak.
     * Default/fallback: false (hanya pemilik & akun utama / root user).
     */
    public function allowsNonOwnerRejectedDelete(?Business $business): bool
    {
        return $this->getSettings($business)['allow_non_owner_rejected_delete'];
    }

    /**
     * Evaluasi apakah pengguna diizinkan merevisi dokumen inventaris berstatus Ditolak.
     * - is_root_user (Root) atau Pemilik Bisnis (Owner): selalu diizinkan.
     * - Pembuat dokumen: wajib memiliki izin create atau update pada modul terkait.
     * - Pengguna lain: wajib konfigurasi allow_non_owner_rejected_edit aktif DAN izin update.
     */
    public function canEditRejectedDocument(
        User $user,
        ?string $ownerUserId,
        PermissionEnum $createPermission,
        PermissionEnum $updatePermission,
        ?Business $business = null
    ): bool {
        $resolvedBusiness = $business ?? $user->business;

        if ($user->is_root_user || $this->isOwnerCandidate($resolvedBusiness, $user)) {
            return true;
        }

        $isOwner = $ownerUserId !== null && $ownerUserId !== '' && $ownerUserId === (string) $user->id;
        if ($isOwner) {
            return $user->can($createPermission->value) || $user->can($updatePermission->value);
        }

        return $this->allowsNonOwnerRejectedEdit($resolvedBusiness)
            && $user->can($updatePermission->value);
    }

    /**
     * Evaluasi apakah pengguna diizinkan menghapus dokumen inventaris berstatus Ditolak.
     * - is_root_user (Root) atau Pemilik Bisnis (Owner): selalu diizinkan.
     * - Pembuat dokumen: wajib memiliki izin create atau delete pada modul terkait.
     * - Pengguna lain: wajib konfigurasi allow_non_owner_rejected_delete aktif DAN izin delete.
     */
    public function canDeleteRejectedDocument(
        User $user,
        ?string $ownerUserId,
        PermissionEnum $createPermission,
        PermissionEnum $deletePermission,
        ?Business $business = null
    ): bool {
        $resolvedBusiness = $business ?? $user->business;

        if ($user->is_root_user || $this->isOwnerCandidate($resolvedBusiness, $user)) {
            return true;
        }

        $isOwner = $ownerUserId !== null && $ownerUserId !== '' && $ownerUserId === (string) $user->id;
        if ($isOwner) {
            return $user->can($createPermission->value) || $user->can($deletePermission->value);
        }

        return $this->allowsNonOwnerRejectedDelete($resolvedBusiness)
            && $user->can($deletePermission->value);
    }

    /**
     * Evaluasi boolean DRY untuk visibilitas & otorisasi tombol Setujui / Tolak dokumen inventori.
     */
    public function canApproveDocument(
        ?Business $business,
        string $ruleKey,
        ?string $creatorId,
        User $user,
        PermissionEnum $validatePermission,
        ?PermissionEnum $fallbackUpdatePermission = null,
    ): bool {
        if ($user->is_root_user) {
            return true;
        }

        $sodEnabled = $this->isSupervisionEnabledFor($business, $ruleKey);
        $hasPerm = $sodEnabled || $fallbackUpdatePermission === null
            ? $user->can($validatePermission->value)
            : ($user->can($validatePermission->value) || $user->can($fallbackUpdatePermission->value));

        if (! $hasPerm) {
            return false;
        }

        if (! $sodEnabled || $this->canBypass($business, $user)) {
            return true;
        }

        return $creatorId === null || $creatorId === '' || $creatorId !== (string) $user->id;
    }

    /**
     * Evaluasi boolean DRY untuk visibilitas & otorisasi tombol Terima Barang dokumen inventori.
     *
     * @param  array<int, string|null>  $excludedUserIds
     */
    public function canReceiveDocument(
        ?Business $business,
        string $ruleKey,
        array $excludedUserIds,
        User $user,
        PermissionEnum $receivePermission,
    ): bool {
        if ($user->is_root_user) {
            return true;
        }

        if (! $user->can($receivePermission->value)) {
            return false;
        }

        if (! $this->isSupervisionEnabledFor($business, $ruleKey) || $this->canBypass($business, $user)) {
            return true;
        }

        $userId = (string) $user->id;
        foreach ($excludedUserIds as $excludedId) {
            if ($excludedId !== null && $excludedId !== '' && (string) $excludedId === $userId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Penegakan otorisasi revisi dokumen inventaris berstatus Ditolak.
     */
    public function assertCanEditRejectedDocument(
        User $user,
        ?string $ownerUserId,
        PermissionEnum $createPermission,
        PermissionEnum $updatePermission,
        ?Business $business = null
    ): void {
        if (! $this->canEditRejectedDocument($user, $ownerUserId, $createPermission, $updatePermission, $business)) {
            abort(403, 'Kamu tidak memiliki izin untuk merevisi dokumen yang ditolak ini.');
        }
    }

    /**
     * Penegakan otorisasi penghapusan dokumen inventaris berstatus Ditolak.
     */
    public function assertCanDeleteRejectedDocument(
        User $user,
        ?string $ownerUserId,
        PermissionEnum $createPermission,
        PermissionEnum $deletePermission,
        ?Business $business = null
    ): void {
        if (! $this->canDeleteRejectedDocument($user, $ownerUserId, $createPermission, $deletePermission, $business)) {
            abort(403, 'Kamu tidak memiliki izin untuk menghapus dokumen yang ditolak ini.');
        }
    }

    /**
     * Cek apakah aturan SoD spesifik aktif.
     */
    public function isRuleEnabled(?Business $business, string $ruleKey): bool
    {
        if (! $this->isSupervisionEnabled($business)) {
            return false;
        }

        $settings = $this->getSettings($business);

        return (bool) ($settings['rules'][$ruleKey] ?? false);
    }

    /**
     * Cek apakah supervisi aktif untuk modul tertentu.
     */
    public function isSupervisionEnabledFor(?Business $business, string $module): bool
    {
        $ruleKey = match ($module) {
            'adjustment', 'stock_adjustment' => 'stock_adjustment',
            'opening_balance', 'stock_opening_balance' => 'stock_opening_balance',
            'consumption', 'stock_consumption' => 'stock_consumption',
            'landed_cost' => 'landed_cost',
            'sales_return' => 'sales_return',
            'opname', 'stock_opname' => 'stock_opname',
            'transfer', 'stock_transfer' => 'stock_transfer_approval',
            'conversion', 'stock_conversion', 'stock_conversion_approval' => 'stock_conversion_approval',
            'stock_conversion_receive' => 'stock_conversion_receive',
            'po', 'purchase_order', 'purchase_order_approval' => 'purchase_order_approval',
            'purchase_order_receive' => 'purchase_order_receive',
            default => $module,
        };

        return $this->isRuleEnabled($business, $ruleKey);
    }

    /**
     * Penegakan izin validasi/supervisi pengguna.
     */
    public function assertUserHasValidationPermission(User $user, PermissionEnum $permission): void
    {
        if ($user->is_root_user) {
            return;
        }

        if (! $user->can($permission->value)) {
            abort(403, "Kamu tidak memiliki wewenang supervisi untuk memvalidasi transaksi ini: {$permission->value}");
        }
    }

    /**
     * Evaluasi apakah pengguna termasuk pemilik usaha (Owner) kandidat bypass SoD.
     */
    public function isOwnerCandidate(?Business $business, User $user): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        return (bool) (
            (method_exists($user, 'isOwner') && $user->isOwner())
            || (method_exists($user, 'hasRole') && $user->hasRole('Owner'))
            || $user->can('business.*')
            || ($business && $business->email === $user->email)
            || ($business && $business->owner_name === $user->name)
        );
    }

    /**
     * Evaluasi apakah pengguna memiliki hak bypass pemilik.
     */
    public function canBypass(?Business $business, User $user): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        if (! $this->allowsOwnerBypass($business)) {
            return false;
        }

        return $this->isOwnerCandidate($business, $user);
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui penyesuaian stok.
     *
     * @throws \Exception
     */
    public function assertCanApproveAdjustment(StockAdjustment $adjustment, User $user): void
    {
        $business = $adjustment->business ?? $adjustment->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_adjustment')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($adjustment->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui draf penyesuaian stok yang kamu buat sendiri. Silakan minta rekan kerja atau supervisormu untuk memeriksa dan menyetujuinya.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui dokumen saldo awal / koreksi migrasi.
     *
     * @throws \Exception
     */
    public function assertCanApproveOpeningBalance(StockOpeningBalance $openingBalance, User $user): void
    {
        $business = $openingBalance->business ?? $openingBalance->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_opening_balance')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($openingBalance->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui dokumen saldo awal atau koreksi migrasi yang kamu buat sendiri. Silakan minta rekan kerja atau supervisormu untuk memeriksa dan menyetujuinya.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui/memfinalisasi stock opname.
     *
     * @throws \Exception
     */
    public function assertCanApproveOpname(StockOpname $opname, User $user): void
    {
        $business = $opname->business ?? $opname->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_opname')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($opname->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui rekonsiliasi stock opname yang kamu catat sendiri. Silakan minta supervisor atau staf berwenang untuk memvalidasinya.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui transfer stok.
     *
     * @throws \Exception
     */
    public function assertCanApproveTransfer(StockTransfer $transfer, User $user): void
    {
        $business = $transfer->business ?? $transfer->fromOutlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_transfer_approval')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($transfer->requested_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui permintaan transfer stok yang kamu ajukan sendiri.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menerima barang transfer di outlet tujuan.
     *
     * @throws \Exception
     */
    public function assertCanReceiveTransfer(StockTransfer $transfer, User $user): void
    {
        $business = $transfer->business ?? $transfer->toOutlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_transfer_receive')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($transfer->isPullRequest()) {
            if ($transfer->shipped_by === $user->id || $transfer->approved_by === $user->id) {
                throw new \Exception('Pemisahan tugas aktif: Validator atau pengirim gudang dilarang merangkap sebagai penerima barang permintaan di outlet tujuan.');
            }

            return;
        }

        if ($transfer->shipped_by === $user->id || $transfer->requested_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Staf pengirim/pengaju transfer dilarang merangkap sebagai penerima transfer di outlet tujuan.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui/menolak Purchase Order.
     *
     * @throws \Exception
     */
    public function assertCanApprovePurchaseOrder(PurchaseOrder $po, User $user): void
    {
        $business = $po->business ?? $po->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'purchase_order_approval')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($po->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui atau menolak Purchase Order yang kamu buat sendiri. Silakan minta supervisor atau rekan kerja berwenang lainnya.');
        }
    }

    /**
     * Alias backward-compatible untuk validasi pemrosesan Purchase Order.
     *
     * @throws \Exception
     */
    public function assertCanOrderPurchaseOrder(PurchaseOrder $po, User $user): void
    {
        $this->assertCanApprovePurchaseOrder($po, $user);
    }

    /**
     * Validasi apakah pengguna diizinkan mencatat penerimaan fisik barang dari PO.
     *
     * @throws \Exception
     */
    public function assertCanReceivePurchaseOrder(PurchaseOrder $po, User $user, bool $isDirectPurchase = false): void
    {
        if ($isDirectPurchase) {
            return;
        }

        $business = $po->business ?? $po->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'purchase_order_receive')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($po->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Pembuat pesanan pembelian (PO) tidak dapat mencatat penerimaan fisik surat jalan untuk pesanan ini.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui konversi stok.
     *
     * @throws \Exception
     */
    public function assertCanApproveConversion(StockConversion $conversion, User $user): void
    {
        $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_conversion_approval')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($conversion->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui pengajuan konversi stok yang kamu buat sendiri. Silakan minta rekan kerja atau supervisormu untuk memeriksa dan menyetujuinya.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan mengonfirmasi penerimaan barang konversi stok (Opsi 2).
     *
     * @throws \Exception
     */
    public function assertCanReceiveConversion(StockConversion $conversion, User $user): void
    {
        $business = $conversion->business ?? $conversion->toOutlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_conversion_receive')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($conversion->isPullRequest()) {
            if ($conversion->approved_by === $user->id) {
                throw new \Exception('Pemisahan tugas aktif: Validator atau pengirim gudang dilarang merangkap sebagai penerima hasil konversi permintaan di outlet tujuan.');
            }

            return;
        }

        if ($conversion->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Pembuat dokumen konversi stok dilarang merangkap sebagai penerima barang.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui retur penjualan.
     *
     * @throws \Exception
     */
    public function assertCanApproveSalesReturn(SalesReturn $salesReturn, User $user): void
    {
        $business = $salesReturn->business ?? $salesReturn->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'sales_return')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($salesReturn->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui retur penjualan yang kamu buat sendiri. Silakan minta supervisormu untuk memeriksa dan menyetujuinya.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui pemakaian internal.
     *
     * @throws \Exception
     */
    public function assertCanApproveStockConsumption(StockConsumption $consumption, User $user): void
    {
        $business = $consumption->business ?? $consumption->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'stock_consumption')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($consumption->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui dokumen pemakaian internal yang kamu buat sendiri. Silakan minta supervisormu untuk memeriksa dan menyetujuinya.');
        }
    }

    /**
     * Validasi apakah pengguna diizinkan menyetujui alokasi biaya tambahan pembelian (Landed Cost).
     *
     * @throws \Exception
     */
    public function assertCanApproveLandedCost(LandedCost $landedCost, User $user): void
    {
        $business = $landedCost->business ?? $landedCost->outlet?->business ?? $user->business;

        if (! $this->isRuleEnabled($business, 'landed_cost')) {
            return;
        }

        if ($this->canBypass($business, $user)) {
            return;
        }

        if ($landedCost->created_by === $user->id) {
            throw new \Exception('Pemisahan tugas aktif: Kamu tidak dapat menyetujui dokumen biaya tambahan pembelian yang kamu buat sendiri. Silakan minta supervisormu untuk memeriksa dan menyetujuinya.');
        }
    }
}
