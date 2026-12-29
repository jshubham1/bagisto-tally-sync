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
        Schema::create('tally_communication_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('dedupe_key', 64)->nullable();
            $table->string('channel', 24);
            $table->string('message_type', 32);
            $table->string('ledger_guid', 64)->nullable();
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('recipient_masked', 120)->nullable();
            $table->string('locale', 16)->default('en');
            $table->string('status', 24)->default('queued');
            $table->string('provider_ref', 128)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->unsignedInteger('sent_by_admin_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'dedupe_key'], 'uq_tcl_co_dedupe');
            $table->index(['tally_company_id', 'ledger_guid', 'created_at'], 'idx_tcl_co_led_cr');
            $table->index(['tally_company_id', 'message_type', 'status'], 'idx_tcl_co_tp_st');

            $table->foreign('tally_company_id', 'fk_tcl_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('sent_by_admin_id', 'fk_tcl_admin')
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
        Schema::dropIfExists('tally_communication_logs');
    }
};
