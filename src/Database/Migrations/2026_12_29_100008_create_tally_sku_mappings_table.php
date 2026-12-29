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
        Schema::create('tally_sku_mappings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->unsignedBigInteger('tally_stock_item_id');
            $table->unsignedInteger('product_id')->nullable();
            $table->string('bagisto_sku', 191)->nullable();
            $table->string('match_method', 24)->default('manual');
            $table->decimal('qty_multiplier', 14, 4)->default(1.0000);
            $table->boolean('sync_stock_enabled')->default(false);
            $table->boolean('sync_hsn_gst_enabled')->default(false);
            $table->boolean('sync_price_enabled')->default(false);
            $table->integer('last_pushed_qty')->nullable();
            $table->timestamp('last_pushed_at')->nullable();
            $table->unsignedInteger('mapped_by_admin_id')->nullable();
            $table->timestamps();

            $table->unique(['tally_stock_item_id'], 'uq_tsm_item');
            $table->unique(['tally_company_id', 'product_id'], 'uq_tsm_co_prod');
            $table->index(['product_id'], 'idx_tsm_prod');
            $table->index(['tally_company_id', 'sync_stock_enabled'], 'idx_tsm_co_sync');

            $table->foreign('tally_company_id', 'fk_tsm_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('tally_stock_item_id', 'fk_tsm_item')
                ->references('id')
                ->on('tally_stock_items')
                ->cascadeOnDelete();

            $table->foreign('product_id', 'fk_tsm_prod')
                ->references('id')
                ->on('products')
                ->nullOnDelete();

            $table->foreign('mapped_by_admin_id', 'fk_tsm_admin')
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
        Schema::dropIfExists('tally_sku_mappings');
    }
};
