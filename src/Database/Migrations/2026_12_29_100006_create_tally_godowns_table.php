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
        Schema::create('tally_godowns', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('tally_guid', 64);
            $table->unsignedBigInteger('master_id')->nullable();
            $table->unsignedBigInteger('alter_id')->default(0);
            $table->string('name', 191);
            $table->string('parent_name', 191)->nullable();
            $table->unsignedInteger('inventory_source_id')->nullable();
            $table->boolean('sync_to_bagisto')->default(true);
            $table->timestamp('deleted_in_tally_at')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'tally_guid'], 'uq_tg_co_guid');
            $table->index(['tally_company_id', 'inventory_source_id'], 'idx_tg_co_src');

            $table->foreign('tally_company_id', 'fk_tg_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('inventory_source_id', 'fk_tg_src')
                ->references('id')
                ->on('inventory_sources')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tally_godowns');
    }
};
