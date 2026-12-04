<?php

use App\Enums\AdjustmentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            if (! Schema::hasColumn('stock_adjustments', 'requires_approval')) {
                $table->boolean('requires_approval')->default(false)->after('status');
            }
        });

        DB::transaction(function () {
            DB::table('stock_adjustments')
                ->where(function ($query) {
                    $query->where('status', AdjustmentStatus::Rejected->value)
                        ->orWhere(function ($sub) {
                            $sub->whereNotNull('approved_by')
                                ->whereColumn('approved_by', '!=', 'created_by');
                        });
                })
                ->update(['requires_approval' => true]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            if (Schema::hasColumn('stock_adjustments', 'requires_approval')) {
                $table->dropColumn('requires_approval');
            }
        });
    }
};
