<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_conversions', function (Blueprint $table) {
            $table->string('conversion_type', 20)->default('one_to_one')->after('conversion_number');
            $table->string('allocation_method', 30)->nullable()->after('conversion_mode');
            $table->foreignUuid('template_id')
                ->nullable()
                ->after('allocation_method')
                ->constrained('stock_conversion_templates')
                ->nullOnDelete();
            $table->decimal('yield_percentage', 8, 2)->nullable()->after('requires_approval');

            $table->index(['business_id', 'conversion_type'], 'sc_biz_type_idx');
        });
    }

    public function down(): void
    {
        Schema::table('stock_conversions', function (Blueprint $table) {
            $table->dropForeign(['template_id']);
            $table->dropIndex('sc_biz_type_idx');
            $table->dropColumn(['conversion_type', 'allocation_method', 'template_id', 'yield_percentage']);
        });
    }
};
