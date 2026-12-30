<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Look A is the default in this fork for every account, including accounts that stored
        // the old "new" dashboard and accounts that never chose one (classic is stored as null).
        DB::table('users')->whereNull('dashboard_design')->update(['dashboard_design' => 'new']);
    }

    public function down(): void
    {
        // The old default was classic (stored as null).
        DB::table('users')->where('dashboard_design', 'new')->update(['dashboard_design' => null]);
    }
};
