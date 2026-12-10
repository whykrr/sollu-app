<?php

declare(strict_types=1);

namespace App\Observers\POS;

use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Services\Pos\PosNudgeQueueService;
use Illuminate\Support\Facades\DB;

class ProductItemObserver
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

    public function saved(ProductItem $productItem): void
    {
        $this->broadcastNudge($productItem);
    }

    public function deleted(ProductItem $productItem): void
    {
        $this->broadcastNudge($productItem);
    }

    public function restored(ProductItem $productItem): void
    {
        $this->broadcastNudge($productItem);
    }

    protected function broadcastNudge(ProductItem $productItem): void
    {
        $productId = $productItem->product_id;
        $outletIds = [];

        if ($productId) {
            if (! isset(static::$outletIdsCache[$productId])) {
                $ids = DB::table('outlet_product')
                    ->where('product_id', $productId)
                    ->where('is_enabled', true)
                    ->pluck('outlet_id')
                    ->all();

                if (empty($ids) && $productItem->business_id) {
                    $businessId = (string) $productItem->business_id;
                    if (! isset(static::$businessOutletIdsCache[$businessId])) {
                        static::$businessOutletIdsCache[$businessId] = Outlet::where('business_id', $businessId)->pluck('id')->all();
                    }
                    $ids = static::$businessOutletIdsCache[$businessId];
                }

                static::$outletIdsCache[$productId] = $ids ?? [];
            }
            $outletIds = static::$outletIdsCache[$productId];
        } elseif ($productItem->business_id) {
            $businessId = (string) $productItem->business_id;
            if (! isset(static::$businessOutletIdsCache[$businessId])) {
                static::$businessOutletIdsCache[$businessId] = Outlet::where('business_id', $businessId)->pluck('id')->all();
            }
            $outletIds = static::$businessOutletIdsCache[$businessId];
        }

        $this->nudgeQueue->queueSignalsForOutlets($outletIds, 'product_item');
    }
}
