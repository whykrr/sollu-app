<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('transaction_invoices', 'customer_po_number')) {
                $table->string('customer_po_number', 100)->nullable()->after('payment_term_code');
            }
            if (! Schema::hasColumn('transaction_invoices', 'billing_address')) {
                $table->text('billing_address')->nullable()->after('customer_po_number');
            }
            if (! Schema::hasColumn('transaction_invoices', 'shipping_address')) {
                $table->text('shipping_address')->nullable()->after('billing_address');
            }
            if (! Schema::hasColumn('transaction_invoices', 'tax_mode')) {
                $table->string('tax_mode', 20)->default('exclusive')->after('shipping_address');
            }
            if (! Schema::hasColumn('transaction_invoices', 'tax_rate')) {
                $table->decimal('tax_rate', 6, 2)->default(0)->after('tax_mode');
            }
            if (! Schema::hasColumn('transaction_invoices', 'other_fee')) {
                $table->decimal('other_fee', 15, 4)->default(0)->after('tax_rate');
            }
            if (! Schema::hasColumn('transaction_invoices', 'terms_and_conditions')) {
                $table->text('terms_and_conditions')->nullable()->after('other_fee');
            }
            if (! Schema::hasColumn('transaction_invoices', 'bank_info_snapshot')) {
                $table->text('bank_info_snapshot')->nullable()->after('terms_and_conditions');
            }
            if (! Schema::hasColumn('transaction_invoices', 'notes')) {
                $table->text('notes')->nullable()->after('bank_info_snapshot');
            }
            if (! Schema::hasColumn('transaction_invoices', 'requires_approval')) {
                $table->boolean('requires_approval')->default(false)->after('status');
            }
            if (! Schema::hasColumn('transaction_invoices', 'issued_by')) {
                $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('transaction_invoices', 'issued_at')) {
                $table->timestamp('issued_at')->nullable();
            }
            if (! Schema::hasColumn('transaction_invoices', 'approved_by')) {
                $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('transaction_invoices', 'approved_at')) {
                $table->timestamp('approved_at')->nullable();
            }
            if (! Schema::hasColumn('transaction_invoices', 'rejected_by')) {
                $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('transaction_invoices', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable();
            }
            if (! Schema::hasColumn('transaction_invoices', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable();
            }
            if (! Schema::hasColumn('transaction_invoices', 'voided_by')) {
                $table->foreignUuid('voided_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('transaction_invoices', 'voided_at')) {
                $table->timestamp('voided_at')->nullable();
            }
            if (! Schema::hasColumn('transaction_invoices', 'void_reason')) {
                $table->text('void_reason')->nullable();
            }

            $table->index(['due_date', 'status'], 'idx_tx_invoices_due_status');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_invoices', function (Blueprint $table) {
            $table->dropIndex('idx_tx_invoices_due_status');

            $fkColumns = ['issued_by', 'approved_by', 'rejected_by', 'voided_by'];
            foreach ($fkColumns as $col) {
                if (Schema::hasColumn('transaction_invoices', $col)) {
                    $table->dropForeign([$col]);
                }
            }

            $columns = [
                'customer_po_number',
                'billing_address',
                'shipping_address',
                'tax_mode',
                'tax_rate',
                'other_fee',
                'terms_and_conditions',
                'bank_info_snapshot',
                'notes',
                'requires_approval',
                'issued_by',
                'issued_at',
                'approved_by',
                'approved_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'voided_by',
                'voided_at',
                'void_reason',
            ];

            $existing = array_values(array_filter($columns, fn (string $c) => Schema::hasColumn('transaction_invoices', $c)));
            if (! empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
