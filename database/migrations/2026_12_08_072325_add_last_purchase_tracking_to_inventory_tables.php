<?php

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
        Schema::table('inventory_balances', function (Blueprint $table) {
            $table->decimal('last_purchase_cost', 15, 4)->nullable()->after('last_cost');
            $table->timestamp('last_purchased_at')->nullable()->after('last_purchase_cost');
        });

        Schema::table('supplier_inventory_items', function (Blueprint $table) {
            $table->uuid('last_purchase_uom_id')->nullable()->after('last_purchase_price');
            $table->decimal('last_conversion_factor', 15, 4)->nullable()->after('last_purchase_uom_id');
            $table->decimal('last_purchase_base_price', 15, 4)->nullable()->after('last_conversion_factor');
            $table->timestamp('last_purchased_at')->nullable()->after('last_purchase_base_price');

            $table->foreign('last_purchase_uom_id')->references('id')->on('uoms')->nullOnDelete();
        });

        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->index('inventory_item_id', 'gr_items_inv_item_idx');
        });

        $this->backfillLastPurchaseHistory();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->dropIndex('gr_items_inv_item_idx');
        });

        Schema::table('supplier_inventory_items', function (Blueprint $table) {
            $table->dropForeign(['last_purchase_uom_id']);
            $table->dropColumn([
                'last_purchase_uom_id',
                'last_conversion_factor',
                'last_purchase_base_price',
                'last_purchased_at',
            ]);
        });

        Schema::table('inventory_balances', function (Blueprint $table) {
            $table->dropColumn(['last_purchase_cost', 'last_purchased_at']);
        });
    }

    /**
     * Backfill pure purchase history from completed goods receipts in chronological order.
     */
    protected function backfillLastPurchaseHistory(): void
    {
        if (! Schema::hasTable('goods_receipt_items') || ! Schema::hasTable('goods_receipts')) {
            return;
        }

        DB::transaction(function () {
            $latestByOutletItem = [];
            $latestBySupplierItem = [];

            DB::table('goods_receipt_items as gri')
                ->join('goods_receipts as gr', 'gri.goods_receipt_id', '=', 'gr.id')
                ->leftJoin('purchase_orders as po', 'gr.purchase_order_id', '=', 'po.id')
                ->leftJoin('purchase_order_items as poi', 'gri.purchase_order_item_id', '=', 'poi.id')
                ->where('gr.status', 'completed')
                ->orderByDesc('gr.received_at')
                ->orderByDesc('gr.created_at')
                ->select([
                    'gr.business_id',
                    'gr.outlet_id',
                    'gr.received_at',
                    'po.supplier_id',
                    'gri.inventory_item_id',
                    'gri.uom_id',
                    'gri.conversion_factor',
                    'gri.unit_cost',
                    'poi.purchase_price as po_purchase_price',
                ])
                ->chunk(500, function ($rows) use (&$latestByOutletItem, &$latestBySupplierItem) {
                    foreach ($rows as $row) {
                        $outletKey = $row->outlet_id.'|'.$row->inventory_item_id;
                        if (! isset($latestByOutletItem[$outletKey])) {
                            $latestByOutletItem[$outletKey] = [
                                'business_id' => $row->business_id,
                                'outlet_id' => $row->outlet_id,
                                'inventory_item_id' => $row->inventory_item_id,
                                'last_purchase_cost' => (float) $row->unit_cost,
                                'last_purchased_at' => $row->received_at,
                            ];
                        }

                        if ($row->supplier_id) {
                            $supplierKey = $row->supplier_id.'|'.$row->inventory_item_id;
                            if (! isset($latestBySupplierItem[$supplierKey])) {
                                $factor = (float) ($row->conversion_factor ?: 1);
                                $grossPrice = $row->po_purchase_price !== null
                                    ? (float) $row->po_purchase_price
                                    : ((float) $row->unit_cost * $factor);
                                $basePrice = $factor > 0 ? ($grossPrice / $factor) : $grossPrice;

                                $latestBySupplierItem[$supplierKey] = [
                                    'supplier_id' => $row->supplier_id,
                                    'inventory_item_id' => $row->inventory_item_id,
                                    'last_purchase_price' => $grossPrice,
                                    'last_purchase_uom_id' => $row->uom_id,
                                    'last_conversion_factor' => $factor,
                                    'last_purchase_base_price' => $basePrice,
                                    'last_purchased_at' => $row->received_at,
                                ];
                            }
                        }
                    }
                });

            foreach ($latestByOutletItem as $data) {
                DB::table('inventory_balances')
                    ->where('business_id', $data['business_id'])
                    ->where('outlet_id', $data['outlet_id'])
                    ->where('inventory_item_id', $data['inventory_item_id'])
                    ->update([
                        'last_purchase_cost' => $data['last_purchase_cost'],
                        'last_purchased_at' => $data['last_purchased_at'],
                    ]);
            }

            foreach ($latestBySupplierItem as $data) {
                DB::table('supplier_inventory_items')->updateOrInsert(
                    [
                        'supplier_id' => $data['supplier_id'],
                        'inventory_item_id' => $data['inventory_item_id'],
                    ],
                    [
                        'last_purchase_price' => $data['last_purchase_price'],
                        'last_purchase_uom_id' => $data['last_purchase_uom_id'],
                        'last_conversion_factor' => $data['last_conversion_factor'],
                        'last_purchase_base_price' => $data['last_purchase_base_price'],
                        'last_purchased_at' => $data['last_purchased_at'],
                    ]
                );
            }
        });
    }
};
