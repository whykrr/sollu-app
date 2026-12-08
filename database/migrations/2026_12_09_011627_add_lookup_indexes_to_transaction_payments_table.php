<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('transaction_payments', function (Blueprint $table) {
            $table->index(['transaction_id', 'transaction_date'], 'idx_tx_payments_tx_date');
            $table->index(['payment_method_id'], 'idx_tx_payments_method');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transaction_payments', function (Blueprint $table) {
            $table->dropIndex('idx_tx_payments_method');
            $table->dropIndex('idx_tx_payments_tx_date');
        });
    }
};
