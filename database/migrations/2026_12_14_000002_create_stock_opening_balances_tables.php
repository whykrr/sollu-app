<?php

declare(strict_types=1);

use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_opening_balances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('document_number', 64);
            $table->string('mode', 32)->default(OpeningBalanceMode::Initial->value);
            $table->string('source', 32)->default('manual'); // manual, product_wizard, product_import, excel_import
            $table->date('effective_date');
            $table->string('status', 32)->default(OpeningBalanceStatus::Draft->value);
            $table->boolean('requires_approval')->default(false);
            $table->boolean('recalculate_retroactive_cogs')->default(false);
            $table->date('retroactive_from_date')->nullable();
            $table->date('retroactive_to_date')->nullable();
            $table->json('retroactive_summary')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'document_number'], 'uq_stock_ob_business_doc_no');
            $table->index(['business_id', 'outlet_id', 'status', 'created_at'], 'idx_stock_ob_list');
            $table->index(['business_id', 'mode', 'status'], 'idx_stock_ob_mode_status');
        });

        Schema::create('stock_opening_balance_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_opening_balance_id')->constrained('stock_opening_balances')->cascadeOnDelete();
            $table->foreignUuid('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->string('input_mode', 16)->default('target'); // target, delta, cost_only
            $table->decimal('system_qty_snapshot', 18, 4)->default(0);
            $table->decimal('target_qty', 18, 4)->nullable();
            $table->decimal('qty_delta', 18, 4)->default(0);
            $table->decimal('old_average_cost', 18, 4)->default(0);
            $table->decimal('new_average_cost', 18, 4)->nullable();
            $table->decimal('effective_unit_cost', 18, 4)->default(0);
            $table->decimal('value_delta', 18, 4)->default(0);
            $table->decimal('stock_before', 18, 4)->nullable();
            $table->decimal('stock_after', 18, 4)->nullable();
            $table->text('notes')->nullable();

            $table->index(['stock_opening_balance_id', 'inventory_item_id'], 'idx_stock_ob_items_doc_item');
        });

        Schema::create('cogs_recalculation_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->foreignUuid('stock_opening_balance_id')->constrained('stock_opening_balances')->cascadeOnDelete();
            $table->uuid('transaction_id');
            $table->uuid('transaction_item_id');
            $table->timestamp('transaction_date');
            $table->foreignUuid('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('old_unit_cogs', 18, 4)->default(0);
            $table->decimal('new_unit_cogs', 18, 4)->default(0);
            $table->decimal('old_cogs_amount', 18, 4)->default(0);
            $table->decimal('new_cogs_amount', 18, 4)->default(0);
            $table->foreignUuid('executed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['stock_opening_balance_id'], 'idx_cogs_recalc_ob_id');
            $table->index(['business_id', 'transaction_date'], 'idx_cogs_recalc_biz_tx_date');
            $table->index(['transaction_item_id', 'transaction_date'], 'idx_cogs_recalc_tx_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cogs_recalculation_logs');
        Schema::dropIfExists('stock_opening_balance_items');
        Schema::dropIfExists('stock_opening_balances');
    }
};
