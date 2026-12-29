<?php

declare(strict_types=1);

namespace App\Http\Resources\Inventory;

use App\Enums\StockOpnameMode;
use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Models\Inventory\StockOpname;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lean API Resource for StockOpname with centralized Blind Count & Dual-Gate HPP masking.
 *
 * @mixin StockOpname
 */
class StockOpnameResource extends JsonResource
{
    public function __construct(
        $resource,
        protected bool $canViewHpp = false,
        protected bool $includeItems = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $maskBlind = $this->resource instanceof StockOpname && $this->resource->isBlindMasked();
        $showCost = $this->canViewHpp && ! $maskBlind;
        $statusVal = $this->status instanceof StockOpnameStatus ? $this->status->value : (string) $this->status;
        $modeVal = $this->opname_mode instanceof StockOpnameMode ? $this->opname_mode->value : (string) ($this->opname_mode ?? StockOpnameMode::MANAGED->value);
        $scopeVal = $this->scope_type instanceof StockOpnameScope ? $this->scope_type->value : (string) ($this->scope_type ?? StockOpnameScope::CUSTOM->value);

        $data = [
            'id' => (string) $this->id,
            'business_id' => (string) $this->business_id,
            'outlet_id' => (string) $this->outlet_id,
            'opname_number' => (string) $this->opname_number,
            'status' => $statusVal,
            'opname_mode' => $modeVal,
            'scope_type' => $scopeVal,
            'scope_category_id' => $this->scope_category_id ? (string) $this->scope_category_id : null,
            'is_blind_count' => (bool) $this->is_blind_count,
            'is_blind_masked' => $maskBlind,
            'auto_froze_outlet' => (bool) $this->auto_froze_outlet,
            'version' => (int) ($this->version ?? 1),
            'snapshot_at' => $this->snapshot_at?->toISOString(),
            'notes' => $this->notes,
            'total_items_count' => (int) ($this->total_items_count ?? 0),
            'counted_items_count' => (int) ($this->counted_items_count ?? 0),
            'variance_items_count' => $maskBlind ? null : (int) ($this->variance_items_count ?? 0),
            'net_financial_impact' => $showCost ? (float) ($this->net_financial_impact ?? 0.0) : null,
            'can_view_hpp' => $this->canViewHpp,
            'created_by' => $this->created_by ? (string) $this->created_by : null,
            'submitted_by' => $this->submitted_by ? (string) $this->submitted_by : null,
            'submitted_at' => $this->submitted_at?->toISOString(),
            'approved_by' => $this->approved_by ? (string) $this->approved_by : null,
            'approved_at' => $this->approved_at?->toISOString(),
            'rejected_by' => $this->rejected_by ? (string) $this->rejected_by : null,
            'rejected_at' => $this->rejected_at?->toISOString(),
            'rejection_reason' => $this->rejection_reason,
            'voided_by' => $this->voided_by ? (string) $this->voided_by : null,
            'voided_at' => $this->voided_at?->toISOString(),
            'void_reason' => $this->void_reason,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'outlet' => $this->relationLoaded('outlet') && $this->outlet ? [
                'id' => (string) $this->outlet->id,
                'name' => (string) $this->outlet->name,
                'is_stock_frozen' => (bool) ($this->outlet->is_stock_frozen ?? false),
            ] : null,
            'scope_category' => $this->relationLoaded('scopeCategory') && $this->scopeCategory ? [
                'id' => (string) $this->scopeCategory->id,
                'name' => (string) $this->scopeCategory->name,
            ] : null,
            'creator' => $this->relationLoaded('creator') && $this->creator ? [
                'id' => (string) $this->creator->id,
                'name' => (string) $this->creator->name,
            ] : null,
            'submitter' => $this->relationLoaded('submitter') && $this->submitter ? [
                'id' => (string) $this->submitter->id,
                'name' => (string) $this->submitter->name,
            ] : null,
            'approver' => $this->relationLoaded('approver') && $this->approver ? [
                'id' => (string) $this->approver->id,
                'name' => (string) $this->approver->name,
            ] : null,
            'rejector' => $this->relationLoaded('rejector') && $this->rejector ? [
                'id' => (string) $this->rejector->id,
                'name' => (string) $this->rejector->name,
            ] : null,
            'voided_by_user' => $this->relationLoaded('voidedBy') && $this->voidedBy ? [
                'id' => (string) $this->voidedBy->id,
                'name' => (string) $this->voidedBy->name,
            ] : null,
            'can_edit' => (bool) $this->getAttribute('can_edit'),
            'can_delete' => (bool) $this->getAttribute('can_delete'),
            'can_approve' => (bool) $this->getAttribute('can_approve'),
            'can_reject' => (bool) $this->getAttribute('can_reject'),
            'can_void' => (bool) $this->getAttribute('can_void'),
        ];

        if ($this->includeItems && $this->relationLoaded('items')) {
            $data['items'] = $this->items
                ->map(fn ($item) => (new StockOpnameItemResource($item, $maskBlind, $this->canViewHpp))->resolve($request))
                ->values()
                ->all();
        }

        return $data;
    }
}
