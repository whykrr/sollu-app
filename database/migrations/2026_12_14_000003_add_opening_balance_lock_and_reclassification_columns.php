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
        Schema::table('outlets', function (Blueprint $table): void {
            if (! Schema::hasColumn('outlets', 'opening_balance_locked_at')) {
                $table->timestamp('opening_balance_locked_at')->nullable()->after('is_stock_frozen');
            }

            if (! Schema::hasColumn('outlets', 'opening_balance_locked_by')) {
                $table->uuid('opening_balance_locked_by')->nullable()->after('opening_balance_locked_at');
                $table->foreign('opening_balance_locked_by')->references('id')->on('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('outlets', 'opening_balance_lock_reason')) {
                $table->text('opening_balance_lock_reason')->nullable()->after('opening_balance_locked_by');
            }
        });

        Schema::table('stock_adjustments', function (Blueprint $table): void {
            if (! Schema::hasColumn('stock_adjustments', 'accounting_impact')) {
                $table->string('accounting_impact', 32)
                    ->default(InventoryAccountingImpact::OperatingPnl->value)
                    ->after('status');
            }

            if (! Schema::hasColumn('stock_adjustments', 'reclassified_at')) {
                $table->timestamp('reclassified_at')->nullable()->after('void_reason');
            }

            if (! Schema::hasColumn('stock_adjustments', 'reclassified_by')) {
                $table->uuid('reclassified_by')->nullable()->after('reclassified_at');
                $table->foreign('reclassified_by')->references('id')->on('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('stock_adjustments', 'reclassification_reason')) {
                $table->text('reclassification_reason')->nullable()->after('reclassified_by');
            }

            $table->index(
                ['business_id', 'accounting_impact', 'status'],
                'idx_stock_adj_impact_status'
            );
        });

        // Mark legacy system initial_stock adjustment headers as opening_equity
        if (Schema::hasTable('stock_adjustment_items') && Schema::hasColumn('stock_adjustment_items', 'reason')) {
            DB::statement(
                'UPDATE stock_adjustments
                 SET accounting_impact = ?
                 WHERE EXISTS (
                     SELECT 1
                     FROM stock_adjustment_items sai
                     WHERE sai.stock_adjustment_id = stock_adjustments.id
                       AND sai.reason = ?
                 )',
                [InventoryAccountingImpact::OpeningEquity->value, 'initial_stock']
            );
        }

        // Also keep inventory_movements synced if any header had initial_stock
        if (Schema::hasTable('inventory_movements') && Schema::hasColumn('inventory_movements', 'accounting_impact')) {
            DB::statement(
                'UPDATE inventory_movements
                 SET accounting_impact = ?, pnl_effect_amount = 0
                 WHERE reference_type = ?
                   AND reference_id IN (
                       SELECT id FROM stock_adjustments WHERE accounting_impact = ?
                   )',
                [
                    InventoryAccountingImpact::OpeningEquity->value,
                    StockAdjustment::class,
                    InventoryAccountingImpact::OpeningEquity->value,
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table): void {
            $table->dropIndex('idx_stock_adj_impact_status');

            if (Schema::hasColumn('stock_adjustments', 'reclassified_by')) {
                $table->dropForeign(['reclassified_by']);
                $table->dropColumn('reclassified_by');
            }

            if (Schema::hasColumn('stock_adjustments', 'reclassification_reason')) {
                $table->dropColumn('reclassification_reason');
            }

            if (Schema::hasColumn('stock_adjustments', 'reclassified_at')) {
                $table->dropColumn('reclassified_at');
            }

            if (Schema::hasColumn('stock_adjustments', 'accounting_impact')) {
                $table->dropColumn('accounting_impact');
            }
        });

        Schema::table('outlets', function (Blueprint $table): void {
            if (Schema::hasColumn('outlets', 'opening_balance_locked_by')) {
                $table->dropForeign(['opening_balance_locked_by']);
                $table->dropColumn('opening_balance_locked_by');
            }

            if (Schema::hasColumn('outlets', 'opening_balance_lock_reason')) {
                $table->dropColumn('opening_balance_lock_reason');
            }

            if (Schema::hasColumn('outlets', 'opening_balance_locked_at')) {
                $table->dropColumn('opening_balance_locked_at');
            }
        });
    }
};
