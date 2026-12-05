<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_orders', 'requires_approval')) {
                $table->boolean('requires_approval')->default(false)->after('status');
            }
            if (! Schema::hasColumn('purchase_orders', 'is_direct_purchase')) {
                $table->boolean('is_direct_purchase')->default(false)->after('requires_approval');
            }
            if (! Schema::hasColumn('purchase_orders', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            }
            if (! Schema::hasColumn('purchase_orders', 'rejected_by')) {
                $table->foreignUuid('rejected_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('purchase_orders', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            }
            if (! Schema::hasColumn('purchase_orders', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('rejected_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_orders', 'rejected_by')) {
                $table->dropConstrainedForeignId('rejected_by');
            }

            $columns = array_values(array_filter([
                Schema::hasColumn('purchase_orders', 'requires_approval') ? 'requires_approval' : null,
                Schema::hasColumn('purchase_orders', 'is_direct_purchase') ? 'is_direct_purchase' : null,
                Schema::hasColumn('purchase_orders', 'approved_at') ? 'approved_at' : null,
                Schema::hasColumn('purchase_orders', 'rejected_at') ? 'rejected_at' : null,
                Schema::hasColumn('purchase_orders', 'rejection_reason') ? 'rejection_reason' : null,
            ]));

            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
