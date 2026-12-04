<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_files', fn (Blueprint $table) => $table->string('display_name', 255)->nullable());
    }

    public function down(): void
    {
        Schema::table('media_files', fn (Blueprint $table) => $table->dropColumn('display_name'));
    }
};
