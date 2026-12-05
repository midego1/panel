<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            // Where the install's own backups also go, encrypted; null keeps them on the server only.
            $table->foreignId('backup_destination_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('backup_offsite_keep')->default(14);
            // Only the public half of the recovery key: the panel can lock backups, not open them.
            $table->string('backup_public_key', 64)->nullable();
            $table->timestamp('backup_offsite_at')->nullable();
            $table->string('backup_offsite_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            $table->dropConstrainedForeignId('backup_destination_id');
            $table->dropColumn(['backup_offsite_keep', 'backup_public_key', 'backup_offsite_at', 'backup_offsite_error']);
        });
    }
};
