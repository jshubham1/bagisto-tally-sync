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
        Schema::create('tally_stock_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('tally_guid', 64);
            $table->unsignedBigInteger('master_id')->nullable();
            $table->unsignedBigInteger('alter_id')->default(0);
            $table->string('name', 255);
            $table->string('part_no', 128)->nullable();
            $table->string('stock_group_name', 191)->nullable();
            $table->string('stock_group_guid', 64)->nullable();
            $table->string('category_name', 191)->nullable();
            $table->string('base_unit', 40)->nullable();
            $table->string('additional_unit', 40)->nullable();
            $table->decimal('unit_conversion', 14, 4)->nullable();
            $table->decimal('reorder_level', 14, 4)->nullable();
            $table->decimal('min_order_qty', 14, 4)->nullable();
            $table->boolean('has_batches')->default(false);
            $table->string('hsn_code', 20)->nullable();
            $table->decimal('gst_rate', 5, 2)->nullable();
            $table->string('gst_taxability', 40)->nullable();
            $table->decimal('opening_qty', 14, 4)->default(0);
            $table->decimal('closing_qty', 14, 4)->default(0);
            $table->decimal('closing_rate', 14, 4)->default(0);
            $table->string('closing_qty_display', 80)->nullable();
            $table->decimal('closing_value', 18, 2)->default(0);
            $table->decimal('standard_cost', 14, 4)->nullable();
            $table->decimal('standard_price', 14, 4)->nullable();
            $table->json('aliases_json')->nullable();
            $table->json('godown_balances_json')->nullable();
            $table->timestamp('deleted_in_tally_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'tally_guid'], 'uq_tsi_co_guid');
            $table->index(['tally_company_id', 'part_no'], 'idx_tsi_co_part');
            $table->index(['tally_company_id', 'name'], 'idx_tsi_co_name');
            $table->index(['tally_company_id', 'closing_qty'], 'idx_tsi_co_qty');
            $table->index(['tally_company_id', 'stock_group_name'], 'idx_tsi_co_grp');

            $table->foreign('tally_company_id', 'fk_tsi_co')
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
        Schema::dropIfExists('tally_stock_items');
    }
};
