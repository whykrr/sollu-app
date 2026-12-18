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
        Schema::table('shift_cash_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('shift_cash_logs', 'user_id')) {
                $table->uuid('user_id')->nullable()->after('shift_id');
                $table->index('user_id', 'idx_shift_cash_logs_user_id');
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            }
        });

        Schema::table('shifts', function (Blueprint $table): void {
            if (! Schema::hasColumn('shifts', 'is_force_closed')) {
                $table->boolean('is_force_closed')->default(false)->after('closed_by');
            }

            if (! Schema::hasColumn('shifts', 'force_closed_reason')) {
                $table->text('force_closed_reason')->nullable()->after('is_force_closed');
            }
        });

        // Backfill historical cash logs from the shift opener without altering existing populated actors.
        if (Schema::hasTable('shift_cash_logs') && Schema::hasTable('shifts') && Schema::hasColumn('shift_cash_logs', 'user_id')) {
            DB::statement('
                UPDATE shift_cash_logs
                SET user_id = (SELECT shifts.user_id FROM shifts WHERE shifts.id = shift_cash_logs.shift_id)
                WHERE user_id IS NULL
            ');
        }
    }

    public function down(): void
    {
        Schema::table('shift_cash_logs', function (Blueprint $table): void {
            if (Schema::hasColumn('shift_cash_logs', 'user_id')) {
                $table->dropForeign(['user_id']);
                $table->dropIndex('idx_shift_cash_logs_user_id');
                $table->dropColumn('user_id');
            }
        });

        Schema::table('shifts', function (Blueprint $table): void {
            $cols = array_values(array_filter([
                Schema::hasColumn('shifts', 'force_closed_reason') ? 'force_closed_reason' : null,
                Schema::hasColumn('shifts', 'is_force_closed') ? 'is_force_closed' : null,
            ]));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
