<?php

declare(strict_types=1);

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
        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignUuid('outlet_device_id')
                ->nullable()
                ->after('shift_id')
                ->constrained('outlet_devices')
                ->nullOnDelete();

            $table->index(['outlet_id', 'outlet_device_id', 'transaction_date'], 'idx_transactions_outlet_device_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex('idx_transactions_outlet_device_date');
            $table->dropForeign(['outlet_device_id']);
            $table->dropColumn(['outlet_device_id']);
        });
    }
};
