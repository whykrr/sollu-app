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
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->boolean('requires_approval')->default(false)->after('transfer_mode');
            $table->timestamp('rejected_at')->nullable()->after('received_at');
            $table->foreignUuid('rejected_by')->nullable()->after('rejected_at')->constrained('users')->nullOnDelete();
            $table->text('rejection_reason')->nullable()->after('rejected_by');

            $table->index(['business_id', 'created_at'], 'idx_st_business_created');
            $table->index(['business_id', 'status', 'created_at'], 'idx_st_business_status_created');
            $table->index(['business_id', 'from_outlet_id', 'created_at'], 'idx_st_business_from_outlet');
            $table->index(['business_id', 'to_outlet_id', 'created_at'], 'idx_st_business_to_outlet');
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->index('stock_transfer_id', 'idx_sti_transfer_id');
            $table->index('inventory_item_id', 'idx_sti_inventory_item_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropIndex('idx_sti_transfer_id');
            $table->dropIndex('idx_sti_inventory_item_id');
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropIndex('idx_st_business_created');
            $table->dropIndex('idx_st_business_status_created');
            $table->dropIndex('idx_st_business_from_outlet');
            $table->dropIndex('idx_st_business_to_outlet');

            $table->dropForeign(['rejected_by']);
            $table->dropColumn([
                'requires_approval',
                'rejected_at',
                'rejected_by',
                'rejection_reason',
            ]);
        });
    }
};
