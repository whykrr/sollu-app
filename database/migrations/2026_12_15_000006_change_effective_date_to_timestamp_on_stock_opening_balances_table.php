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
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE stock_opening_balances ALTER COLUMN effective_date TYPE timestamp(0) without time zone USING effective_date::timestamp');

            return;
        }

        Schema::table('stock_opening_balances', function (Blueprint $table): void {
            $table->timestamp('effective_date')->change();
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE stock_opening_balances ALTER COLUMN effective_date TYPE date USING effective_date::date');

            return;
        }

        Schema::table('stock_opening_balances', function (Blueprint $table): void {
            $table->date('effective_date')->change();
        });
    }
};
