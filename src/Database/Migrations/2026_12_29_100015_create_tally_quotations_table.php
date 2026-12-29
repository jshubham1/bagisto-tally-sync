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
        Schema::create('tally_quotations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('quote_number', 64);
            $table->date('quote_date');
            $table->date('valid_until')->nullable();
            $table->string('party_ledger_guid', 64)->nullable();
            $table->string('party_name', 255);
            $table->string('party_mobile', 32)->nullable();
            $table->string('party_gstin', 20)->nullable();
            $table->string('status', 24)->default('draft');
            $table->decimal('taxable_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->json('items_json');
            $table->text('terms_text')->nullable();
            $table->unsignedBigInteger('converted_outbox_job_id')->nullable();
            $table->timestamp('shared_at')->nullable();
            $table->unsignedInteger('created_by_admin_id')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'quote_number'], 'uq_tq_co_num');
            $table->index(['tally_company_id', 'status', 'quote_date'], 'idx_tq_co_st_dt');

            $table->foreign('tally_company_id', 'fk_tq_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('converted_outbox_job_id', 'fk_tq_outbox')
                ->references('id')
                ->on('tally_outbox_jobs')
                ->nullOnDelete();

            $table->foreign('created_by_admin_id', 'fk_tq_admin')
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
        Schema::dropIfExists('tally_quotations');
    }
};
