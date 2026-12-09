<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A database's own schedules, on top of its machine's: each sends
        // the service to one destination, so two of them copy it to two.
        Schema::create('backup_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->string('service');
            $table->string('service_name');
            $table->foreignId('backup_destination_id')->constrained()->cascadeOnDelete();
            $table->string('cron', 120);
            // At the destination; null keeps as many as the machine does.
            $table->unsignedSmallInteger('keep')->nullable();
            $table->string('prefix', 200)->nullable();
            $table->timestamp('last_run_at')->nullable();
            // The latest run already said to be missed, apart from which runs are dealt with.
            $table->timestamp('missed_until')->nullable();
            $table->timestamps();
            $table->index(['machine_id', 'service']);
        });

        // No foreign key: the id stays once its schedule is removed, so
        // these backups are never taken for the machine's own runs.
        Schema::table('backups', function (Blueprint $table) {
            $table->unsignedBigInteger('backup_schedule_id')->nullable()->after('backup_destination_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->dropIndex(['backup_schedule_id']);
            $table->dropColumn('backup_schedule_id');
        });
        Schema::dropIfExists('backup_schedules');
    }
};
