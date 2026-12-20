<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sync_dead_letters', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->uuid('outlet_id')->index();
            $table->uuid('device_id')->index();
            $table->uuid('batch_id')->nullable()->index();
            $table->string('trace_id', 64)->nullable()->index();
            $table->string('idempotency_key', 100);
            $table->string('operation_type', 50)->index();
            $table->uuid('entity_id')->index();
            $table->timestamp('occurred_at');
            $table->json('payload');
            $table->string('error_code', 64)->index();
            $table->text('error_message');
            $table->string('exception_class', 255)->nullable();
            $table->text('stack_trace')->nullable();
            $table->string('app_version', 32)->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedInteger('attempts')->default(1);
            $table->timestamp('last_seen_at')->useCurrent()->index();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->unique(['outlet_id', 'idempotency_key'], 'uq_pos_sync_dlq_outlet_key');
            $table->index(['business_id', 'status', 'last_seen_at'], 'idx_pos_sync_dlq_biz_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_sync_dead_letters');
    }
};
