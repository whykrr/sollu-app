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
        Schema::table('shifts', function (Blueprint $table) {
            $table->foreignUuid('outlet_device_id')
                ->nullable()
                ->after('user_id')
                ->constrained('outlet_devices')
                ->nullOnDelete();

            $table->foreignUuid('closed_by')
                ->nullable()
                ->after('closed_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->index(['outlet_id', 'outlet_device_id', 'status'], 'idx_shifts_outlet_device_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropIndex('idx_shifts_outlet_device_status');
            $table->dropForeign(['outlet_device_id']);
            $table->dropForeign(['closed_by']);
            $table->dropColumn(['outlet_device_id', 'closed_by']);
        });
    }
};
