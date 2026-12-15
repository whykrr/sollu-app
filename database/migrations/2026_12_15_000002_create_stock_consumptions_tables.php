<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_consumptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('consumption_number', 50);
            $table->timestamp('consumption_date');
            $table->string('category', 32)->default('operational');
            $table->string('recipient_name')->nullable();
            $table->string('department_name')->nullable();
            $table->string('status', 32)->default('draft');
            $table->boolean('requires_approval')->default(false);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->uuid('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'consumption_number'], 'uq_stock_cons_biz_num');
            $table->index(['business_id', 'outlet_id', 'status', 'consumption_date'], 'idx_stock_cons_list');
        });

        Schema::create('stock_consumption_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_consumption_id')->constrained('stock_consumptions')->cascadeOnDelete();
            $table->foreignUuid('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->decimal('qty', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('stock_before', 18, 4)->nullable();
            $table->decimal('stock_after', 18, 4)->nullable();
            $table->text('notes')->nullable();

            $table->index(['stock_consumption_id', 'inventory_item_id'], 'idx_stock_cons_items_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_consumption_items');
        Schema::dropIfExists('stock_consumptions');
    }
};
