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
        Schema::create('tally_voucher_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->unsignedBigInteger('tally_voucher_id');
            $table->unsignedSmallInteger('line_index');
            $table->string('stock_item_guid', 64)->nullable();
            $table->string('stock_item_name', 255);
            $table->string('sku_part_no', 128)->nullable();
            $table->string('godown_name', 191)->nullable();
            $table->string('batch_name', 128)->nullable();
            $table->string('unit', 40)->nullable();
            $table->string('hsn_code', 20)->nullable();
            $table->string('accounting_ledger_name', 255)->nullable();
            $table->decimal('actual_qty', 14, 4)->default(0);
            $table->decimal('billed_qty', 14, 4)->default(0);
            $table->decimal('rate', 14, 4)->default(0);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('amount', 18, 2)->default(0);
            $table->boolean('is_debit')->default(false);
            $table->timestamps();

            $table->unique(['tally_voucher_id', 'line_index'], 'uq_tvl_vch_idx');
            $table->index(['tally_company_id', 'stock_item_guid'], 'idx_tvl_co_item');

            $table->foreign('tally_voucher_id', 'fk_tvl_vch')
                ->references('id')
                ->on('tally_vouchers')
                ->cascadeOnDelete();

            $table->foreign('tally_company_id', 'fk_tvl_co')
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
        Schema::dropIfExists('tally_voucher_lines');
    }
};
