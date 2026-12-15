<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_returns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->uuid('transaction_id');
            $table->timestamp('transaction_date'); // Partition key copy for PostgreSQL pruning
            $table->uuid('customer_id')->nullable();
            $table->string('return_number', 50);
            $table->timestamp('return_date');
            $table->string('channel', 32)->default('pos');
            $table->string('status', 32)->default('draft');
            $table->boolean('requires_approval')->default(false);
            $table->string('refund_method', 32)->default('credit_note');
            $table->uuid('payment_method_id')->nullable();
            $table->boolean('post_to_cash_flow')->default(false);
            $table->uuid('cash_transaction_id')->nullable();
            $table->decimal('subtotal_returned', 18, 4)->default(0);
            $table->decimal('discount_returned', 18, 4)->default(0);
            $table->decimal('tax_returned', 18, 4)->default(0);
            $table->decimal('total_refund_amount', 18, 4)->default(0);
            $table->decimal('ar_credit_applied', 18, 4)->default(0);
            $table->decimal('cash_refund_amount', 18, 4)->default(0);
            $table->decimal('total_cogs_reversed', 18, 4)->default(0);
            $table->decimal('total_scrap_loss', 18, 4)->default(0);
            $table->text('reason');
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

            $table->unique(['business_id', 'return_number'], 'uq_sales_ret_biz_num');
            $table->index(['business_id', 'status', 'return_date', 'outlet_id'], 'idx_sales_ret_pnl');
            $table->index(['business_id', 'transaction_id', 'status'], 'idx_sales_ret_tx');
            $table->index(['business_id', 'outlet_id', 'status', 'created_at'], 'idx_sales_ret_list');
        });

        Schema::create('sales_return_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->uuid('transaction_item_id');
            $table->uuid('product_id')->nullable();
            $table->uuid('product_item_id')->nullable();
            $table->uuid('inventory_item_id')->nullable();
            $table->string('product_name');
            $table->decimal('qty_sold_snapshot', 18, 4)->default(0);
            $table->decimal('qty_returned', 18, 4)->default(0);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal_refund', 18, 4)->default(0);
            $table->decimal('unit_cogs_snapshot', 18, 4)->default(0);
            $table->decimal('cogs_reversed', 18, 4)->default(0);
            $table->string('disposition', 24)->default('restock');
            $table->decimal('scrap_loss_amount', 18, 4)->default(0);
            $table->text('notes')->nullable();

            $table->index(['transaction_item_id'], 'idx_sales_ret_items_tx_item');
            $table->index(['sales_return_id'], 'idx_sales_ret_items_parent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
    }
};
