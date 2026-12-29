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
        Schema::create('tally_voucher_ledger_entries', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->unsignedBigInteger('tally_voucher_id');
            $table->unsignedSmallInteger('entry_index');
            $table->string('ledger_guid', 64)->nullable();
            $table->string('ledger_name', 255);
            $table->boolean('is_party_ledger')->default(false);
            $table->boolean('is_debit')->default(false);
            $table->decimal('signed_amount', 18, 2)->default(0);
            $table->json('bill_allocations_json')->nullable();
            $table->timestamps();

            $table->unique(['tally_voucher_id', 'entry_index'], 'uq_tvle_vch_idx');
            $table->index(['tally_company_id', 'ledger_guid'], 'idx_tvle_co_led');
            $table->index(['tally_company_id', 'ledger_name'], 'idx_tvle_co_nm');

            $table->foreign('tally_voucher_id', 'fk_tvle_vch')
                ->references('id')
                ->on('tally_vouchers')
                ->cascadeOnDelete();

            $table->foreign('tally_company_id', 'fk_tvle_co')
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
        Schema::dropIfExists('tally_voucher_ledger_entries');
    }
};
