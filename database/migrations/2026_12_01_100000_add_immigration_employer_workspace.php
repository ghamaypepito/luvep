<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('immigration_employers', function (Blueprint $table) {
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('stage', 24)->nullable();
            $table->text('internal_notes')->nullable();
        });

        Schema::create('immigration_employer_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_id')->constrained('immigration_employers')->cascadeOnDelete();
            $table->foreignId('job_check_id')->nullable()->constrained('immigration_job_checks')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 32);
            $table->string('original_name');
            $table->string('storage_path');
            $table->timestamps();
            $table->index(['employer_id', 'category']);
            $table->index(['category', 'job_check_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('immigration_employer_documents');
        Schema::table('immigration_employers', fn (Blueprint $table) => $table->dropColumn([
            'contact_name', 'contact_email', 'stage', 'internal_notes',
        ]));
    }
};
