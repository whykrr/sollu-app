<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->uuid('previous_shift_id')->nullable()->index()->after('user_id');
            $table->decimal('expected_opening_cash', 15, 4)->nullable()->after('opening_cash');
            $table->decimal('opening_discrepancy', 15, 4)->default(0)->after('expected_opening_cash');
            $table->decimal('retained_cash', 15, 4)->default(0)->after('closing_cash');
            $table->decimal('deposited_cash', 15, 4)->default(0)->after('retained_cash');
            $table->text('opening_note')->nullable()->after('status');
            $table->text('closing_note')->nullable()->after('opening_note');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropIndex(['previous_shift_id']);
            $table->dropColumn([
                'previous_shift_id',
                'expected_opening_cash',
                'opening_discrepancy',
                'retained_cash',
                'deposited_cash',
                'opening_note',
                'closing_note',
            ]);
        });
    }
};
