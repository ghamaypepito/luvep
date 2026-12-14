<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->enum('category', ['certificate', 'diplomas', 'bachelors', 'masters', 'doctorate'])->change();
        });
    }

    public function down(): void
    {
        if (DB::table('programs')->where('category', 'doctorate')->exists()) {
            throw new RuntimeException('Remove or reclassify Doctorate programmes before rolling back this migration.');
        }

        Schema::table('programs', function (Blueprint $table) {
            $table->enum('category', ['certificate', 'diplomas', 'bachelors', 'masters'])->change();
        });
    }
};
