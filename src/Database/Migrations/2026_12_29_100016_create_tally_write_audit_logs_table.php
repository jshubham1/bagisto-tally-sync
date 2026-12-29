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
        Schema::create('tally_write_audit_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->unsignedBigInteger('tally_outbox_job_id')->nullable();
            $table->unsignedBigInteger('tally_agent_id')->nullable();
            $table->unsignedInteger('admin_id')->nullable();
            $table->string('action_type', 32);
            $table->string('posting_mode', 16);
            $table->string('remote_id', 128);
            $table->string('tally_guid', 64)->nullable();
            $table->char('request_sha256', 64);
            $table->longText('request_xml_encrypted');
            $table->longText('response_xml_encrypted')->nullable();
            $table->json('counters_json')->nullable();
            $table->string('readback_verdict', 24);
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('client_ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tally_company_id', 'created_at'], 'idx_twal_co_cr');
            $table->index(['remote_id'], 'idx_twal_rem');
            $table->index(['tally_outbox_job_id'], 'idx_twal_job');

            $table->foreign('tally_company_id', 'fk_twal_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('tally_outbox_job_id', 'fk_twal_job')
                ->references('id')
                ->on('tally_outbox_jobs')
                ->nullOnDelete();

            $table->foreign('tally_agent_id', 'fk_twal_agent')
                ->references('id')
                ->on('tally_agents')
                ->nullOnDelete();

            $table->foreign('admin_id', 'fk_twal_admin')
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
        Schema::dropIfExists('tally_write_audit_logs');
    }
};
