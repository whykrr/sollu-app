<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transaction_invoices', 'payment_term_code')) {
            Schema::table('transaction_invoices', function (Blueprint $table): void {
                $table->string('payment_term_code', 30)->nullable()->default('custom');
            });
        }

        $addedPaymentDate = false;
        $needsPaymentDate = ! Schema::hasColumn('transaction_payments', 'payment_date');
        $needsPaymentNotes = ! Schema::hasColumn('transaction_payments', 'notes');
        $needsPaymentCreatedBy = ! Schema::hasColumn('transaction_payments', 'created_by');

        if ($needsPaymentDate || $needsPaymentNotes || $needsPaymentCreatedBy) {
            Schema::table('transaction_payments', function (Blueprint $table) use (
                $needsPaymentDate,
                $needsPaymentNotes,
                $needsPaymentCreatedBy,
                &$addedPaymentDate
            ): void {
                if ($needsPaymentDate) {
                    $table->timestamp('payment_date')->nullable();
                    $addedPaymentDate = true;
                }

                if ($needsPaymentNotes) {
                    $table->text('notes')->nullable();
                }

                if ($needsPaymentCreatedBy) {
                    $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
                }
            });
        }

        if ($addedPaymentDate) {
            DB::transaction(function (): void {
                DB::table('transaction_payments')
                    ->whereNull('payment_date')
                    ->update([
                        'payment_date' => DB::raw('COALESCE(created_at, transaction_date)'),
                    ]);
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * WARNING: Only roll back on environments where these columns were absent prior to
     * running this migration (e.g. SQLite tests or unmigrated legacy schemas).
     */
    public function down(): void
    {
        Schema::table('transaction_payments', function (Blueprint $table): void {
            if (Schema::hasColumn('transaction_payments', 'created_by')) {
                $table->dropForeign(['created_by']);
            }

            $columns = array_values(array_filter(
                ['payment_date', 'notes', 'created_by'],
                static fn (string $column): bool => Schema::hasColumn('transaction_payments', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Schema::table('transaction_invoices', function (Blueprint $table): void {
            if (Schema::hasColumn('transaction_invoices', 'payment_term_code')) {
                $table->dropColumn(['payment_term_code']);
            }
        });
    }
};
