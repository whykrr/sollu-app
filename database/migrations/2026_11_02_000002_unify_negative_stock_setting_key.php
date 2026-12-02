<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Temukan seluruh outlet yang memiliki setting allow_negative_stock atau allow_negative_stock_b2b
        $records = DB::table('outlet_settings')
            ->whereIn('key', ['allow_negative_stock', 'allow_negative_stock_b2b'])
            ->get();

        $grouped = $records->groupBy('outlet_id');

        foreach ($grouped as $outletId => $settings) {
            $allowNegative = $settings->firstWhere('key', 'allow_negative_stock');
            $allowNegativeB2b = $settings->firstWhere('key', 'allow_negative_stock_b2b');

            // Nilai bernilai true jika salah satu bernilai true
            $val1 = $allowNegative ? filter_var(json_decode((string) $allowNegative->value, true) ?? $allowNegative->value, FILTER_VALIDATE_BOOLEAN) : false;
            $val2 = $allowNegativeB2b ? filter_var(json_decode((string) $allowNegativeB2b->value, true) ?? $allowNegativeB2b->value, FILTER_VALIDATE_BOOLEAN) : false;
            $unifiedValue = $val1 || $val2;

            if ($allowNegative) {
                // Update baris primary menjadi allow_sell_negative_stock
                DB::table('outlet_settings')
                    ->where('id', $allowNegative->id)
                    ->update([
                        'key' => 'allow_sell_negative_stock',
                        'value' => json_encode($unifiedValue),
                        'updated_at' => now(),
                    ]);

                // Hapus duplikat allow_negative_stock_b2b jika ada
                if ($allowNegativeB2b) {
                    DB::table('outlet_settings')->where('id', $allowNegativeB2b->id)->delete();
                }
            } elseif ($allowNegativeB2b) {
                DB::table('outlet_settings')
                    ->where('id', $allowNegativeB2b->id)
                    ->update([
                        'key' => 'allow_sell_negative_stock',
                        'value' => json_encode($unifiedValue),
                        'updated_at' => now(),
                    ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $records = DB::table('outlet_settings')
            ->where('key', 'allow_sell_negative_stock')
            ->get();

        foreach ($records as $setting) {
            // Kembalikan key menjadi allow_negative_stock
            DB::table('outlet_settings')
                ->where('id', $setting->id)
                ->update([
                    'key' => 'allow_negative_stock',
                    'updated_at' => now(),
                ]);

            // Buat kembali entri allow_negative_stock_b2b dengan default false jika belum ada
            $exists = DB::table('outlet_settings')
                ->where('outlet_id', $setting->outlet_id)
                ->where('key', 'allow_negative_stock_b2b')
                ->exists();

            if (! $exists) {
                DB::table('outlet_settings')->insert([
                    'id' => (string) Str::uuid(),
                    'outlet_id' => $setting->outlet_id,
                    'category' => $setting->category,
                    'key' => 'allow_negative_stock_b2b',
                    'value' => json_encode(false),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
