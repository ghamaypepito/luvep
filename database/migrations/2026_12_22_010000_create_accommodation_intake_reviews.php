<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accommodation_renewal_requests', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('email', 254);
            $table->string('phone', 40);
            $table->string('property', 255);
            $table->timestamp('reviewed_at')->nullable()->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('accommodation_duplicate_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('first_record', 32);
            $table->string('second_record', 32);
            $table->string('decision', 12);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reviewer');
            $table->timestamps();
            $table->unique(['first_record', 'second_record']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_duplicate_reviews');
        Schema::dropIfExists('accommodation_renewal_requests');
    }
};
