<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "CREATE INDEX IF NOT EXISTS idx_tx_wholesale_open_ar ON transactions (business_id, outlet_id, status) WHERE channel = 'wholesale' AND (balance_due > 0 OR status = 'pending_approval')"
            );
        }

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->index(['business_id', 'status', 'outlet_id'], 'idx_po_biz_status_outlet');
        });

        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->index(['business_id', 'status', 'outlet_id'], 'idx_opnames_biz_status_outlet');
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->index(['business_id', 'status', 'outlet_id'], 'idx_adjustments_biz_status_outlet');
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->index(['outlet_id', 'status', 'created_at'], 'idx_shifts_outlet_status_created');
        });

        Schema::table('inventory_balances', function (Blueprint $table) {
            $table->index(['business_id', 'outlet_id', 'current_stock', 'minimum_stock'], 'idx_inv_bal_biz_out_stock');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_balances', function (Blueprint $table) {
            $table->dropIndex('idx_inv_bal_biz_out_stock');
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->dropIndex('idx_shifts_outlet_status_created');
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->dropIndex('idx_adjustments_biz_status_outlet');
        });

        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->dropIndex('idx_opnames_biz_status_outlet');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropIndex('idx_po_biz_status_outlet');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS idx_tx_wholesale_open_ar');
        }
    }
};
