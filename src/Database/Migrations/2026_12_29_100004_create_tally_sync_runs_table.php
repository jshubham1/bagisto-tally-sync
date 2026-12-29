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
        Schema::create('tally_sync_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->unsignedBigInteger('tally_agent_id')->nullable();
            $table->string('idempotency_key', 128);
            $table->char('payload_hash', 64);
            $table->string('sync_batch_id', 64)->nullable();
            $table->unsignedSmallInteger('chunk_index')->default(0);
            $table->unsignedSmallInteger('total_chunks')->default(1);
            $table->string('run_type', 32);
            $table->string('status', 24)->default('processing');
            $table->unsignedInteger('rows_received')->default(0);
            $table->unsignedInteger('rows_upserted')->default(0);
            $table->unsignedInteger('rows_deleted')->default(0);
            $table->unsignedBigInteger('alter_id_from')->nullable();
            $table->unsignedBigInteger('alter_id_to')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_summary', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['idempotency_key'], 'uq_tsr_idemp');
            $table->index(['tally_company_id', 'run_type', 'created_at'], 'idx_tsr_co_type');
            $table->index(['tally_company_id', 'sync_batch_id', 'chunk_index'], 'idx_tsr_co_batch');
            $table->index(['status'], 'idx_tsr_status');

            $table->foreign('tally_company_id', 'fk_tsr_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('tally_agent_id', 'fk_tsr_agent')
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
        Schema::dropIfExists('tally_sync_runs');
    }
};
