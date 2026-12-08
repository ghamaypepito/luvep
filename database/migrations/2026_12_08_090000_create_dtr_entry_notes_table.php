<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dtr_entry_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dtr_entry_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('title', 150);
            $table->text('body');
            $table->timestamps();
            $table->unique(['dtr_entry_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dtr_entry_notes');
    }
};
