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
        Schema::create('tally_report_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->char('report_key_hash', 64);
            $table->string('report_type', 32);
            $table->date('period_from');
            $table->date('period_to');
            $table->unsignedBigInteger('alt_mst_id')->default(0);
            $table->unsignedBigInteger('alt_vch_id')->default(0);
            $table->longText('payload_json');
            $table->boolean('is_balanced')->nullable();
            $table->char('checksum_sha256', 64);
            $table->timestamp('fetched_at');
            $table->timestamps();

            $table->unique(['tally_company_id', 'report_key_hash'], 'uq_trs_co_key');
            $table->index(['tally_company_id', 'report_type', 'period_to'], 'idx_trs_co_tp_to');

            $table->foreign('tally_company_id', 'fk_trs_co')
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
        Schema::dropIfExists('tally_report_snapshots');
    }
};
