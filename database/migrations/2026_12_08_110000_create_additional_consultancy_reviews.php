<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('additional_consultancy_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('review_key', 36);
            $table->json('review');
            $table->unique(['lead_id', 'review_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('additional_consultancy_reviews');
    }
};
