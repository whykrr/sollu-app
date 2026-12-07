<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_conversions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('from_outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->foreignUuid('to_outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('conversion_number');
            $table->string('conversion_mode', 20)->default('direct');
            $table->string('status', 30)->default('draft');
            $table->boolean('requires_approval')->default(false);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'conversion_number'], 'sc_biz_number_unique');
            $table->index(['business_id', 'created_at'], 'sc_biz_created_idx');
            $table->index(['business_id', 'status'], 'sc_biz_status_idx');
            $table->index(['business_id', 'from_outlet_id'], 'sc_biz_from_outlet_idx');
            $table->index(['business_id', 'to_outlet_id'], 'sc_biz_to_outlet_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_conversions');
    }
};
