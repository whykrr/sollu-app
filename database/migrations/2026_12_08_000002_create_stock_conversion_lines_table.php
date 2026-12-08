<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_conversion_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_conversion_id')->constrained('stock_conversions')->cascadeOnDelete();
            $table->string('role', 20); // source | target
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignUuid('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('qty', 15, 4);
            $table->decimal('conversion_factor', 15, 4)->nullable();
            $table->decimal('reference_price', 15, 4)->nullable();
            $table->decimal('cost_allocation_ratio', 8, 6)->nullable();
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->decimal('total_cost', 15, 4)->nullable();
            $table->decimal('stock_before', 15, 4)->nullable();
            $table->decimal('stock_after', 15, 4)->nullable();
            $table->decimal('qty_received', 15, 4)->default(0);
            $table->decimal('qty_difference', 15, 4)->default(0);
            $table->string('difference_reason')->nullable();
            $table->text('notes')->nullable();

            $table->index(['stock_conversion_id', 'role', 'sort_order'], 'scl_conversion_role_idx');
            $table->index(['inventory_item_id'], 'scl_item_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_conversion_lines');
    }
};
