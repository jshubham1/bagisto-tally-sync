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
        Schema::create('tally_ledgers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->string('tally_guid', 64);
            $table->unsignedBigInteger('master_id')->nullable();
            $table->unsignedBigInteger('alter_id')->default(0);
            $table->string('name', 255);
            $table->string('parent_group', 191)->nullable();
            $table->string('primary_group', 40)->default('other');
            $table->string('gstin', 20)->nullable();
            $table->string('gst_reg_type', 40)->nullable();
            $table->string('pan', 20)->nullable();
            $table->string('mobile', 32)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('state_name', 80)->nullable();
            $table->string('pincode', 16)->nullable();
            $table->text('address_text')->nullable();
            $table->boolean('is_billwise_on')->default(false);
            $table->boolean('is_favourite')->default(false);
            $table->unsignedSmallInteger('credit_days')->nullable();
            $table->decimal('credit_limit', 18, 2)->nullable();
            $table->decimal('opening_balance', 18, 2)->default(0);
            $table->decimal('closing_balance', 18, 2)->default(0);
            $table->unsignedInteger('linked_customer_id')->nullable();
            $table->string('linked_external_type', 64)->nullable();
            $table->unsignedBigInteger('linked_external_id')->nullable();
            $table->timestamp('deleted_in_tally_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['tally_company_id', 'tally_guid'], 'uq_tl_co_guid');
            $table->index(['tally_company_id', 'primary_group'], 'idx_tl_co_grp');
            $table->index(['tally_company_id', 'name'], 'idx_tl_co_name');
            $table->index(['tally_company_id', 'gstin'], 'idx_tl_co_gstin');
            $table->index(['tally_company_id', 'mobile'], 'idx_tl_co_mob');
            $table->index(['tally_company_id', 'closing_balance'], 'idx_tl_co_bal');

            $table->foreign('tally_company_id', 'fk_tl_co')
                ->references('id')
                ->on('tally_companies')
                ->cascadeOnDelete();

            $table->foreign('linked_customer_id', 'fk_tl_cust')
                ->references('id')
                ->on('customers')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tally_ledgers');
    }
};
