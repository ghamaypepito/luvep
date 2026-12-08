<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('additional_consultancy_reviews')) {
            return;
        }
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
        // Keep agreement history available when rolling back application code.
    }
};
