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
        Schema::table('tally_backup_snapshots', function (Blueprint $table) {
            $table->text('multipart_upload_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tally_backup_snapshots', function (Blueprint $table) {
            $table->string('multipart_upload_id', 191)->nullable()->change();
        });
    }
};
