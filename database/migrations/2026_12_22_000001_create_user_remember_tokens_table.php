<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('user_remember_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('authenticatable_type', 120);
            $table->uuid('authenticatable_id');
            $table->string('guard_name', 32);
            $table->string('selector', 64)->unique();
            $table->string('validator_hash', 64);
            $table->string('previous_validator_hash', 64)->nullable();
            $table->timestamp('previous_validator_expires_at')->nullable();
            $table->string('device_name', 120)->nullable();
            $table->string('browser', 64)->nullable();
            $table->string('platform', 64)->nullable();
            $table->string('device_type', 20)->default('desktop');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('last_used_at');
            $table->timestamp('expires_at');
            $table->timestamp('absolute_expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(
                ['authenticatable_type', 'authenticatable_id', 'guard_name', 'revoked_at'],
                'urt_owner_guard_revoked_idx'
            );
            $table->index('expires_at', 'urt_expires_at_idx');
            $table->index('revoked_at', 'urt_revoked_at_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_remember_tokens');
    }
};
