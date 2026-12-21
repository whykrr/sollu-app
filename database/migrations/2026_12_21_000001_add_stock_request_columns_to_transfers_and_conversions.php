<?php

use App\Enums\StockInitiationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->string('initiation_type', 16)
                ->default(StockInitiationType::PUSH->value)
                ->after('transfer_mode');

            $table->index(
                ['business_id', 'from_outlet_id', 'initiation_type', 'status'],
                'idx_st_biz_from_init_status'
            );
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->decimal('qty_requested', 15, 4)->nullable()->after('qty');
            $table->text('fulfillment_note')->nullable()->after('difference_reason');
        });

        Schema::table('stock_conversions', function (Blueprint $table) {
            $table->string('initiation_type', 16)
                ->default(StockInitiationType::PUSH->value)
                ->after('conversion_mode');

            $table->index(
                ['business_id', 'from_outlet_id', 'initiation_type', 'status'],
                'idx_sc_biz_from_init_status'
            );
        });

        Schema::table('stock_conversion_items', function (Blueprint $table) {
            $table->decimal('requested_source_qty', 15, 4)->nullable()->after('source_qty');
            $table->decimal('requested_target_qty', 15, 4)->nullable()->after('target_qty');
            $table->text('fulfillment_note')->nullable()->after('difference_reason');
        });

        Schema::table('stock_conversion_lines', function (Blueprint $table) {
            $table->decimal('qty_requested', 15, 4)->nullable()->after('qty');
            $table->text('fulfillment_note')->nullable()->after('difference_reason');
        });
    }

    public function down(): void
    {
        Schema::table('stock_conversion_lines', function (Blueprint $table) {
            $table->dropColumn(['qty_requested', 'fulfillment_note']);
        });

        Schema::table('stock_conversion_items', function (Blueprint $table) {
            $table->dropColumn(['requested_source_qty', 'requested_target_qty', 'fulfillment_note']);
        });

        Schema::table('stock_conversions', function (Blueprint $table) {
            $table->dropIndex('idx_sc_biz_from_init_status');
            $table->dropColumn('initiation_type');
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['qty_requested', 'fulfillment_note']);
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropIndex('idx_st_biz_from_init_status');
            $table->dropColumn('initiation_type');
        });
    }
};
