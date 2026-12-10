<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('immigration_employer_document_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_check_id')->constrained('immigration_job_checks')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->unique(['job_check_id', 'kind'], 'employer_document_drafts_job_kind_unique');
            $table->json('settings');
            $table->json('snapshot');
            $table->string('revision', 26);
            $table->foreignId('invoice_document_id')->nullable()->constrained('immigration_employer_documents')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('immigration_employer_document_drafts');
    }
};
