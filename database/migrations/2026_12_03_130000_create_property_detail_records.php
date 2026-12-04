<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_healthy_homes_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('accommodation_properties')->cascadeOnDelete();
            $table->string('category', 40);
            $table->string('name');
            $table->string('path');
            $table->string('mime', 100);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('property_safety_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('accommodation_properties')->cascadeOnDelete();
            $table->string('category', 40);
            $table->date('recorded_on');
            $table->string('title');
            $table->text('details');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['property_id', 'recorded_on']);
        });

        Schema::create('property_document_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('accommodation_properties')->cascadeOnDelete();
            $table->string('status', 40);
            $table->date('checked_on')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('staff_name');
            $table->text('follow_up')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_document_reviews');
        Schema::dropIfExists('property_safety_records');
        Schema::dropIfExists('property_healthy_homes_documents');
    }
};
