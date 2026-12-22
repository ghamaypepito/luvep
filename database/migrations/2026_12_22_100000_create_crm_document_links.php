<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_document_links', function (Blueprint $table) {
            $table->foreignId('document_id')->constrained('lead_documents')->cascadeOnDelete();
            $table->string('checklist_key');
            $table->primary(['document_id', 'checklist_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_document_links');
    }
};
