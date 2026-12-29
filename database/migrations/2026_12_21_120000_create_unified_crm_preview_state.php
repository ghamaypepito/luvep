<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unified_crm_preview_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->json('payload');
        });

        DB::table('unified_crm_preview_state')->insert(['id' => 1, 'payload' => '{}']);
    }

    public function down(): void
    {
        Schema::dropIfExists('unified_crm_preview_state');
    }
};
