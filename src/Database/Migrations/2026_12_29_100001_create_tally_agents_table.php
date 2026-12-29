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
        Schema::create('tally_agents', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 120);
            $table->string('machine_name', 120);
            $table->string('os_version', 80);
            $table->string('agent_version', 32);
            $table->string('tally_app_name', 80)->nullable();
            $table->string('tally_version', 64)->nullable();
            $table->string('tally_edition', 40)->nullable();
            $table->boolean('is_educational_mode')->default(false);
            $table->char('token_hash', 64);
            $table->text('hmac_secret_encrypted');
            $table->char('previous_token_hash', 64)->nullable();
            $table->text('previous_hmac_secret_encrypted')->nullable();
            $table->timestamp('previous_credentials_expires_at')->nullable();
            $table->timestamp('rotation_requested_at')->nullable();
            $table->string('status', 24)->default('online');
            $table->json('diagnostics_json')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamp('force_sync_requested_at')->nullable();
            $table->unsignedInteger('created_by_admin_id')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['token_hash'], 'uq_ta_token_hash');
            $table->index(['status', 'last_heartbeat_at'], 'idx_ta_status_hb');
            $table->index(['previous_token_hash'], 'idx_ta_prev_token');

            $table->foreign('created_by_admin_id', 'fk_ta_admin')
                ->references('id')
                ->on('admins')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tally_agents');
    }
};
