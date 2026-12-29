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
        Schema::create('tally_admin_preferences', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('admin_id');
            $table->string('ui_locale', 16)->default('en');
            $table->string('whatsapp_template_locale', 16)->default('hi_Latn');
            $table->unsignedBigInteger('default_company_id')->nullable();
            $table->timestamps();

            $table->unique(['admin_id'], 'uq_tap_admin');
            $table->index(['default_company_id'], 'idx_tap_co');

            $table->foreign('admin_id', 'fk_tap_admin')
                ->references('id')
                ->on('admins')
                ->cascadeOnDelete();

            $table->foreign('default_company_id', 'fk_tap_co')
                ->references('id')
                ->on('tally_companies')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tally_admin_preferences');
    }
};
