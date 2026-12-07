<?php

namespace App\Services\App\Inventory;

use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversionTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StockConversionTemplateService
{
    public function create(array $data, User $user): StockConversionTemplate
    {
        return DB::transaction(function () use ($data, $user) {
            $this->assertValidPair(
                businessId: $user->business_id,
                sourceId: $data['source_inventory_item_id'],
                targetId: $data['target_inventory_item_id'],
                sourceQty: (float) ($data['source_qty'] ?? 1),
                targetQty: (float) $data['target_qty'],
            );

            return StockConversionTemplate::create([
                'business_id' => $user->business_id,
                'name' => filled($data['name'] ?? null) ? $data['name'] : null,
                'source_inventory_item_id' => $data['source_inventory_item_id'],
                'target_inventory_item_id' => $data['target_inventory_item_id'],
                'source_qty' => (float) ($data['source_qty'] ?? 1),
                'target_qty' => (float) $data['target_qty'],
                'is_bidirectional' => (bool) ($data['is_bidirectional'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'created_by' => $user->id,
            ]);
        });
    }

    public function update(StockConversionTemplate $template, array $data): StockConversionTemplate
    {
        return DB::transaction(function () use ($template, $data) {
            $sourceId = $data['source_inventory_item_id'] ?? $template->source_inventory_item_id;
            $targetId = $data['target_inventory_item_id'] ?? $template->target_inventory_item_id;
            $sourceQty = (float) ($data['source_qty'] ?? $template->source_qty);
            $targetQty = (float) ($data['target_qty'] ?? $template->target_qty);

            $this->assertValidPair(
                businessId: $template->business_id,
                sourceId: $sourceId,
                targetId: $targetId,
                sourceQty: $sourceQty,
                targetQty: $targetQty,
                ignoreId: $template->id,
            );

            $template->update([
                'name' => array_key_exists('name', $data) ? (filled($data['name']) ? $data['name'] : null) : $template->name,
                'source_inventory_item_id' => $sourceId,
                'target_inventory_item_id' => $targetId,
                'source_qty' => $sourceQty,
                'target_qty' => $targetQty,
                'is_bidirectional' => array_key_exists('is_bidirectional', $data) ? (bool) $data['is_bidirectional'] : $template->is_bidirectional,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $template->is_active,
            ]);

            return $template->fresh();
        });
    }

    public function delete(StockConversionTemplate $template): void
    {
        DB::transaction(fn () => $template->delete());
    }

    /**
     * Find existing template for the pair or create a normalized one from a conversion line item.
     */
    public function findOrCreateFromLineItem(
        string $businessId,
        string $sourceId,
        string $targetId,
        float $sourceQty,
        float $targetQty,
        User $user
    ): ?StockConversionTemplate {
        if ($sourceId === $targetId || $sourceQty <= 0 || $targetQty <= 0) {
            return null;
        }

        $existing = StockConversionTemplate::query()
            ->where('business_id', $businessId)
            ->where(function ($q) use ($sourceId, $targetId) {
                $q->where(function ($same) use ($sourceId, $targetId) {
                    $same->where('source_inventory_item_id', $sourceId)
                        ->where('target_inventory_item_id', $targetId);
                })->orWhere(function ($rev) use ($sourceId, $targetId) {
                    $rev->where('source_inventory_item_id', $targetId)
                        ->where('target_inventory_item_id', $sourceId)
                        ->where('is_bidirectional', true);
                });
            })
            ->first();

        if ($existing) {
            return $existing;
        }

        $normalizedTarget = round($targetQty / $sourceQty, 4);

        return StockConversionTemplate::create([
            'business_id' => $businessId,
            'source_inventory_item_id' => $sourceId,
            'target_inventory_item_id' => $targetId,
            'source_qty' => 1,
            'target_qty' => $normalizedTarget > 0 ? $normalizedTarget : $targetQty,
            'is_bidirectional' => false,
            'is_active' => true,
            'created_by' => $user->id,
        ]);
    }

    protected function assertValidPair(
        string $businessId,
        string $sourceId,
        string $targetId,
        float $sourceQty,
        float $targetQty,
        ?string $ignoreId = null
    ): void {
        if ($sourceId === $targetId) {
            throw new \InvalidArgumentException('Barang sumber dan barang tujuan tidak boleh sama.');
        }

        if ($sourceQty <= 0 || $targetQty <= 0) {
            throw new \InvalidArgumentException('Kuantitas sumber dan kuantitas hasil harus lebih besar dari 0.');
        }

        $itemsCount = InventoryItem::query()
            ->where('business_id', $businessId)
            ->whereIn('id', [$sourceId, $targetId])
            ->count();

        if ($itemsCount < 2) {
            throw new \InvalidArgumentException('Barang sumber atau barang tujuan tidak ditemukan pada bisnismu.');
        }

        $duplicate = StockConversionTemplate::query()
            ->where('business_id', $businessId)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where(function ($q) use ($sourceId, $targetId) {
                $q->where(function ($same) use ($sourceId, $targetId) {
                    $same->where('source_inventory_item_id', $sourceId)
                        ->where('target_inventory_item_id', $targetId);
                })->orWhere(function ($rev) use ($sourceId, $targetId) {
                    $rev->where('source_inventory_item_id', $targetId)
                        ->where('target_inventory_item_id', $sourceId)
                        ->where('is_bidirectional', true)
                        ->where('is_active', true);
                });
            })
            ->exists();

        if ($duplicate) {
            throw new \DomainException('Template rasio untuk pasangan barang ini sudah tersedia.');
        }
    }
}
