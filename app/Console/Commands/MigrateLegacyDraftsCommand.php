<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AdjustmentStatus;
use App\Enums\CashFlowStatusEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\LandedCostStatus;
use App\Enums\OpeningBalanceStatus;
use App\Enums\PromotionStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesChannelEnum;
use App\Enums\SalesReturnStatus;
use App\Enums\StockConsumptionStatus;
use App\Enums\StockConversionStatus;
use App\Enums\StockTransferStatus;
use App\Enums\TransactionStatus;
use App\Models\Draft\DocumentDraft;
use App\Models\Inventory\LandedCost;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockConsumption;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Inventory\StockTransfer;
use App\Models\Promotion\Promotion;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use App\Services\App\Draft\DocumentDraftService;
use App\Services\App\Draft\DraftSummaryBuilder;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MigrateLegacyDraftsCommand extends Command
{
    protected $signature = 'drafts:migrate-legacy
                            {--dry-run : Simulate migration without writing or deleting records}
                            {--business= : Restrict migration to a specific business UUID}';

    protected $description = 'Migrate existing status=draft records from legacy main tables into document_drafts (Pusat Draf)';

    /**
     * @var array<string, string|null>
     */
    private array $rootUserCache = [];

    public function handle(DraftSummaryBuilder $summaryBuilder): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $businessId = $this->option('business');
        $businessId = is_string($businessId) && Str::isUuid($businessId) ? $businessId : null;

        if ($isDryRun) {
            $this->warn('[DRY RUN] Simulating legacy draft migration...');
        }

        $totalMigrated = 0;

        $totalMigrated += $this->migratePurchaseOrders($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateStockTransfers($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateStockAdjustments($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateStockConversions($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateStockConsumptions($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateLandedCosts($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateOpeningBalances($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateSalesInvoices($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateSalesReturns($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migrateCashTransactions($summaryBuilder, $businessId, $isDryRun);
        $totalMigrated += $this->migratePromotions($summaryBuilder, $businessId, $isDryRun);

        $this->info("Total legacy drafts processed: {$totalMigrated}");
        if (! $isDryRun) {
            Log::info("Legacy draft migration completed: {$totalMigrated} records migrated.");
        }

        return self::SUCCESS;
    }

    private function migratePurchaseOrders(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = PurchaseOrder::query()
            ->where('status', PurchaseOrderStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items.inventoryItem', 'supplier:id,name']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::PurchaseOrder, $summaryBuilder, $dryRun, function (PurchaseOrder $po): array {
            return [
                'outlet_id' => $po->outlet_id,
                'owner_id' => $po->created_by,
                'payload' => [
                    'outlet_id' => $po->outlet_id,
                    'supplier_id' => $po->supplier_id,
                    'supplier_name' => $po->supplier?->name,
                    'purchase_mode' => $po->is_direct_purchase ? 'direct' : 'po',
                    'order_date' => $po->order_date?->toDateString() ?? $po->order_date,
                    'expected_date' => $po->expected_date?->toDateString() ?? $po->expected_date,
                    'reference_number' => $po->reference_number,
                    'notes' => $po->notes,
                    'items' => $po->items->map(fn ($item) => [
                        'inventory_item_id' => $item->inventory_item_id,
                        'name' => $item->inventoryItem?->name,
                        'sku' => $item->inventoryItem?->sku,
                        'qty' => (float) ($item->qty_ordered ?? 0),
                        'unit_cost' => (float) ($item->purchase_price ?? 0),
                        'uom_id' => $item->uom_id ?? null,
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $po->id,
                    'legacy_number' => $po->po_number,
                    'supplier_name' => $po->supplier?->name,
                ],
            ];
        });
    }

    private function migrateStockTransfers(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = StockTransfer::query()
            ->where('status', StockTransferStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items.inventoryItem', 'toOutlet:id,name']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::StockTransfer, $summaryBuilder, $dryRun, function (StockTransfer $t): array {
            return [
                'outlet_id' => $t->from_outlet_id,
                'owner_id' => $t->requested_by ?? null,
                'payload' => [
                    'from_outlet_id' => $t->from_outlet_id,
                    'to_outlet_id' => $t->to_outlet_id,
                    'to_outlet_name' => $t->toOutlet?->name,
                    'notes' => $t->notes,
                    'items' => $t->items->map(fn ($item) => [
                        'inventory_item_id' => $item->inventory_item_id,
                        'name' => $item->inventoryItem?->name,
                        'sku' => $item->inventoryItem?->sku,
                        'qty' => (float) ($item->qty_requested ?? $item->qty ?? 0),
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $t->id,
                    'legacy_number' => $t->transfer_number,
                    'to_outlet_name' => $t->toOutlet?->name,
                ],
            ];
        });
    }

    private function migrateStockAdjustments(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = StockAdjustment::query()
            ->where('status', AdjustmentStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items.inventoryItem']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::StockAdjustment, $summaryBuilder, $dryRun, function (StockAdjustment $adj): array {
            return [
                'outlet_id' => $adj->outlet_id,
                'owner_id' => $adj->created_by,
                'payload' => [
                    'outlet_id' => $adj->outlet_id,
                    'notes' => $adj->notes,
                    'items' => $adj->items->map(fn ($item) => [
                        'inventory_item_id' => $item->inventory_item_id,
                        'name' => $item->inventoryItem?->name,
                        'sku' => $item->inventoryItem?->sku,
                        'qty_delta' => (float) ($item->qty_change ?? 0),
                        'qty_change' => (float) ($item->qty_change ?? 0),
                        'unit_cost' => (float) ($item->unit_cost ?? 0),
                        'reason' => $item->reason instanceof \BackedEnum ? $item->reason->value : ($item->reason ?? null),
                        'description' => $item->description,
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $adj->id,
                    'legacy_number' => $adj->adjustment_number,
                ],
            ];
        });
    }

    private function migrateStockConversions(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = StockConversion::query()
            ->where('status', StockConversionStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items.sourceInventoryItem', 'items.targetInventoryItem', 'lines.inventoryItem']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::StockConversion, $summaryBuilder, $dryRun, function (StockConversion $conv): array {
            $inputItems = [];
            $outputItems = [];
            foreach ($conv->lines as $line) {
                $role = $line->role instanceof \BackedEnum ? $line->role->value : (string) $line->role;
                $row = [
                    'inventory_item_id' => $line->inventory_item_id,
                    'name' => $line->inventoryItem?->name,
                    'sku' => $line->inventoryItem?->sku,
                    'qty' => (float) ($line->qty ?? 0),
                    'conversion_factor' => $line->conversion_factor !== null ? (float) $line->conversion_factor : null,
                    'unit_cost' => (float) ($line->unit_cost ?? 0),
                    'notes' => $line->notes,
                ];
                if ($role === 'source') {
                    $inputItems[] = $row;
                } else {
                    $outputItems[] = $row;
                }
            }

            $pairItems = $conv->items->map(fn ($item) => [
                'template_id' => $item->template_id,
                'source_inventory_item_id' => $item->source_inventory_item_id,
                'source_name' => $item->sourceInventoryItem?->name,
                'source_code' => $item->sourceInventoryItem?->sku,
                'target_inventory_item_id' => $item->target_inventory_item_id,
                'target_name' => $item->targetInventoryItem?->name,
                'target_code' => $item->targetInventoryItem?->sku,
                'source_qty' => (float) ($item->source_qty ?? 0),
                'target_qty' => (float) ($item->target_qty ?? 0),
                'notes' => $item->notes,
            ])->values()->all();

            return [
                'outlet_id' => $conv->from_outlet_id,
                'owner_id' => $conv->created_by,
                'payload' => [
                    'outlet_id' => $conv->from_outlet_id,
                    'from_outlet_id' => $conv->from_outlet_id,
                    'target_outlet_id' => $conv->to_outlet_id,
                    'to_outlet_id' => $conv->to_outlet_id,
                    'is_cross_outlet' => (bool) $conv->is_cross_outlet,
                    'mode' => $conv->conversion_type instanceof \BackedEnum ? $conv->conversion_type->value : $conv->conversion_type,
                    'conversion_type' => $conv->conversion_type instanceof \BackedEnum ? $conv->conversion_type->value : $conv->conversion_type,
                    'conversion_mode' => $conv->conversion_mode instanceof \BackedEnum ? $conv->conversion_mode->value : $conv->conversion_mode,
                    'allocation_method' => $conv->allocation_method instanceof \BackedEnum ? $conv->allocation_method->value : $conv->allocation_method,
                    'template_id' => $conv->template_id,
                    'notes' => $conv->notes,
                    'items' => $pairItems,
                    'input_items' => $inputItems,
                    'output_items' => $outputItems,
                ],
                'meta' => [
                    'legacy_id' => $conv->id,
                    'legacy_number' => $conv->conversion_number,
                ],
            ];
        });
    }

    private function migrateStockConsumptions(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = StockConsumption::query()
            ->where('status', StockConsumptionStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items.inventoryItem']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::StockConsumption, $summaryBuilder, $dryRun, function (StockConsumption $c): array {
            return [
                'outlet_id' => $c->outlet_id,
                'owner_id' => $c->created_by,
                'payload' => [
                    'outlet_id' => $c->outlet_id,
                    'consumption_date' => $c->consumption_date?->toDateString() ?? $c->consumption_date,
                    'category' => $c->category instanceof \BackedEnum ? $c->category->value : $c->category,
                    'recipient_name' => $c->recipient_name,
                    'department_name' => $c->department_name,
                    'notes' => $c->notes,
                    'items' => $c->items->map(fn ($item) => [
                        'inventory_item_id' => $item->inventory_item_id,
                        'name' => $item->inventoryItem?->name,
                        'qty' => (float) ($item->qty ?? 0),
                        'notes' => $item->notes ?? null,
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $c->id,
                    'legacy_number' => $c->consumption_number,
                ],
            ];
        });
    }

    private function migrateLandedCosts(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = LandedCost::query()
            ->where('status', LandedCostStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['charges', 'receipts']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::LandedCost, $summaryBuilder, $dryRun, function (LandedCost $lc): array {
            return [
                'outlet_id' => $lc->outlet_id,
                'owner_id' => $lc->created_by,
                'payload' => [
                    'outlet_id' => $lc->outlet_id,
                    'effective_date' => $lc->effective_date?->toDateString() ?? $lc->effective_date,
                    'allocation_method' => $lc->allocation_method instanceof \BackedEnum ? $lc->allocation_method->value : $lc->allocation_method,
                    'vendor_name' => $lc->vendor_name,
                    'reference_number' => $lc->reference_number,
                    'notes' => $lc->notes,
                    'goods_receipt_ids' => $lc->receipts->pluck('id')->all(),
                    'charges' => $lc->charges->map(fn ($ch) => [
                        'charge_type' => $ch->charge_type instanceof \BackedEnum ? $ch->charge_type->value : $ch->charge_type,
                        'description' => $ch->description,
                        'amount' => (float) ($ch->amount ?? 0),
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $lc->id,
                    'legacy_number' => $lc->landed_cost_number,
                ],
            ];
        });
    }

    private function migrateOpeningBalances(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = StockOpeningBalance::query()
            ->where('status', OpeningBalanceStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items.inventoryItem']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::OpeningBalance, $summaryBuilder, $dryRun, function (StockOpeningBalance $ob): array {
            return [
                'outlet_id' => $ob->outlet_id,
                'owner_id' => $ob->created_by,
                'payload' => [
                    'outlet_id' => $ob->outlet_id,
                    'mode' => $ob->mode instanceof \BackedEnum ? $ob->mode->value : $ob->mode,
                    'effective_date' => $ob->effective_date,
                    'recalculate_retroactive_cogs' => (bool) $ob->recalculate_retroactive_cogs,
                    'notes' => $ob->notes,
                    'items' => $ob->items->map(fn ($item) => [
                        'inventory_item_id' => $item->inventory_item_id,
                        'name' => $item->inventoryItem?->name,
                        'qty_delta' => (float) ($item->qty_delta ?? 0),
                        'target_qty' => $item->target_qty !== null ? (float) $item->target_qty : null,
                        'unit_cost' => (float) ($item->unit_cost ?? 0),
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $ob->id,
                    'legacy_number' => $ob->document_number,
                ],
            ];
        });
    }

    private function migrateSalesInvoices(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = Transaction::query()
            ->where('channel', SalesChannelEnum::Wholesale->value)
            ->where('status', TransactionStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items', 'customer:id,name']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::SalesInvoice, $summaryBuilder, $dryRun, function (Transaction $tx): array {
            return [
                'outlet_id' => $tx->outlet_id,
                'owner_id' => $tx->cashier_id ?? null,
                'payload' => [
                    'outlet_id' => $tx->outlet_id,
                    'customer_id' => $tx->customer_id,
                    'customer_name' => $tx->customer?->name,
                    'notes' => $tx->notes ?? null,
                    'items' => $tx->items->map(fn ($item) => [
                        'product_id' => $item->product_id ?? null,
                        'product_item_id' => $item->product_item_id ?? null,
                        'name' => $item->product_name ?? null,
                        'qty' => (float) ($item->qty ?? $item->quantity ?? 0),
                        'unit_price' => (float) ($item->price ?? $item->unit_price ?? 0),
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $tx->id,
                    'legacy_number' => $tx->invoice_number ?? $tx->transaction_code ?? null,
                    'customer_name' => $tx->customer?->name,
                ],
            ];
        });
    }

    private function migrateSalesReturns(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = SalesReturn::query()
            ->where('status', SalesReturnStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['items']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::SalesReturn, $summaryBuilder, $dryRun, function (SalesReturn $sr): array {
            return [
                'outlet_id' => $sr->outlet_id,
                'owner_id' => $sr->created_by,
                'payload' => [
                    'outlet_id' => $sr->outlet_id,
                    'transaction_id' => $sr->transaction_id,
                    'transaction_date' => $sr->transaction_date,
                    'return_date' => $sr->return_date?->toDateString() ?? $sr->return_date,
                    'refund_method' => $sr->refund_method instanceof \BackedEnum ? $sr->refund_method->value : $sr->refund_method,
                    'payment_method_id' => $sr->payment_method_id,
                    'post_to_cash_flow' => (bool) $sr->post_to_cash_flow,
                    'reason' => $sr->reason,
                    'notes' => $sr->notes,
                    'items' => $sr->items->map(fn ($item) => [
                        'transaction_item_id' => $item->transaction_item_id ?? null,
                        'qty' => (float) ($item->qty_returned ?? $item->qty ?? 0),
                        'disposition' => $item->disposition instanceof \BackedEnum ? $item->disposition->value : ($item->disposition ?? null),
                    ])->values()->all(),
                ],
                'meta' => [
                    'legacy_id' => $sr->id,
                    'legacy_number' => $sr->return_number,
                    'transaction_id' => $sr->transaction_id,
                ],
            ];
        });
    }

    private function migrateCashTransactions(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = CashTransaction::query()
            ->where('status', CashFlowStatusEnum::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId));

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::CashFlow, $summaryBuilder, $dryRun, function (CashTransaction $ct): array {
            return [
                'outlet_id' => $ct->outlet_id,
                'owner_id' => $ct->created_by,
                'payload' => [
                    'outlet_id' => $ct->outlet_id,
                    'cash_category_id' => $ct->cash_category_id,
                    'payment_method_id' => $ct->payment_method_id,
                    'type' => $ct->type instanceof \BackedEnum ? $ct->type->value : $ct->type,
                    'transaction_date' => $ct->transaction_date?->toDateString() ?? $ct->transaction_date,
                    'amount' => (float) $ct->amount,
                    'counterparty_name' => $ct->counterparty_name,
                    'description' => $ct->description,
                ],
                'meta' => [
                    'legacy_id' => $ct->id,
                    'legacy_number' => $ct->reference_number,
                ],
            ];
        });
    }

    private function migratePromotions(DraftSummaryBuilder $summaryBuilder, ?string $businessId, bool $dryRun): int
    {
        $query = Promotion::query()
            ->where('status', PromotionStatus::Draft->value)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['outlets:id']);

        return $this->processRecords($query->get(), DraftDocumentTypeEnum::Promotion, $summaryBuilder, $dryRun, function (Promotion $p): array {
            return [
                'outlet_id' => null,
                'owner_id' => $p->created_by,
                'payload' => [
                    'name' => $p->name,
                    'description' => $p->description,
                    'application_mode' => $p->application_mode instanceof \BackedEnum ? $p->application_mode->value : $p->application_mode,
                    'promo_code' => $p->promo_code,
                    'target_scope' => $p->target_scope instanceof \BackedEnum ? $p->target_scope->value : $p->target_scope,
                    'discount_type' => $p->discount_type instanceof \BackedEnum ? $p->discount_type->value : $p->discount_type,
                    'discount_value' => (float) $p->discount_value,
                    'max_discount_amount' => $p->max_discount_amount !== null ? (float) $p->max_discount_amount : null,
                    'min_subtotal' => $p->min_subtotal !== null ? (float) $p->min_subtotal : null,
                    'min_quantity' => $p->min_quantity,
                    'applies_to_all_outlets' => (bool) $p->applies_to_all_outlets,
                    'outlet_ids' => $p->outlets->pluck('id')->all(),
                    'start_date' => $p->start_date?->toDateString() ?? $p->start_date,
                    'end_date' => $p->end_date?->toDateString() ?? $p->end_date,
                    'start_time' => $p->start_time,
                    'end_time' => $p->end_time,
                    'days_of_week' => $p->days_of_week,
                ],
                'meta' => [
                    'legacy_id' => $p->id,
                ],
            ];
        });
    }

    /**
     * @param  iterable<int, Model>  $records
     * @param  callable(Model): array{outlet_id: ?string, owner_id: ?string, payload: array<string, mixed>, meta: array<string, mixed>}  $mapper
     */
    private function processRecords(
        iterable $records,
        DraftDocumentTypeEnum $type,
        DraftSummaryBuilder $summaryBuilder,
        bool $dryRun,
        callable $mapper,
    ): int {
        $count = 0;

        foreach ($records as $record) {
            $mapped = $mapper($record);
            $businessId = (string) $record->getAttribute('business_id');
            $ownerId = $mapped['owner_id'] ?: $this->resolveRootUserId($businessId);

            if (! $ownerId) {
                $this->warn("Skipped {$type->value} {$record->getKey()}: no owner user found for business {$businessId}.");

                continue;
            }

            $alreadyMigrated = DocumentDraft::query()
                ->where('business_id', $businessId)
                ->where('document_type', $type->value)
                ->where('summary_meta->legacy_id', $record->getKey())
                ->exists();

            if ($alreadyMigrated) {
                continue;
            }

            if ($dryRun) {
                $this->line("[DRY RUN] Would migrate {$type->value} {$record->getKey()} -> owner {$ownerId}");
                $count++;

                continue;
            }

            $built = $summaryBuilder->build($type, $mapped['payload'], $mapped['meta']);
            $lastEdited = $record->getAttribute('updated_at') ?? now();

            DB::transaction(function () use ($record, $businessId, $mapped, $type, $built, $ownerId, $lastEdited): void {
                DocumentDraft::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'outlet_id' => $type->isOutletScoped() ? $mapped['outlet_id'] : null,
                    'document_type' => $type->value,
                    'title' => $built['title'],
                    'summary_meta' => $built['summary_meta'],
                    'payload' => $mapped['payload'],
                    'schema_version' => 1,
                    'created_by' => $ownerId,
                    'assigned_to' => $ownerId,
                    'last_edited_by' => $ownerId,
                    'last_edited_at' => $lastEdited,
                    'expires_at' => now()->addDays(DocumentDraftService::RETENTION_DAYS),
                ]);

                $record->delete();
            });

            $count++;
        }

        if ($count > 0) {
            $this->line("{$type->value}: {$count} draft(s) processed.");
        }

        return $count;
    }

    private function resolveRootUserId(string $businessId): ?string
    {
        if (array_key_exists($businessId, $this->rootUserCache)) {
            return $this->rootUserCache[$businessId];
        }

        $id = User::query()
            ->where('business_id', $businessId)
            ->orderByDesc('is_root_user')
            ->value('id');

        return $this->rootUserCache[$businessId] = $id ? (string) $id : null;
    }
}
