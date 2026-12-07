<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_conversion_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_conversion_id')->constrained('stock_conversions')->cascadeOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('stock_conversion_templates')->nullOnDelete();
            $table->foreignUuid('source_inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignUuid('target_inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('source_qty', 15, 4);
            $table->decimal('target_qty', 15, 4);
            $table->decimal('qty_received', 15, 4)->default(0);
            $table->decimal('qty_difference', 15, 4)->default(0);
            $table->string('difference_reason')->nullable();
            $table->decimal('source_unit_cost', 15, 4)->nullable();
            $table->decimal('total_source_cost', 15, 4)->nullable();
            $table->decimal('target_unit_cost', 15, 4)->nullable();
            $table->decimal('source_stock_before', 15, 4)->nullable();
            $table->decimal('source_stock_after', 15, 4)->nullable();
            $table->decimal('target_stock_before', 15, 4)->nullable();
            $table->decimal('target_stock_after', 15, 4)->nullable();
            $table->text('notes')->nullable();

            $table->index(['stock_conversion_id'], 'sci_conversion_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_conversion_items');
    }
};
