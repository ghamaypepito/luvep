<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('program_school_offerings', function (Blueprint $table) {
            $table->foreignId('program_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->decimal('tuition_fee', 12, 2)->nullable();
            $table->string('intake_months')->nullable();
            $table->unsignedSmallInteger('position');
            $table->primary(['program_id', 'school_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_school_offerings');
    }
};
