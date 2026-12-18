<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private array $tables = [
        'stock_adjustments',
        'stock_conversions',
        'stock_opnames',
    ];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (! Schema::hasColumn($tableName, 'rejected_by')) {
                    $table->uuid('rejected_by')->nullable();
                    $table->foreign('rejected_by')->references('id')->on('users')->nullOnDelete();
                }

                if (! Schema::hasColumn($tableName, 'rejected_at')) {
                    $table->timestamp('rejected_at')->nullable();
                }

                if (! Schema::hasColumn($tableName, 'rejection_reason')) {
                    $table->text('rejection_reason')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (Schema::hasColumn($tableName, 'rejected_by')) {
                    $table->dropForeign(['rejected_by']);
                    $table->dropColumn('rejected_by');
                }

                $cols = array_values(array_filter([
                    Schema::hasColumn($tableName, 'rejection_reason') ? 'rejection_reason' : null,
                    Schema::hasColumn($tableName, 'rejected_at') ? 'rejected_at' : null,
                ]));

                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
