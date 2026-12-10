<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('immigration_job_checks', fn (Blueprint $table) => $table->json('engagement_pricing')->nullable());
    }

    public function down(): void
    {
        Schema::table('immigration_job_checks', fn (Blueprint $table) => $table->dropColumn('engagement_pricing'));
    }
};
