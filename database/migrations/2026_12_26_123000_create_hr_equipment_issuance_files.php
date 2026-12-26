<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_equipment_issuance_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_equipment_issuance_id')->constrained()->cascadeOnDelete();
            $table->string('original_filename', 200);
            $table->string('mime', 120);
            $table->longText('contents');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_equipment_issuance_files');
    }
};
