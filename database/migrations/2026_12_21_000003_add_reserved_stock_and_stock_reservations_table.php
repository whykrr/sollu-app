<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inventory_balances', 'reserved_stock')) {
            Schema::table('inventory_balances', function (Blueprint $table): void {
                $table->decimal('reserved_stock', 15, 4)->default(0)->after('current_stock');
            });
        }

        if (! Schema::hasTable('stock_reservations')) {
            Schema::create('stock_reservations', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('business_id')->index();
                $table->uuid('outlet_id');
                $table->uuid('inventory_item_id');
                $table->string('reservable_type', 64);
                $table->uuid('reservable_id');
                $table->decimal('qty', 15, 4);
                $table->timestamps();

                $table->index(['outlet_id', 'inventory_item_id'], 'stock_res_outlet_item_idx');
                $table->unique(
                    ['reservable_type', 'reservable_id', 'outlet_id', 'inventory_item_id'],
                    'stock_res_reservable_outlet_item_uniq'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');

        if (Schema::hasColumn('inventory_balances', 'reserved_stock')) {
            Schema::table('inventory_balances', function (Blueprint $table): void {
                $table->dropColumn('reserved_stock');
            });
        }
    }
};
