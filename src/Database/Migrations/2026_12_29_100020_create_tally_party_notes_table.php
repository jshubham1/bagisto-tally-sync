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
        Schema::create('tally_party_notes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('ledger_guid', 64);
            $table->unsignedInteger('admin_id')->nullable();
            $table->string('note_type', 24)->default('manual');
            $table->text('body');
            $table->date('next_followup_date')->nullable();
            $table->string('attachment_path', 255)->nullable();
            $table->timestamps();

            $table->index(['tally_company_id', 'ledger_guid', 'created_at'], 'idx_tpn_co_led_cr');
            $table->index(['tally_company_id', 'next_followup_date'], 'idx_tpn_followup');

            $table->foreign('tally_company_id', 'fk_tpn_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('admin_id', 'fk_tpn_admin')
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
        Schema::dropIfExists('tally_party_notes');
    }
};
