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
        Schema::create('tally_outstanding_bills', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->char('bill_key_hash', 64);
            $table->string('ledger_guid', 64);
            $table->string('party_name', 255);
            $table->string('party_group', 191)->nullable();
            $table->string('bill_name', 128);
            $table->date('bill_date')->nullable();
            $table->date('due_date')->nullable();
            $table->unsignedSmallInteger('credit_days')->nullable();
            $table->string('bill_type', 24);
            $table->decimal('opening_amount', 18, 2)->default(0);
            $table->decimal('pending_amount', 18, 2)->default(0);
            $table->boolean('is_debit')->default(false);
            $table->boolean('is_advance')->default(false);
            $table->string('snapshot_batch_id', 64);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'bill_key_hash'], 'uq_tob_co_key');
            $table->index(['tally_company_id', 'bill_type', 'due_date'], 'idx_tob_co_tp_due');
            $table->index(['tally_company_id', 'ledger_guid'], 'idx_tob_co_led');
            $table->index(['tally_company_id', 'snapshot_batch_id'], 'idx_tob_co_batch');

            $table->foreign('tally_company_id', 'fk_tob_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tally_outstanding_bills');
    }
};
