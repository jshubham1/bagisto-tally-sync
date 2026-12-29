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
        Schema::create('tally_companies', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_agent_id')->nullable();
            $table->char('identity_hash', 64);
            $table->string('company_guid', 64);
            $table->string('company_number', 32)->default('');
            $table->string('name', 191);
            $table->string('formal_name', 191)->nullable();
            $table->string('gstin', 20)->nullable();
            $table->string('state_name', 80)->nullable();
            $table->date('books_from');
            $table->date('starting_from')->nullable();
            $table->date('ending_at')->nullable();
            $table->date('last_voucher_date')->nullable();
            $table->date('min_writable_date')->nullable();
            $table->boolean('is_edit_log_enabled')->default(false);
            $table->boolean('is_sandbox')->default(false);
            $table->boolean('auto_sync_stock')->default(false);
            $table->boolean('auto_sync_hsn_gst')->default(false);
            $table->boolean('auto_sync_price')->default(false);
            $table->boolean('sync_enabled')->default(true);
            $table->unsignedBigInteger('last_master_alter_id')->default(0);
            $table->unsignedBigInteger('last_voucher_alter_id')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->timestamp('backup_requested_at')->nullable();
            $table->timestamp('report_refresh_requested_at')->nullable();
            $table->json('units_json')->nullable();
            $table->json('voucher_numbering_json')->nullable();
            $table->json('write_policy_json')->nullable();
            $table->json('backup_policy_json')->nullable();
            $table->json('settings_json')->nullable();
            $table->timestamps();

            $table->unique(['identity_hash'], 'uq_tc_identity_hash');
            $table->index(['tally_agent_id', 'sync_enabled'], 'idx_tc_agent_enabled');
            $table->index(['company_guid'], 'idx_tc_guid');

            $table->foreign('tally_agent_id', 'fk_tc_agent')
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
        Schema::dropIfExists('tally_companies');
    }
};
