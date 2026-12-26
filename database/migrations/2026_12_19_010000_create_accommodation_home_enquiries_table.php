<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accommodation_home_enquiries', function (Blueprint $table) {
            $table->id();
            $table->uuid('submission_token')->unique();
            $table->string('full_name');
            $table->string('email');
            $table->string('phone', 40);
            $table->json('suburbs');
            $table->string('other_suburb')->nullable();
            $table->string('home_size');
            $table->unsignedInteger('household_size');
            $table->string('furnishing');
            $table->unsignedSmallInteger('weekly_budget');
            $table->date('move_in_date');
            $table->string('stay_duration');
            $table->text('requirements');
            $table->string('source');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_home_enquiries');
    }
};
