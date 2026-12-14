<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_opnames', function (Blueprint $table): void {
            if (! Schema::hasColumn('stock_opnames', 'is_blind_count')) {
                $table->boolean('is_blind_count')->default(false)->after('status');
            }

            if (! Schema::hasColumn('stock_opnames', 'snapshot_at')) {
                $table->timestamp('snapshot_at')->nullable()->after('is_blind_count');
            }

            if (! Schema::hasColumn('stock_opnames', 'auto_froze_outlet')) {
                $table->boolean('auto_froze_outlet')->default(false)->after('snapshot_at');
            }

            if (! Schema::hasColumn('stock_opnames', 'voided_at')) {
                $table->timestamp('voided_at')->nullable()->after('approved_by');
            }

            if (! Schema::hasColumn('stock_opnames', 'voided_by')) {
                $table->uuid('voided_by')->nullable()->after('voided_at');
                $table->foreign('voided_by')->references('id')->on('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('stock_opnames', 'void_reason')) {
                $table->text('void_reason')->nullable()->after('voided_by');
            }
        });

        Schema::table('stock_opname_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('stock_opname_items', 'live_system_qty_at_approval')) {
                $table->decimal('live_system_qty_at_approval', 18, 4)->nullable()->after('difference_qty');
            }

            if (! Schema::hasColumn('stock_opname_items', 'concurrent_movement_delta')) {
                $table->decimal('concurrent_movement_delta', 18, 4)->default(0)->after('live_system_qty_at_approval');
            }

            if (! Schema::hasColumn('stock_opname_items', 'unit_cost_applied')) {
                $table->decimal('unit_cost_applied', 18, 4)->nullable()->after('concurrent_movement_delta');
            }
        });
    }

    public function down(): void
    {
        Schema::table('stock_opname_items', function (Blueprint $table): void {
            $cols = array_values(array_filter([
                Schema::hasColumn('stock_opname_items', 'live_system_qty_at_approval') ? 'live_system_qty_at_approval' : null,
                Schema::hasColumn('stock_opname_items', 'concurrent_movement_delta') ? 'concurrent_movement_delta' : null,
                Schema::hasColumn('stock_opname_items', 'unit_cost_applied') ? 'unit_cost_applied' : null,
            ]));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('stock_opnames', function (Blueprint $table): void {
            if (Schema::hasColumn('stock_opnames', 'voided_by')) {
                $table->dropForeign(['voided_by']);
                $table->dropColumn('voided_by');
            }

            $cols = array_values(array_filter([
                Schema::hasColumn('stock_opnames', 'void_reason') ? 'void_reason' : null,
                Schema::hasColumn('stock_opnames', 'voided_at') ? 'voided_at' : null,
                Schema::hasColumn('stock_opnames', 'auto_froze_outlet') ? 'auto_froze_outlet' : null,
                Schema::hasColumn('stock_opnames', 'snapshot_at') ? 'snapshot_at' : null,
                Schema::hasColumn('stock_opnames', 'is_blind_count') ? 'is_blind_count' : null,
            ]));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
