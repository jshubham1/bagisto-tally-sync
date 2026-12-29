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
        Schema::create('tally_pairing_codes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('code_hash', 64);
            $table->string('agent_label', 120)->nullable();
            $table->unsignedInteger('created_by_admin_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('consumed_by_agent_id')->nullable();
            $table->timestamps();

            $table->unique(['code_hash'], 'uq_tpc_code_hash');
            $table->index(['expires_at', 'consumed_at', 'revoked_at'], 'idx_tpc_exp_state');

            $table->foreign('created_by_admin_id', 'fk_tpc_admin')
                ->references('id')
                ->on('admins')
                ->nullOnDelete();

            $table->foreign('consumed_by_agent_id', 'fk_tpc_agent')
                ->references('id')
                ->on('tally_agents')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tally_pairing_codes');
    }
};
