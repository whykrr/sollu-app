<?php

declare(strict_types=1);

use App\Enums\PlanEnum;
use App\Models\SubscriptionPlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('subscription_plans')
            ->where('code', PlanEnum::MICRO->value)
            ->update(['max_outlets' => 1]);

        DB::table('subscription_plans')
            ->where('code', PlanEnum::BASIC->value)
            ->update(['max_outlets' => 5]);

        DB::table('subscription_plans')
            ->where('code', PlanEnum::PRO->value)
            ->update(['max_outlets' => null]);

        SubscriptionPlan::clearCache();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('subscription_plans')
            ->where('code', PlanEnum::BASIC->value)
            ->update(['max_outlets' => null]);

        SubscriptionPlan::clearCache();
    }
};
