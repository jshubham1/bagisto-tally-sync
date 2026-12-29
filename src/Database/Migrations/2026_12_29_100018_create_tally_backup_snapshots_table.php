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
        Schema::create('tally_backup_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tally_company_id');
            $table->unsignedBigInteger('tally_agent_id')->nullable();
            $table->char('backup_uuid', 36);
            $table->string('status', 24)->default('uploading');
            $table->string('snapshot_method', 24);
            $table->string('retention_tier', 16)->default('daily');
            $table->boolean('is_pinned')->default(false);
            $table->string('pin_label', 120)->nullable();
            $table->string('storage_disk', 24);
            $table->string('storage_path', 255);
            $table->string('upload_mode', 24)->default('relay');
            $table->string('multipart_upload_id', 191)->nullable();
            $table->unsignedInteger('chunk_size_bytes');
            $table->unsignedSmallInteger('total_chunks');
            $table->json('uploaded_chunks_json')->nullable();
            $table->unsignedBigInteger('uncompressed_bytes')->default(0);
            $table->unsignedBigInteger('encrypted_bytes')->default(0);
            $table->unsignedInteger('file_count')->default(0);
            $table->unsignedBigInteger('alt_mst_id')->nullable();
            $table->unsignedBigInteger('alt_vch_id')->nullable();
            $table->string('tally_version', 64)->nullable();
            $table->string('company_folder_number', 32);
            $table->string('encryption_alg', 32)->default('aes-256-gcm-chunked');
            $table->string('kdf_alg', 32)->default('argon2id');
            $table->char('key_fingerprint', 16);
            $table->char('ciphertext_sha256', 64)->nullable();
            $table->json('manifest_json')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_integrity_check_at')->nullable();
            $table->unsignedInteger('created_by_admin_id')->nullable();
            $table->timestamps();

            $table->unique(['backup_uuid'], 'uq_tbs_uuid');
            $table->index(['tally_company_id', 'status', 'created_at'], 'idx_tbs_co_st_cr');
            $table->index(['tally_company_id', 'retention_tier', 'is_pinned'], 'idx_tbs_co_tier');

            $table->foreign('tally_company_id', 'fk_tbs_co')
                ->references('id')
                ->on('tally_companies')
                ->restrictOnDelete();

            $table->foreign('tally_agent_id', 'fk_tbs_agent')
                ->references('id')
                ->on('tally_agents')
                ->nullOnDelete();

            $table->foreign('created_by_admin_id', 'fk_tbs_admin')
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
        Schema::dropIfExists('tally_backup_snapshots');
    }
};
