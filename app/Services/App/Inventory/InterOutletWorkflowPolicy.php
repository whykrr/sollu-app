<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Enums\PermissionEnum;
use App\Enums\StockConversionStatus;
use App\Enums\StockInitiationType;
use App\Enums\StockTransferStatus;
use App\Models\Business;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Shared DRY policy governing dual-mode (Push / Pull) inter-outlet workflows
 * for both Stock Transfer and Stock Conversion.
 */
class InterOutletWorkflowPolicy
{
    public const EPSILON = 0.0001;

    public function resolveInitiationType(mixed $raw): StockInitiationType
    {
        if ($raw instanceof StockInitiationType) {
            return $raw;
        }

        return StockInitiationType::tryFrom(strtolower(trim((string) $raw))) ?? StockInitiationType::PUSH;
    }

    /**
     * Resolve which outlet owns drafting, revising, and deleting a document:
     * - Push: sender outlet (from_outlet_id)
     * - Pull: requester/destination outlet (to_outlet_id)
     */
    public function resolveInitiatorOutletId(
        StockInitiationType $initiationType,
        string $fromOutletId,
        string $toOutletId,
    ): string {
        return $initiationType === StockInitiationType::PULL ? $toOutletId : $fromOutletId;
    }

    /**
     * Enforce SaaS configuration toggle before allowing a Pull (stock request) document.
     *
     * @throws AuthorizationException
     */
    public function assertRequestAllowed(
        ?Business $business,
        string $module,
        StockInitiationType $initiationType,
        bool $isCrossOutlet,
    ): void {
        if ($initiationType !== StockInitiationType::PULL) {
            return;
        }

        if (! $isCrossOutlet) {
            throw new \DomainException('Permintaan stok (request) hanya dapat dilakukan antar outlet yang berbeda.');
        }

        $allowed = match ($module) {
            'stock_transfer', 'transfer' => $business?->isTransferStockRequestEnabled() ?? false,
            'stock_conversion', 'conversion' => $business?->isConversionStockRequestEnabled() ?? false,
            default => false,
        };

        if (! $allowed) {
            $moduleLabel = in_array($module, ['stock_conversion', 'conversion'], true) ? 'konversi stok' : 'mutasi stok';

            throw new AuthorizationException(
                "Fitur permintaan {$moduleLabel} antar outlet belum diaktifkan. Aktifkan terlebih dahulu di Pengaturan Inventori."
            );
        }
    }

    /**
     * Strict document immutability: only Draft and Rejected documents may be edited/revised.
     * Requested, Pending, and PendingApproval documents are locked until rejected.
     */
    public function isDocumentEditable(string $statusValue): bool
    {
        return in_array($statusValue, [
            StockTransferStatus::Draft->value,
            StockTransferStatus::Rejected->value,
            StockConversionStatus::Draft->value,
            StockConversionStatus::Rejected->value,
        ], true);
    }

    /**
     * Determine whether a document in the given status can be approved/validated or rejected.
     */
    public function canApproveOrRejectStatus(string $statusValue, StockInitiationType $initiationType): bool
    {
        if ($initiationType === StockInitiationType::PULL) {
            return $statusValue === StockTransferStatus::Requested->value;
        }

        return in_array($statusValue, [
            StockTransferStatus::Pending->value,
            StockConversionStatus::PendingApproval->value,
        ], true);
    }

    /**
     * Resolve whether a user holds the required validation/approval permission.
     * When SoD supervision is active, only `validate` permission qualifies.
     * When SoD is inactive, either `validate` or `update` permission qualifies.
     */
    public function hasValidationPermission(
        User $user,
        bool $sodSupervisionEnabled,
        PermissionEnum $validatePermission,
        PermissionEnum $updatePermission,
    ): bool {
        if ($sodSupervisionEnabled) {
            return $user->can($validatePermission->value);
        }

        return $user->can($validatePermission->value) || $user->can($updatePermission->value);
    }

    /**
     * Validate warehouse fulfillment quantity against the immutable requested quantity.
     *
     * @throws \DomainException
     */
    public function assertFulfillmentQtyValid(
        float $requestedQty,
        float $fulfilledQty,
        bool $allowPartialFulfillment,
        string $itemName,
    ): void {
        if ($fulfilledQty <= 0) {
            throw new \DomainException(
                "Kuantitas pemenuhan untuk '{$itemName}' harus lebih besar dari 0. Gunakan aksi Tolak jika barang tidak dapat dipenuhi."
            );
        }

        $diff = abs($fulfilledQty - $requestedQty);
        if (! $allowPartialFulfillment && $diff > self::EPSILON) {
            throw new \DomainException(
                "Penyesuaian kuantitas tidak diaktifkan. '{$itemName}' harus dipenuhi sesuai permintaan ({$this->formatQty($requestedQty)}) atau tolak dokumen agar peminta merevisi."
            );
        }

        if ($fulfilledQty > $requestedQty + self::EPSILON) {
            throw new \DomainException(
                "Kuantitas pemenuhan '{$itemName}' ({$this->formatQty($fulfilledQty)}) tidak boleh melebihi kuantitas yang diminta ({$this->formatQty($requestedQty)})."
            );
        }
    }

    public function formatQty(float $qty): string
    {
        $formatted = number_format($qty, 4, '.', '');

        return rtrim(rtrim($formatted, '0'), '.') ?: '0';
    }
}
