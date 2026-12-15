<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landed_costs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('landed_cost_number', 50);
            $table->timestamp('effective_date');
            $table->string('allocation_method', 24)->default('by_value');
            $table->string('status', 32)->default('draft');
            $table->boolean('requires_approval')->default(false);
            $table->string('vendor_name')->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->decimal('total_charge_amount', 18, 4)->default(0);
            $table->decimal('total_capitalized_amount', 18, 4)->default(0);
            $table->decimal('total_expensed_variance_amount', 18, 4)->default(0);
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

            $table->unique(['business_id', 'landed_cost_number'], 'uq_landed_cost_biz_num');
            $table->index(['business_id', 'outlet_id', 'status', 'effective_date'], 'idx_landed_costs_list');
        });

        Schema::create('landed_cost_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->foreignUuid('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();

            $table->unique(['landed_cost_id', 'goods_receipt_id'], 'uq_lc_receipt');
            $table->index(['goods_receipt_id'], 'idx_lc_receipt_gr');
        });

        Schema::create('landed_cost_charges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->string('charge_type', 32)->default('shipping');
            $table->string('description');
            $table->decimal('amount', 18, 4)->default(0);

            $table->index(['landed_cost_id'], 'idx_lc_charges_parent');
        });

        Schema::create('landed_cost_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->foreignUuid('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
            $table->foreignUuid('goods_receipt_item_id')->constrained('goods_receipt_items')->restrictOnDelete();
            $table->foreignUuid('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->decimal('received_inventory_qty', 18, 4)->default(0);
            $table->decimal('original_item_total_cost', 18, 4)->default(0);
            $table->decimal('allocated_amount', 18, 4)->default(0);
            $table->decimal('unit_landed_cost', 18, 4)->default(0);
            $table->decimal('qty_on_hand_snapshot', 18, 4)->default(0);
            $table->decimal('qty_capitalized', 18, 4)->default(0);
            $table->decimal('qty_expensed', 18, 4)->default(0);
            $table->decimal('capitalized_amount', 18, 4)->default(0);
            $table->decimal('expensed_variance_amount', 18, 4)->default(0);
            $table->decimal('old_average_cost', 18, 4)->default(0);
            $table->decimal('new_average_cost', 18, 4)->default(0);

            $table->index(['landed_cost_id', 'inventory_item_id'], 'idx_lc_alloc_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landed_cost_allocations');
        Schema::dropIfExists('landed_cost_charges');
        Schema::dropIfExists('landed_cost_receipts');
        Schema::dropIfExists('landed_costs');
    }
};
