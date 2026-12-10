<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('immigration_employer_engagements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_check_id')->unique()->constrained('immigration_job_checks')->cascadeOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            foreach (['agreement_document_id', 'invoice_document_id', 'signed_document_id'] as $column) {
                $table->foreignId($column)->nullable()->constrained('immigration_employer_documents')->nullOnDelete();
            }
            $table->json('snapshot');
            $table->string('agreement_sha256', 64)->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('immigration_employer_engagements');
    }
};
