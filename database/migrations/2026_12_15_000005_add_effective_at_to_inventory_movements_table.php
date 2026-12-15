<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            if (! Schema::hasColumn('inventory_movements', 'effective_at')) {
                $table->timestamp('effective_at')->nullable()->after('created_at');
            }

            $table->index(
                ['business_id', 'outlet_id', 'inventory_item_id', 'effective_at', 'created_at', 'id'],
                'idx_inv_mov_effective_card'
            );

            $table->index(
                ['business_id', 'accounting_impact', 'effective_at', 'outlet_id'],
                'idx_inv_mov_effective_pnl'
            );
        });

        DB::statement('UPDATE inventory_movements SET effective_at = created_at WHERE effective_at IS NULL');
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropIndex('idx_inv_mov_effective_card');
            $table->dropIndex('idx_inv_mov_effective_pnl');

            if (Schema::hasColumn('inventory_movements', 'effective_at')) {
                $table->dropColumn('effective_at');
            }
        });
    }
};
