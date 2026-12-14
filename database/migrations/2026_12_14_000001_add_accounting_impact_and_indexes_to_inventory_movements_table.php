<?php

declare(strict_types=1);

use App\Enums\InventoryAccountingImpact;
use App\Models\Inventory\StockAdjustment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            if (! Schema::hasColumn('inventory_movements', 'accounting_impact')) {
                $table->string('accounting_impact', 32)
                    ->default(InventoryAccountingImpact::Neutral->value)
                    ->after('movement_type');
            }

            if (! Schema::hasColumn('inventory_movements', 'pnl_effect_amount')) {
                $table->decimal('pnl_effect_amount', 18, 4)
                    ->default(0)
                    ->after('total_cost');
            }

            $table->index(
                ['business_id', 'accounting_impact', 'created_at', 'outlet_id'],
                'idx_inv_mov_pnl_agg'
            );

            $table->index(
                ['business_id', 'outlet_id', 'inventory_item_id', 'created_at', 'id'],
                'idx_inv_mov_cutoff_val'
            );
        });

        DB::transaction(function (): void {
            $operatingPnl = InventoryAccountingImpact::OperatingPnl->value;
            $openingEquity = InventoryAccountingImpact::OpeningEquity->value;
            $neutral = InventoryAccountingImpact::Neutral->value;

            // 1. Outgoing operating loss movements (+total_cost adds to OPEX loss)
            DB::statement(
                'UPDATE inventory_movements SET accounting_impact = ?, pnl_effect_amount = COALESCE(total_cost, 0) WHERE movement_type IN (?, ?, ?)',
                [$operatingPnl, 'waste', 'adjustment_out', 'opname_deficit']
            );

            // 2. Incoming operating recovery movements (-total_cost reduces OPEX loss)
            DB::statement(
                'UPDATE inventory_movements SET accounting_impact = ?, pnl_effect_amount = -COALESCE(total_cost, 0) WHERE movement_type IN (?, ?)',
                [$operatingPnl, 'opname_surplus', 'adjustment_in']
            );

            // 3. Reclassify legacy production adjustments as neutral (asset transformation, not free profit)
            if (Schema::hasTable('stock_adjustment_items') && Schema::hasColumn('stock_adjustment_items', 'reason')) {
                DB::statement(
                    'UPDATE inventory_movements
                     SET accounting_impact = ?, pnl_effect_amount = 0
                     WHERE reference_type = ?
                       AND movement_type IN (?, ?)
                       AND EXISTS (
                           SELECT 1
                           FROM stock_adjustment_items sai
                           WHERE sai.stock_adjustment_id = inventory_movements.reference_id
                             AND sai.inventory_item_id = inventory_movements.inventory_item_id
                             AND sai.reason = ?
                       )',
                    [$neutral, StockAdjustment::class, 'adjustment_in', 'adjustment_out', 'production']
                );

                // 4. Reclassify legacy initial stock adjustments as opening_equity (non-P&L)
                DB::statement(
                    'UPDATE inventory_movements
                     SET accounting_impact = ?, pnl_effect_amount = 0
                     WHERE reference_type = ?
                       AND EXISTS (
                           SELECT 1
                           FROM stock_adjustment_items sai
                           WHERE sai.stock_adjustment_id = inventory_movements.reference_id
                             AND sai.inventory_item_id = inventory_movements.inventory_item_id
                             AND sai.reason = ?
                       )',
                    [$openingEquity, StockAdjustment::class, 'initial_stock']
                );
            }

            // 5. Fallback for legacy initial stock movements without stock_adjustment_items reason
            DB::statement(
                'UPDATE inventory_movements
                 SET accounting_impact = ?, pnl_effect_amount = 0
                 WHERE movement_type = ?
                   AND (description LIKE ? OR description LIKE ?)',
                [$openingEquity, 'adjustment', 'Stok awal%', 'Initial stock%']
            );
        });
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropIndex('idx_inv_mov_pnl_agg');
            $table->dropIndex('idx_inv_mov_cutoff_val');

            if (Schema::hasColumn('inventory_movements', 'pnl_effect_amount')) {
                $table->dropColumn('pnl_effect_amount');
            }

            if (Schema::hasColumn('inventory_movements', 'accounting_impact')) {
                $table->dropColumn('accounting_impact');
            }
        });
    }
};
