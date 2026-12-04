<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sync_idempotency_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('outlet_id')->index();
            $table->uuid('device_id')->index();
            $table->string('idempotency_key', 100);
            $table->string('operation_type', 40);
            $table->uuid('entity_id')->nullable()->index();
            $table->string('status', 20)->default('applied');
            $table->json('response_snapshot')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->unique(['outlet_id', 'idempotency_key'], 'uq_pos_sync_idem_outlet_key');
        });

        Schema::create('pos_sync_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->uuid('outlet_id')->index();
            $table->uuid('device_id')->index();
            $table->uuid('batch_id')->nullable()->index();
            $table->string('direction', 16)->default('push');
            $table->string('status', 20); // partial | failed | anomaly
            $table->unsignedInteger('total_ops')->default(0);
            $table->unsignedInteger('applied_ops')->default(0);
            $table->unsignedInteger('failed_ops')->default(0);
            $table->unsignedInteger('anomaly_count')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->json('error_summary')->nullable();
            $table->string('app_version', 32)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['outlet_id', 'created_at'], 'idx_pos_sync_logs_outlet_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_sync_logs');
        Schema::dropIfExists('pos_sync_idempotency_keys');
    }
};
