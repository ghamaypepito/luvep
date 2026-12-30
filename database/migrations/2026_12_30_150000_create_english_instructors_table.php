<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('english_instructors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->timestamps();
        });

        Schema::table('english_classes', function (Blueprint $table) {
            $table->foreignId('english_instructor_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('english_classes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('english_instructor_id');
        });

        Schema::dropIfExists('english_instructors');
    }
};
