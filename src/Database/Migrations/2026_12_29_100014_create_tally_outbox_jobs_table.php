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
        Schema::create('tally_outbox_jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('idempotency_key', 128);
            $table->string('remote_id', 128)->nullable();
            $table->string('entity_type', 32);
            $table->string('posting_mode', 16)->default('optional');
            $table->date('voucher_date')->nullable();
            $table->string('source_type', 64)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->json('payload_json');
            $table->string('status', 24)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->string('lease_token', 64)->nullable();
            $table->unsignedBigInteger('leased_by_agent_id')->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->string('tally_guid', 64)->nullable();
            $table->unsignedBigInteger('tally_master_id')->nullable();
            $table->string('tally_voucher_number', 80)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedInteger('created_by_admin_id')->nullable();
            $table->unsignedInteger('approved_by_admin_id')->nullable();
            $table->unsignedInteger('rejected_by_admin_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['idempotency_key'], 'uq_toj_idemp');
            $table->index(['tally_company_id', 'status', 'leased_until'], 'idx_toj_co_st_ls');
            $table->index(['tally_company_id', 'remote_id'], 'idx_toj_co_rem');
            $table->index(['source_type', 'source_id'], 'idx_toj_src');

            $table->foreign('tally_company_id', 'fk_toj_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('leased_by_agent_id', 'fk_toj_agent')
                ->references('id')
                ->on('tally_agents')
                ->nullOnDelete();

            $table->foreign('created_by_admin_id', 'fk_toj_cr_adm')
                ->references('id')
                ->on('admins')
                ->nullOnDelete();

            $table->foreign('approved_by_admin_id', 'fk_toj_ap_adm')
                ->references('id')
                ->on('admins')
                ->nullOnDelete();

            $table->foreign('rejected_by_admin_id', 'fk_toj_rj_adm')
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
        Schema::dropIfExists('tally_outbox_jobs');
    }
};
