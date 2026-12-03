<?php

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
        if (! Schema::hasTable('initial_stock_movement_type_backup')) {
            Schema::create('initial_stock_movement_type_backup', function (Blueprint $table) {
                $table->string('table_name');
                $table->uuid('record_id');
                $table->primary(['table_name', 'record_id']);
            });
        }

        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            if (! Schema::hasColumn('stock_adjustment_items', 'reason')) {
                $table->string('reason')->nullable()->after('inventory_item_id');
                $table->index('reason');
            }

            $table->text('description')->nullable()->change();
        });

        DB::transaction(function () {
            if (Schema::hasColumn('stock_adjustments', 'reason')) {
                DB::statement('
                    UPDATE stock_adjustment_items
                    SET reason = (
                        SELECT reason
                        FROM stock_adjustments
                        WHERE stock_adjustments.id = stock_adjustment_items.stock_adjustment_id
                    )
                    WHERE reason IS NULL
                ');
            }

            $movementIds = DB::table('inventory_movements')
                ->where('movement_type', 'initial_stock')
                ->pluck('id');

            if ($movementIds->isNotEmpty()) {
                $backupMovements = $movementIds->map(fn ($id) => [
                    'table_name' => 'inventory_movements',
                    'record_id' => $id,
                ])->all();

                foreach (array_chunk($backupMovements, 500) as $chunk) {
                    DB::table('initial_stock_movement_type_backup')->insertOrIgnore($chunk);
                }

                DB::table('inventory_movements')
                    ->where('movement_type', 'initial_stock')
                    ->update(['movement_type' => 'adjustment']);
            }

            $itemIds = DB::table('stock_adjustment_items')
                ->where('movement_type', 'initial_stock')
                ->pluck('id');

            if ($itemIds->isNotEmpty()) {
                $backupItems = $itemIds->map(fn ($id) => [
                    'table_name' => 'stock_adjustment_items',
                    'record_id' => $id,
                ])->all();

                foreach (array_chunk($backupItems, 500) as $chunk) {
                    DB::table('initial_stock_movement_type_backup')->insertOrIgnore($chunk);
                }

                DB::table('stock_adjustment_items')
                    ->where('movement_type', 'initial_stock')
                    ->update(['movement_type' => 'adjustment']);
            }
        });

        if (Schema::hasColumn('stock_adjustments', 'reason')) {
            Schema::table('stock_adjustments', function (Blueprint $table) {
                $table->dropColumn('reason');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('stock_adjustments', 'reason')) {
            Schema::table('stock_adjustments', function (Blueprint $table) {
                $table->string('reason')->nullable()->after('status');
            });
        }

        DB::transaction(function () {
            if (Schema::hasColumn('stock_adjustment_items', 'reason')) {
                DB::statement("
                    UPDATE stock_adjustments
                    SET reason = COALESCE(
                        (
                            SELECT reason
                            FROM stock_adjustment_items
                            WHERE stock_adjustment_items.stock_adjustment_id = stock_adjustments.id
                            LIMIT 1
                        ),
                        'correction'
                    )
                    WHERE reason IS NULL
                ");
            } else {
                DB::table('stock_adjustments')
                    ->whereNull('reason')
                    ->update(['reason' => 'correction']);
            }

            if (Schema::hasTable('initial_stock_movement_type_backup')) {
                $movementIds = DB::table('initial_stock_movement_type_backup')
                    ->where('table_name', 'inventory_movements')
                    ->pluck('record_id');

                if ($movementIds->isNotEmpty()) {
                    foreach ($movementIds->chunk(500) as $chunk) {
                        DB::table('inventory_movements')
                            ->whereIn('id', $chunk->all())
                            ->update(['movement_type' => 'initial_stock']);
                    }
                }

                $itemIds = DB::table('initial_stock_movement_type_backup')
                    ->where('table_name', 'stock_adjustment_items')
                    ->pluck('record_id');

                if ($itemIds->isNotEmpty()) {
                    foreach ($itemIds->chunk(500) as $chunk) {
                        DB::table('stock_adjustment_items')
                            ->whereIn('id', $chunk->all())
                            ->update(['movement_type' => 'initial_stock']);
                    }
                }
            }

            DB::table('stock_adjustment_items')
                ->whereNull('description')
                ->update(['description' => '']);
        });

        Schema::dropIfExists('initial_stock_movement_type_backup');

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->string('reason')->nullable(false)->change();
        });

        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            $table->text('description')->nullable(false)->change();

            if (Schema::hasColumn('stock_adjustment_items', 'reason')) {
                $table->dropIndex(['reason']);
                $table->dropColumn('reason');
            }
        });
    }
};
