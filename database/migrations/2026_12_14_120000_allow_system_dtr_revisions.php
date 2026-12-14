<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_dtr_revisions', fn (Blueprint $table) => $table->unsignedBigInteger('actor_id')->nullable()->change());
    }

    public function down(): void
    {
        if (DB::table('hr_dtr_revisions')->whereNull('actor_id')->exists()) {
            throw new RuntimeException('Retain system DTR history; actor_id cannot become required while system revisions exist.');
        }
        Schema::table('hr_dtr_revisions', fn (Blueprint $table) => $table->unsignedBigInteger('actor_id')->nullable(false)->change());
    }
};
