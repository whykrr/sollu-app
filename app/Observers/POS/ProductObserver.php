<?php

declare(strict_types=1);

namespace App\Observers\POS;

use App\Models\Master\Product;
use App\Models\Outlet;
use App\Services\Pos\PosNudgeQueueService;
use Illuminate\Support\Facades\DB;

class ProductObserver
{
    public function __construct(
        protected PosNudgeQueueService $nudgeQueue
    ) {}

    /**
     * @var array<string, array<string>>
     */
    protected static array $outletIdsCache = [];

    /**
     * @var array<string, array<string>>
     */
    protected static array $businessOutletIdsCache = [];

    public static function flushCache(): void
    {
        static::$outletIdsCache = [];
        static::$businessOutletIdsCache = [];
    }

    public function saved(Product $product): void
    {
        unset(static::$outletIdsCache[$product->id]);
        $this->broadcastNudge($product);
    }

    public function deleted(Product $product): void
    {
        unset(static::$outletIdsCache[$product->id]);
        $this->broadcastNudge($product);
    }

    public function restored(Product $product): void
    {
        unset(static::$outletIdsCache[$product->id]);
        $this->broadcastNudge($product);
    }

    protected function broadcastNudge(Product $product): void
    {
        if (! isset(static::$outletIdsCache[$product->id])) {
            $outletIds = DB::table('outlet_product')
                ->where('product_id', $product->id)
                ->where('is_enabled', true)
                ->pluck('outlet_id')
                ->all();

            if (empty($outletIds) && $product->business_id) {
                $businessId = (string) $product->business_id;
                if (! isset(static::$businessOutletIdsCache[$businessId])) {
                    static::$businessOutletIdsCache[$businessId] = Outlet::where('business_id', $businessId)->pluck('id')->all();
                }
                $outletIds = static::$businessOutletIdsCache[$businessId];
            }

            static::$outletIdsCache[$product->id] = $outletIds;
        }

        $this->nudgeQueue->queueSignalsForOutlets(static::$outletIdsCache[$product->id], 'product');
    }
}
