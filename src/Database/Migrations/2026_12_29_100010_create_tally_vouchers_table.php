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
        Schema::create('tally_vouchers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('tally_guid', 64);
            $table->unsignedBigInteger('master_id')->nullable();
            $table->unsignedBigInteger('alter_id')->default(0);
            $table->string('remote_id', 128)->nullable();
            $table->string('voucher_type', 80);
            $table->string('voucher_type_parent', 40)->default('other');
            $table->string('voucher_number', 80)->nullable();
            $table->date('voucher_date');
            $table->date('effective_date')->nullable();
            $table->date('reference_date')->nullable();
            $table->string('reference_no', 128)->nullable();
            $table->string('party_ledger_guid', 64)->nullable();
            $table->string('party_name', 255)->nullable();
            $table->string('party_gstin', 20)->nullable();
            $table->string('place_of_supply', 80)->nullable();
            $table->string('cost_centre_name', 128)->nullable();
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->decimal('taxable_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->text('narration')->nullable();
            $table->boolean('is_invoice')->default(false);
            $table->boolean('is_cancelled')->default(false);
            $table->boolean('is_optional')->default(false);
            $table->boolean('is_post_dated')->default(false);
            $table->timestamp('shared_at')->nullable();
            $table->unsignedSmallInteger('share_count')->default(0);
            $table->timestamp('deleted_in_tally_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->string('source_type', 64)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'tally_guid'], 'uq_tv_co_guid');
            $table->index(['tally_company_id', 'voucher_date', 'voucher_type_parent'], 'idx_tv_co_dt_tp');
            $table->index(['tally_company_id', 'party_ledger_guid', 'voucher_date'], 'idx_tv_co_pty_dt');
            $table->index(['tally_company_id', 'voucher_number'], 'idx_tv_co_vchno');
            $table->index(['tally_company_id', 'is_cancelled', 'is_optional', 'deleted_in_tally_at'], 'idx_tv_co_flags');
            $table->index(['tally_company_id', 'alter_id'], 'idx_tv_co_alter');

            $table->foreign('tally_company_id', 'fk_tv_co')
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
        Schema::dropIfExists('tally_vouchers');
    }
};
