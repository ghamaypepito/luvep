<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('program_school_offerings', function (Blueprint $table) {
            $table->string('location')->nullable();
            $table->text('specialization')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('program_school_offerings', function (Blueprint $table) {
            $table->dropColumn(['location', 'specialization']);
        });
    }
};
