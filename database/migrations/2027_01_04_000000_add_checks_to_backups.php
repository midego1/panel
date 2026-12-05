<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            // How the machine checked it, and how long the job took.
            $table->string('verify_outcome', 20)->nullable();
            $table->string('verify_method', 100)->nullable();
            $table->text('verify_message')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            // The older snapshot kept beyond the number because it's the
            // newest that passed, on the machine and at the destination.
            $table->string('kept_last_good', 80)->nullable();
            $table->string('kept_last_good_at_destination', 80)->nullable();
            // Whether the machine listed this snapshot among those it still
            // has. Null when it never said.
            $table->boolean('on_machine')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->dropColumn([
                'verify_outcome', 'verify_method', 'verify_message', 'duration_ms',
                'kept_last_good', 'kept_last_good_at_destination', 'on_machine',
            ]);
        });
    }
};
