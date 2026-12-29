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
        Schema::create('tally_reminder_rules', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('name', 120);
            $table->string('scope_type', 24)->default('all_debtors');
            $table->string('scope_value', 191)->nullable();
            $table->string('channel', 24)->default('email');
            $table->string('cadence', 24)->default('after_due');
            $table->smallInteger('offset_days')->default(0);
            $table->string('send_time_ist', 5)->default('10:00');
            $table->decimal('min_overdue_amount', 18, 2)->default(0);
            $table->string('template_locale', 16)->default('hi_Latn');
            $table->boolean('auto_stop_on_paid')->default(true);
            $table->boolean('is_enabled')->default(false);
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedInteger('created_by_admin_id')->nullable();
            $table->timestamps();

            $table->index(['tally_company_id', 'is_enabled'], 'idx_trr_co_en');

            $table->foreign('tally_company_id', 'fk_trr_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('created_by_admin_id', 'fk_trr_admin')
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
        Schema::dropIfExists('tally_reminder_rules');
    }
};
