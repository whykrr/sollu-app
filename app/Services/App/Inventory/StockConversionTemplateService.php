<?php

namespace App\Services\App\Inventory;

use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionLineRole;
use App\Enums\StockConversionType;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversionTemplate;
use App\Models\Inventory\StockConversionTemplateLine;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockConversionTemplateService
{
    public function create(array $data, User $user): StockConversionTemplate
    {
        return DB::transaction(function () use ($data, $user) {
            $type = StockConversionType::tryFrom((string) ($data['template_type'] ?? StockConversionType::ONE_TO_ONE->value))
                ?? StockConversionType::ONE_TO_ONE;

            if ($type === StockConversionType::ONE_TO_ONE) {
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
                    'template_type' => StockConversionType::ONE_TO_ONE,
                    'allocation_method' => null,
                    'source_inventory_item_id' => $data['source_inventory_item_id'],
                    'target_inventory_item_id' => $data['target_inventory_item_id'],
                    'source_qty' => (float) ($data['source_qty'] ?? 1),
                    'target_qty' => (float) $data['target_qty'],
                    'is_bidirectional' => (bool) ($data['is_bidirectional'] ?? false),
                    'is_active' => (bool) ($data['is_active'] ?? true),
                    'created_by' => $user->id,
                ]);
            }

            $allocationMethod = $type === StockConversionType::ONE_TO_MANY
                ? (StockConversionAllocationMethod::tryFrom((string) ($data['allocation_method'] ?? StockConversionAllocationMethod::CONVERSION_FACTOR->value))
                    ?? StockConversionAllocationMethod::CONVERSION_FACTOR)
                : null;

            $sources = $data['sources'] ?? [];
            $targets = $data['targets'] ?? [];

            $this->assertValidMultiTypeLines(
                businessId: $user->business_id,
                type: $type,
                allocationMethod: $allocationMethod,
                sources: $sources,
                targets: $targets,
            );

            $template = StockConversionTemplate::create([
                'business_id' => $user->business_id,
                'name' => filled($data['name'] ?? null) ? $data['name'] : null,
                'template_type' => $type,
                'allocation_method' => $allocationMethod,
                'source_inventory_item_id' => null,
                'target_inventory_item_id' => null,
                'source_qty' => null,
                'target_qty' => null,
                'is_bidirectional' => false,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'created_by' => $user->id,
            ]);

            $this->syncTemplateLines($template, $sources, $targets);

            return $template->fresh(['lines']);
        });
    }

    public function update(StockConversionTemplate $template, array $data): StockConversionTemplate
    {
        return DB::transaction(function () use ($template, $data) {
            $currentType = $template->template_type instanceof StockConversionType
                ? $template->template_type
                : (StockConversionType::tryFrom((string) ($template->template_type ?? 'one_to_one')) ?? StockConversionType::ONE_TO_ONE);

            $type = StockConversionType::tryFrom((string) ($data['template_type'] ?? $currentType->value))
                ?? $currentType;

            if ($type === StockConversionType::ONE_TO_ONE) {
                $sourceId = $data['source_inventory_item_id'] ?? $template->source_inventory_item_id;
                $targetId = $data['target_inventory_item_id'] ?? $template->target_inventory_item_id;
                $sourceQty = (float) ($data['source_qty'] ?? $template->source_qty ?? 1);
                $targetQty = (float) ($data['target_qty'] ?? $template->target_qty ?? 0);

                $this->assertValidPair(
                    businessId: $template->business_id,
                    sourceId: (string) $sourceId,
                    targetId: (string) $targetId,
                    sourceQty: $sourceQty,
                    targetQty: $targetQty,
                    ignoreId: $template->id,
                );

                $template->lines()->delete();

                $template->update([
                    'name' => array_key_exists('name', $data) ? (filled($data['name']) ? $data['name'] : null) : $template->name,
                    'template_type' => StockConversionType::ONE_TO_ONE,
                    'allocation_method' => null,
                    'source_inventory_item_id' => $sourceId,
                    'target_inventory_item_id' => $targetId,
                    'source_qty' => $sourceQty,
                    'target_qty' => $targetQty,
                    'is_bidirectional' => array_key_exists('is_bidirectional', $data) ? (bool) $data['is_bidirectional'] : $template->is_bidirectional,
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $template->is_active,
                ]);

                return $template->fresh();
            }

            $allocationMethod = $type === StockConversionType::ONE_TO_MANY
                ? (StockConversionAllocationMethod::tryFrom((string) ($data['allocation_method'] ?? $template->allocation_method?->value ?? StockConversionAllocationMethod::CONVERSION_FACTOR->value))
                    ?? StockConversionAllocationMethod::CONVERSION_FACTOR)
                : null;

            $sources = $data['sources'] ?? [];
            $targets = $data['targets'] ?? [];

            $this->assertValidMultiTypeLines(
                businessId: $template->business_id,
                type: $type,
                allocationMethod: $allocationMethod,
                sources: $sources,
                targets: $targets,
            );

            $template->update([
                'name' => array_key_exists('name', $data) ? (filled($data['name']) ? $data['name'] : null) : $template->name,
                'template_type' => $type,
                'allocation_method' => $allocationMethod,
                'source_inventory_item_id' => null,
                'target_inventory_item_id' => null,
                'source_qty' => null,
                'target_qty' => null,
                'is_bidirectional' => false,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $template->is_active,
            ]);

            $this->syncTemplateLines($template, $sources, $targets, replace: true);

            return $template->fresh(['lines']);
        });
    }

    public function delete(StockConversionTemplate $template): void
    {
        DB::transaction(function () use ($template) {
            $template->lines()->delete();
            $template->delete();
        });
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
            ->where('template_type', StockConversionType::ONE_TO_ONE->value)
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
            'template_type' => StockConversionType::ONE_TO_ONE,
            'source_inventory_item_id' => $sourceId,
            'target_inventory_item_id' => $targetId,
            'source_qty' => 1,
            'target_qty' => $normalizedTarget > 0 ? $normalizedTarget : $targetQty,
            'is_bidirectional' => false,
            'is_active' => true,
            'created_by' => $user->id,
        ]);
    }

    /**
     * Create a multi-type template directly from a many-to-one or one-to-many conversion document.
     */
    public function createMultiTypeFromConversion(
        string $businessId,
        StockConversionType $type,
        ?StockConversionAllocationMethod $allocationMethod,
        array $sources,
        array $targets,
        ?string $templateName,
        User $user
    ): ?StockConversionTemplate {
        if ($type === StockConversionType::ONE_TO_ONE) {
            return null;
        }

        $resolvedName = filled($templateName) ? trim((string) $templateName) : $this->buildDefaultTemplateName($type, $sources, $targets);

        $template = StockConversionTemplate::create([
            'business_id' => $businessId,
            'name' => $resolvedName,
            'template_type' => $type,
            'allocation_method' => $type === StockConversionType::ONE_TO_MANY ? $allocationMethod : null,
            'source_inventory_item_id' => null,
            'target_inventory_item_id' => null,
            'source_qty' => null,
            'target_qty' => null,
            'is_bidirectional' => false,
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $this->syncTemplateLines($template, $sources, $targets);

        return $template->fresh(['lines']);
    }

    /**
     * Batch-resolve 1:1 conversion factors (1 source = X target) for a given source item and target items.
     *
     * @param  array<int, string>  $targetIds
     * @return array<string, array{conversion_factor: float, template_id: string, template_name: ?string}>
     */
    public function resolveConversionFactorsForSource(string $businessId, string $sourceId, array $targetIds): array
    {
        $cleanTargetIds = array_values(array_unique(array_filter($targetIds, fn ($id) => is_string($id) && $id !== '' && $id !== $sourceId)));
        if ($sourceId === '' || $cleanTargetIds === []) {
            return [];
        }

        $templates = StockConversionTemplate::query()
            ->where('business_id', $businessId)
            ->where('template_type', StockConversionType::ONE_TO_ONE->value)
            ->where('is_active', true)
            ->where(function ($q) use ($sourceId, $cleanTargetIds) {
                $q->where(function ($fwd) use ($sourceId, $cleanTargetIds) {
                    $fwd->where('source_inventory_item_id', $sourceId)
                        ->whereIn('target_inventory_item_id', $cleanTargetIds);
                })->orWhere(function ($rev) use ($sourceId, $cleanTargetIds) {
                    $rev->where('is_bidirectional', true)
                        ->where('target_inventory_item_id', $sourceId)
                        ->whereIn('source_inventory_item_id', $cleanTargetIds);
                });
            })
            ->get(['id', 'name', 'source_inventory_item_id', 'target_inventory_item_id', 'source_qty', 'target_qty', 'is_bidirectional']);

        $result = [];

        foreach ($templates as $tpl) {
            $srcQty = (float) ($tpl->source_qty ?? 0);
            $tgtQty = (float) ($tpl->target_qty ?? 0);
            if ($srcQty <= 0 || $tgtQty <= 0) {
                continue;
            }

            if ($tpl->source_inventory_item_id === $sourceId) {
                $targetId = (string) $tpl->target_inventory_item_id;
                $factor = round($tgtQty / $srcQty, 4);
                if ($factor > 0) {
                    $result[$targetId] = [
                        'conversion_factor' => $factor,
                        'template_id' => $tpl->id,
                        'template_name' => $tpl->name,
                    ];
                }
            } elseif ($tpl->is_bidirectional && $tpl->target_inventory_item_id === $sourceId) {
                $targetId = (string) $tpl->source_inventory_item_id;
                $factor = round($srcQty / $tgtQty, 4);
                if ($factor > 0 && ! isset($result[$targetId])) {
                    $result[$targetId] = [
                        'conversion_factor' => $factor,
                        'template_id' => $tpl->id,
                        'template_name' => $tpl->name,
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * Shared DRY flat 1-level EXISTS catalog compatibility filter.
     * Ensures tenant-wide templates are usable by any outlet pair whose source/target items are available.
     */
    public function applyOutletCatalogFilter(Builder $query, string $fromOutletId, string $toOutletId): void
    {
        if ($fromOutletId === '' && $toOutletId === '') {
            return;
        }

        $query->where(function (Builder $outer) use ($fromOutletId, $toOutletId) {
            $outer->where(function (Builder $oneToOne) use ($fromOutletId, $toOutletId) {
                $oneToOne->where('stock_conversion_templates.template_type', StockConversionType::ONE_TO_ONE->value)
                    ->where(function (Builder $pair) use ($fromOutletId, $toOutletId) {
                        $pair->where(function (Builder $forward) use ($fromOutletId, $toOutletId) {
                            if ($fromOutletId !== '') {
                                $this->applyFlatOutletCatalogExists($forward, 'stock_conversion_templates.source_inventory_item_id', $fromOutletId, true);
                            }
                            if ($toOutletId !== '') {
                                $this->applyFlatOutletCatalogExists($forward, 'stock_conversion_templates.target_inventory_item_id', $toOutletId, false);
                            }
                        })->orWhere(function (Builder $reverse) use ($fromOutletId, $toOutletId) {
                            $reverse->where('stock_conversion_templates.is_bidirectional', true);
                            if ($fromOutletId !== '') {
                                $this->applyFlatOutletCatalogExists($reverse, 'stock_conversion_templates.target_inventory_item_id', $fromOutletId, true);
                            }
                            if ($toOutletId !== '') {
                                $this->applyFlatOutletCatalogExists($reverse, 'stock_conversion_templates.source_inventory_item_id', $toOutletId, false);
                            }
                        });
                    });
            })->orWhere(function (Builder $multi) use ($fromOutletId, $toOutletId) {
                $multi->whereIn('stock_conversion_templates.template_type', [
                    StockConversionType::MANY_TO_ONE->value,
                    StockConversionType::ONE_TO_MANY->value,
                ]);
                if ($fromOutletId !== '') {
                    $multi->whereNotExists(function ($badSrc) use ($fromOutletId) {
                        $this->applyIncompatibleTemplateLineExists($badSrc, StockConversionLineRole::SOURCE->value, $fromOutletId, true);
                    });
                }
                if ($toOutletId !== '') {
                    $multi->whereNotExists(function ($badTgt) use ($toOutletId) {
                        $this->applyIncompatibleTemplateLineExists($badTgt, StockConversionLineRole::TARGET->value, $toOutletId, false);
                    });
                }
            });
        });
    }

    protected function applyFlatOutletCatalogExists(Builder $query, string $itemColumn, string $outletId, bool $allowPositiveBalance): void
    {
        $query->whereExists(function ($sub) use ($itemColumn, $outletId, $allowPositiveBalance) {
            $sub->select(DB::raw(1))
                ->from('inventory_items as ii')
                ->join('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
                ->whereColumn('ii.id', $itemColumn)
                ->where('ii.is_active', true)
                ->where('pi.track_inventory', true)
                ->whereNull('pi.deleted_at')
                ->where(function ($access) use ($outletId, $allowPositiveBalance) {
                    $access->where('pi.item_type', 'raw_material')
                        ->orWhereExists(function ($op) use ($outletId) {
                            $op->select(DB::raw(1))
                                ->from('outlet_product')
                                ->whereColumn('outlet_product.product_id', 'pi.product_id')
                                ->where('outlet_product.outlet_id', $outletId)
                                ->where('outlet_product.is_enabled', true);
                        });

                    if ($allowPositiveBalance) {
                        $access->orWhereExists(function ($bal) use ($outletId) {
                            $bal->select(DB::raw(1))
                                ->from('inventory_balances')
                                ->whereColumn('inventory_balances.inventory_item_id', 'ii.id')
                                ->where('inventory_balances.outlet_id', $outletId)
                                ->where('inventory_balances.current_stock', '>', 0);
                        });
                    }
                });
        });
    }

    protected function applyIncompatibleTemplateLineExists($sub, string $role, string $outletId, bool $allowPositiveBalance): void
    {
        $sub->select(DB::raw(1))
            ->from('stock_conversion_template_lines as sctl')
            ->join('inventory_items as ii', 'sctl.inventory_item_id', '=', 'ii.id')
            ->join('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
            ->whereColumn('sctl.stock_conversion_template_id', 'stock_conversion_templates.id')
            ->where('sctl.role', $role)
            ->where(function ($incompatible) use ($outletId, $allowPositiveBalance) {
                $incompatible->where('ii.is_active', false)
                    ->orWhere('pi.track_inventory', false)
                    ->orWhereNotNull('pi.deleted_at')
                    ->orWhere(function ($noCatalog) use ($outletId, $allowPositiveBalance) {
                        $noCatalog->where('pi.item_type', '!=', 'raw_material')
                            ->whereNotExists(function ($op) use ($outletId) {
                                $op->select(DB::raw(1))
                                    ->from('outlet_product')
                                    ->whereColumn('outlet_product.product_id', 'pi.product_id')
                                    ->where('outlet_product.outlet_id', $outletId)
                                    ->where('outlet_product.is_enabled', true);
                            });

                        if ($allowPositiveBalance) {
                            $noCatalog->whereNotExists(function ($bal) use ($outletId) {
                                $bal->select(DB::raw(1))
                                    ->from('inventory_balances')
                                    ->whereColumn('inventory_balances.inventory_item_id', 'ii.id')
                                    ->where('inventory_balances.outlet_id', $outletId)
                                    ->where('inventory_balances.current_stock', '>', 0);
                            });
                        }
                    });
            });
    }

    protected function syncTemplateLines(StockConversionTemplate $template, array $sources, array $targets, bool $replace = false): void
    {
        if ($replace) {
            $template->lines()->delete();
        }

        $rows = [];
        $order = 0;

        foreach ($sources as $line) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'stock_conversion_template_id' => $template->id,
                'role' => StockConversionLineRole::SOURCE->value,
                'sort_order' => $order++,
                'inventory_item_id' => $line['inventory_item_id'],
                'qty' => (float) $line['qty'],
                'conversion_factor' => null,
            ];
        }

        $order = 0;
        foreach ($targets as $line) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'stock_conversion_template_id' => $template->id,
                'role' => StockConversionLineRole::TARGET->value,
                'sort_order' => $order++,
                'inventory_item_id' => $line['inventory_item_id'],
                'qty' => (float) $line['qty'],
                'conversion_factor' => isset($line['conversion_factor']) && (float) $line['conversion_factor'] > 0
                    ? (float) $line['conversion_factor']
                    : null,
            ];
        }

        if ($rows !== []) {
            StockConversionTemplateLine::insert($rows);
        }
    }

    protected function buildDefaultTemplateName(StockConversionType $type, array $sources, array $targets): string
    {
        if ($type === StockConversionType::MANY_TO_ONE) {
            $targetId = $targets[0]['inventory_item_id'] ?? null;
            $itemName = $targetId ? InventoryItem::where('id', $targetId)->value('name') : null;

            return 'Perakitan: '.($itemName ?: 'Produk Gabungan');
        }

        $sourceId = $sources[0]['inventory_item_id'] ?? null;
        $itemName = $sourceId ? InventoryItem::where('id', $sourceId)->value('name') : null;

        return 'Pemecahan: '.($itemName ?: 'Barang Induk');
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
            ->where('template_type', StockConversionType::ONE_TO_ONE->value)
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

    protected function assertValidMultiTypeLines(
        string $businessId,
        StockConversionType $type,
        ?StockConversionAllocationMethod $allocationMethod,
        array $sources,
        array $targets,
    ): void {
        if ($type === StockConversionType::MANY_TO_ONE) {
            if (count($sources) < 2 || count($targets) !== 1) {
                throw new \InvalidArgumentException('Template Banyak-ke-1 membutuhkan minimal 2 barang sumber dan tepat 1 barang tujuan.');
            }
        } elseif ($type === StockConversionType::ONE_TO_MANY) {
            if (count($sources) !== 1 || count($targets) < 2) {
                throw new \InvalidArgumentException('Template 1-ke-Banyak membutuhkan tepat 1 barang sumber dan minimal 2 barang tujuan.');
            }
        }

        $sourceIds = array_map(fn ($row) => (string) ($row['inventory_item_id'] ?? ''), $sources);
        $targetIds = array_map(fn ($row) => (string) ($row['inventory_item_id'] ?? ''), $targets);

        if (count($sourceIds) !== count(array_unique($sourceIds))) {
            throw new \InvalidArgumentException('Barang sumber tidak boleh duplikat.');
        }
        if (count($targetIds) !== count(array_unique($targetIds))) {
            throw new \InvalidArgumentException('Barang tujuan tidak boleh duplikat.');
        }
        if (array_intersect($sourceIds, $targetIds) !== []) {
            throw new \InvalidArgumentException('Barang sumber dan barang tujuan tidak boleh sama.');
        }

        foreach ($sources as $row) {
            if ((float) ($row['qty'] ?? 0) <= 0) {
                throw new \InvalidArgumentException('Kuantitas sumber harus lebih besar dari 0.');
            }
        }

        foreach ($targets as $row) {
            if ((float) ($row['qty'] ?? 0) <= 0) {
                throw new \InvalidArgumentException('Kuantitas hasil harus lebih besar dari 0.');
            }
            if ($type === StockConversionType::ONE_TO_MANY
                && $allocationMethod === StockConversionAllocationMethod::CONVERSION_FACTOR
                && (float) ($row['conversion_factor'] ?? 0) <= 0) {
                throw new \InvalidArgumentException('Faktor rasio konversi (1 : X) wajib diisi dan lebih besar dari 0 pada metode Faktor Rasio.');
            }
        }

        $allIds = array_values(array_unique(array_merge($sourceIds, $targetIds)));
        $validCount = InventoryItem::query()
            ->where('business_id', $businessId)
            ->whereIn('id', $allIds)
            ->count();

        if ($validCount < count($allIds)) {
            throw new \InvalidArgumentException('Ada barang sumber atau tujuan yang tidak valid untuk bisnismu.');
        }
    }
}
