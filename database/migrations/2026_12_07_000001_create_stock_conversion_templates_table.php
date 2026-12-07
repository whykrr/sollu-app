<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_conversion_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->foreignUuid('source_inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignUuid('target_inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('source_qty', 15, 4)->default(1);
            $table->decimal('target_qty', 15, 4);
            $table->boolean('is_bidirectional')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['business_id', 'source_inventory_item_id', 'target_inventory_item_id'],
                'sct_biz_source_target_unique'
            );
            $table->index(['business_id', 'is_active'], 'sct_biz_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_conversion_templates');
    }
};
