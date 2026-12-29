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
        Schema::table('stock_opnames', function (Blueprint $table): void {
            if (! Schema::hasColumn('stock_opnames', 'opname_mode')) {
                $table->string('opname_mode', 20)->default('managed')->after('status');
            }

            if (! Schema::hasColumn('stock_opnames', 'scope_type')) {
                $table->string('scope_type', 20)->default('custom')->after('opname_mode');
            }

            if (! Schema::hasColumn('stock_opnames', 'scope_category_id')) {
                $table->uuid('scope_category_id')->nullable()->after('scope_type');
                $table->foreign('scope_category_id')->references('id')->on('product_categories')->nullOnDelete();
            }

            if (! Schema::hasColumn('stock_opnames', 'version')) {
                $table->unsignedInteger('version')->default(1)->after('auto_froze_outlet');
            }

            if (! Schema::hasColumn('stock_opnames', 'submitted_by')) {
                $table->uuid('submitted_by')->nullable()->after('created_by');
                $table->foreign('submitted_by')->references('id')->on('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('stock_opnames', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            }

            if (! Schema::hasColumn('stock_opnames', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            }

            if (! Schema::hasColumn('stock_opnames', 'total_items_count')) {
                $table->unsignedInteger('total_items_count')->default(0)->after('notes');
            }

            if (! Schema::hasColumn('stock_opnames', 'counted_items_count')) {
                $table->unsignedInteger('counted_items_count')->default(0)->after('total_items_count');
            }

            if (! Schema::hasColumn('stock_opnames', 'variance_items_count')) {
                $table->unsignedInteger('variance_items_count')->default(0)->after('counted_items_count');
            }

            if (! Schema::hasColumn('stock_opnames', 'net_financial_impact')) {
                $table->decimal('net_financial_impact', 18, 2)->default(0)->after('variance_items_count');
            }
        });

        Schema::table('stock_opname_items', function (Blueprint $table): void {
            if (Schema::hasColumn('stock_opname_items', 'actual_qty')) {
                $table->decimal('actual_qty', 15, 4)->nullable()->change();
            }

            if (Schema::hasColumn('stock_opname_items', 'difference_qty')) {
                $table->decimal('difference_qty', 15, 4)->nullable()->change();
            }

            if (! Schema::hasColumn('stock_opname_items', 'counted_at')) {
                $table->timestamp('counted_at')->nullable()->after('difference_qty');
            }

            if (! Schema::hasColumn('stock_opname_items', 'counted_by')) {
                $table->uuid('counted_by')->nullable()->after('counted_at');
                $table->foreign('counted_by')->references('id')->on('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('stock_opname_items', 'late_pre_count_delta')) {
                $table->decimal('late_pre_count_delta', 18, 4)->default(0)->after('concurrent_movement_delta');
            }

            if (! Schema::hasColumn('stock_opname_items', 'estimated_unit_cost')) {
                $table->decimal('estimated_unit_cost', 18, 4)->nullable()->after('unit_cost_applied');
            }

            if (! Schema::hasColumn('stock_opname_items', 'financial_impact')) {
                $table->decimal('financial_impact', 18, 2)->nullable()->after('estimated_unit_cost');
            }

            if (! Schema::hasColumn('stock_opname_items', 'updated_at')) {
                $table->timestamp('updated_at')->nullable()->after('financial_impact');
            }
        });

        $this->deduplicateOpnameItems();
        $this->backfillLegacyData();

        $this->addIndexSafely('stock_opname_items', ['stock_opname_id', 'inventory_item_id'], 'uq_opname_items_doc_item', unique: true);
        $this->addIndexSafely('stock_opname_items', ['stock_opname_id', 'counted_at'], 'idx_opname_items_doc_counted');
        $this->addIndexSafely('stock_opname_items', ['stock_opname_id', 'difference_qty'], 'idx_opname_items_doc_diff');
        $this->addIndexSafely('stock_opname_items', ['inventory_item_id', 'stock_opname_id'], 'idx_opname_items_item_doc');

        $this->addIndexSafely('stock_opnames', ['business_id', 'outlet_id', 'created_at'], 'idx_opnames_biz_outlet_created');
        $this->addIndexSafely('stock_opnames', ['business_id', 'outlet_id', 'status', 'approved_at'], 'idx_opnames_biz_outlet_approved');

        $this->addIndexSafely(
            'inventory_movements',
            ['business_id', 'outlet_id', 'inventory_item_id', 'created_at'],
            'idx_inv_mov_live_opname_delta'
        );

        // PostgreSQL partial unique index: strict 1 active session per outlet.
        // Pre-check prevents breaking deploy if legacy production DB already contains >1 active session.
        if (DB::getDriverName() === 'pgsql') {
            $hasDuplicateActive = DB::table('stock_opnames')
                ->select('business_id', 'outlet_id')
                ->whereIn('status', ['in_progress', 'pending_approval'])
                ->groupBy('business_id', 'outlet_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if (! $hasDuplicateActive) {
                DB::statement(
                    "CREATE UNIQUE INDEX IF NOT EXISTS uq_stock_opnames_active_outlet ON stock_opnames (business_id, outlet_id) WHERE status IN ('in_progress', 'pending_approval')"
                );
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS uq_stock_opnames_active_outlet');
        }

        $this->dropIndexSafely('inventory_movements', 'idx_inv_mov_live_opname_delta');
        $this->dropIndexSafely('stock_opnames', 'idx_opnames_biz_outlet_approved');
        $this->dropIndexSafely('stock_opnames', 'idx_opnames_biz_outlet_created');
        $this->dropIndexSafely('stock_opname_items', 'idx_opname_items_item_doc');
        $this->dropIndexSafely('stock_opname_items', 'idx_opname_items_doc_diff');
        $this->dropIndexSafely('stock_opname_items', 'idx_opname_items_doc_counted');
        $this->dropIndexSafely('stock_opname_items', 'uq_opname_items_doc_item');

        Schema::table('stock_opname_items', function (Blueprint $table): void {
            if (Schema::hasColumn('stock_opname_items', 'counted_by')) {
                $table->dropForeign(['counted_by']);
                $table->dropColumn('counted_by');
            }

            $cols = array_values(array_filter([
                Schema::hasColumn('stock_opname_items', 'updated_at') ? 'updated_at' : null,
                Schema::hasColumn('stock_opname_items', 'financial_impact') ? 'financial_impact' : null,
                Schema::hasColumn('stock_opname_items', 'estimated_unit_cost') ? 'estimated_unit_cost' : null,
                Schema::hasColumn('stock_opname_items', 'late_pre_count_delta') ? 'late_pre_count_delta' : null,
                Schema::hasColumn('stock_opname_items', 'counted_at') ? 'counted_at' : null,
            ]));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('stock_opnames', function (Blueprint $table): void {
            foreach (['submitted_by', 'scope_category_id'] as $fkCol) {
                if (Schema::hasColumn('stock_opnames', $fkCol)) {
                    $table->dropForeign([$fkCol]);
                    $table->dropColumn($fkCol);
                }
            }

            $cols = array_values(array_filter([
                Schema::hasColumn('stock_opnames', 'net_financial_impact') ? 'net_financial_impact' : null,
                Schema::hasColumn('stock_opnames', 'variance_items_count') ? 'variance_items_count' : null,
                Schema::hasColumn('stock_opnames', 'counted_items_count') ? 'counted_items_count' : null,
                Schema::hasColumn('stock_opnames', 'total_items_count') ? 'total_items_count' : null,
                Schema::hasColumn('stock_opnames', 'approved_at') ? 'approved_at' : null,
                Schema::hasColumn('stock_opnames', 'submitted_at') ? 'submitted_at' : null,
                Schema::hasColumn('stock_opnames', 'version') ? 'version' : null,
                Schema::hasColumn('stock_opnames', 'scope_type') ? 'scope_type' : null,
                Schema::hasColumn('stock_opnames', 'opname_mode') ? 'opname_mode' : null,
            ]));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }

    private function deduplicateOpnameItems(): void
    {
        $duplicates = DB::table('stock_opname_items')
            ->select('stock_opname_id', 'inventory_item_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('stock_opname_id', 'inventory_item_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $dup) {
            $ids = DB::table('stock_opname_items')
                ->where('stock_opname_id', $dup->stock_opname_id)
                ->where('inventory_item_id', $dup->inventory_item_id)
                ->orderByDesc('id')
                ->pluck('id')
                ->all();

            // Keep the first row, remove extras
            array_shift($ids);
            if ($ids !== []) {
                DB::table('stock_opname_items')->whereIn('id', $ids)->delete();
            }
        }
    }

    private function backfillLegacyData(): void
    {
        // Backfill counted_at for legacy rows with actual_qty already recorded
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                'UPDATE stock_opname_items soi
                 SET counted_at = COALESCE(so.snapshot_at, so.created_at)
                 FROM stock_opnames so
                 WHERE soi.stock_opname_id = so.id
                   AND soi.actual_qty IS NOT NULL
                   AND soi.counted_at IS NULL'
            );

            DB::statement(
                "UPDATE stock_opnames
                 SET approved_at = updated_at
                 WHERE status = 'approved' AND approved_at IS NULL"
            );

            DB::statement(
                'UPDATE stock_opnames so
                 SET total_items_count = agg.total_cnt,
                     counted_items_count = agg.counted_cnt,
                     variance_items_count = agg.variance_cnt
                 FROM (
                     SELECT stock_opname_id,
                            COUNT(*) AS total_cnt,
                            COUNT(actual_qty) AS counted_cnt,
                            SUM(CASE WHEN ABS(COALESCE(difference_qty, 0)) > 0.0001 THEN 1 ELSE 0 END) AS variance_cnt
                     FROM stock_opname_items
                     GROUP BY stock_opname_id
                 ) agg
                 WHERE so.id = agg.stock_opname_id'
            );
        } else {
            // SQLite-safe backfill
            $opnames = DB::table('stock_opnames')->get(['id', 'status', 'snapshot_at', 'created_at', 'updated_at']);
            foreach ($opnames as $op) {
                $cutoff = $op->snapshot_at ?? $op->created_at;
                DB::table('stock_opname_items')
                    ->where('stock_opname_id', $op->id)
                    ->whereNotNull('actual_qty')
                    ->whereNull('counted_at')
                    ->update(['counted_at' => $cutoff]);

                $agg = DB::table('stock_opname_items')
                    ->where('stock_opname_id', $op->id)
                    ->selectRaw('COUNT(*) as total_cnt, COUNT(actual_qty) as counted_cnt, SUM(CASE WHEN ABS(COALESCE(difference_qty, 0)) > 0.0001 THEN 1 ELSE 0 END) as variance_cnt')
                    ->first();

                $updates = [
                    'total_items_count' => (int) ($agg->total_cnt ?? 0),
                    'counted_items_count' => (int) ($agg->counted_cnt ?? 0),
                    'variance_items_count' => (int) ($agg->variance_cnt ?? 0),
                ];

                if ($op->status === 'approved') {
                    $updates['approved_at'] = $op->updated_at;
                }

                DB::table('stock_opnames')->where('id', $op->id)->update($updates);
            }
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function addIndexSafely(string $table, array $columns, string $indexName, bool $unique = false): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $cols = implode(', ', array_map(static fn (string $c): string => '"'.$c.'"', $columns));
            $prefix = $unique ? 'CREATE UNIQUE INDEX IF NOT EXISTS' : 'CREATE INDEX IF NOT EXISTS';
            DB::statement("{$prefix} \"{$indexName}\" ON \"{$table}\" ({$cols})");

            return;
        }

        if (! Schema::hasIndex($table, $indexName)) {
            Schema::table($table, function (Blueprint $bp) use ($columns, $indexName, $unique): void {
                if ($unique) {
                    $bp->unique($columns, $indexName);
                } else {
                    $bp->index($columns, $indexName);
                }
            });
        }
    }

    private function dropIndexSafely(string $table, string $indexName): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("DROP INDEX IF EXISTS \"{$indexName}\"");

            return;
        }

        if (Schema::hasIndex($table, $indexName)) {
            Schema::table($table, function (Blueprint $bp) use ($indexName): void {
                $bp->dropIndex($indexName);
            });
        }
    }
};
