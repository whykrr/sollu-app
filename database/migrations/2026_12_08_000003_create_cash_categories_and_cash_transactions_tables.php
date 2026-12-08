<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('type', 20); // cash_in | cash_out
            $table->string('name', 120);
            $table->string('code', 40)->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['business_id', 'type', 'is_active'], 'idx_cash_cat_biz_type_active');
        });

        Schema::create('cash_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->foreignUuid('cash_category_id')->constrained('cash_categories')->restrictOnDelete();
            $table->foreignUuid('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
            $table->foreignUuid('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->foreignUuid('shift_cash_log_id')->nullable()->unique()->constrained('shift_cash_logs')->nullOnDelete();

            $table->string('reference_number', 100);
            $table->string('type', 20); // cash_in | cash_out
            $table->string('source', 30)->default('manual'); // manual | shift_cash_log | shift_deposit
            $table->timestamp('transaction_date')->useCurrent();
            $table->decimal('amount', 15, 4);
            $table->string('counterparty_name', 150)->nullable();
            $table->text('description')->nullable();
            $table->string('attachment_path', 255)->nullable();

            $table->string('status', 30)->default('posted'); // draft | pending_approval | posted | rejected | void
            $table->boolean('requires_approval')->default(false);

            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();

            $table->timestamps();

            $table->unique(['business_id', 'reference_number'], 'uq_cash_tx_biz_ref');
            $table->index(['business_id', 'outlet_id', 'transaction_date'], 'idx_cash_tx_biz_out_date');
            $table->index(['business_id', 'type', 'status'], 'idx_cash_tx_biz_type_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transactions');
        Schema::dropIfExists('cash_categories');
    }
};
