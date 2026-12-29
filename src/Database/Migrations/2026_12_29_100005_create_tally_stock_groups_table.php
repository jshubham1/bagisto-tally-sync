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
        Schema::create('tally_stock_groups', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('tally_guid', 64);
            $table->unsignedBigInteger('master_id')->nullable();
            $table->unsignedBigInteger('alter_id')->default(0);
            $table->string('name', 191);
            $table->string('parent_name', 191)->nullable();
            $table->string('parent_guid', 64)->nullable();
            $table->string('hsn_code', 20)->nullable();
            $table->decimal('gst_rate', 5, 2)->nullable();
            $table->timestamp('deleted_in_tally_at')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'tally_guid'], 'uq_tsg_co_guid');
            $table->index(['tally_company_id', 'name'], 'idx_tsg_co_name');

            $table->foreign('tally_company_id', 'fk_tsg_co')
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
        Schema::dropIfExists('tally_stock_groups');
    }
};
