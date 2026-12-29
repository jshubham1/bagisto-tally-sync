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
        Schema::create('tally_company_user_access', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->unsignedInteger('admin_id');
            $table->string('role_preset', 24)->default('viewer');
            $table->boolean('can_view_pnl')->default(false);
            $table->boolean('can_view_balance_sheet')->default(false);
            $table->boolean('can_view_trial_balance')->default(false);
            $table->boolean('can_view_purchase_cost')->default(false);
            $table->boolean('can_view_cash_bank')->default(false);
            $table->boolean('can_manage_backups')->default(false);
            $table->boolean('can_approve_vouchers')->default(false);
            $table->json('voucher_permissions_json')->nullable();
            $table->json('allowed_ledger_groups_json')->nullable();
            $table->json('allowed_stock_groups_json')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'admin_id'], 'uq_tcua_co_adm');
            $table->index(['admin_id'], 'idx_tcua_adm');

            $table->foreign('tally_company_id', 'fk_tcua_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('admin_id', 'fk_tcua_adm')
                ->references('id')
                ->on('admins')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tally_company_user_access');
    }
};
