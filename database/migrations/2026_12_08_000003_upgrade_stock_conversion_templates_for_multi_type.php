<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_conversion_templates', function (Blueprint $table) {
            $table->string('template_type', 20)->default('one_to_one')->after('name');
            $table->string('allocation_method', 30)->nullable()->after('template_type');
            $table->uuid('source_inventory_item_id')->nullable()->change();
            $table->uuid('target_inventory_item_id')->nullable()->change();
            $table->decimal('source_qty', 15, 4)->nullable()->default(1)->change();
            $table->decimal('target_qty', 15, 4)->nullable()->change();

            $table->index(['business_id', 'template_type', 'is_active'], 'sct_biz_type_active_idx');
        });

        Schema::create('stock_conversion_template_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('stock_conversion_template_id')
                ->constrained('stock_conversion_templates')
                ->cascadeOnDelete();
            $table->string('role', 20); // source | target
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignUuid('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('qty', 15, 4);
            $table->decimal('conversion_factor', 15, 4)->nullable();

            $table->index(['stock_conversion_template_id', 'role', 'sort_order'], 'sctl_tpl_role_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_conversion_template_lines');

        DB::table('stock_conversion_templates')
            ->whereNull('source_inventory_item_id')
            ->orWhereNull('target_inventory_item_id')
            ->orWhereNull('source_qty')
            ->orWhereNull('target_qty')
            ->delete();

        Schema::table('stock_conversion_templates', function (Blueprint $table) {
            $table->dropIndex('sct_biz_type_active_idx');
            $table->dropColumn(['template_type', 'allocation_method']);
            $table->uuid('source_inventory_item_id')->nullable(false)->change();
            $table->uuid('target_inventory_item_id')->nullable(false)->change();
            $table->decimal('source_qty', 15, 4)->default(1)->nullable(false)->change();
            $table->decimal('target_qty', 15, 4)->nullable(false)->change();
        });
    }
};
