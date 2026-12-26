<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_agreement_services', function (Blueprint $table) {
            $table->foreignId('document_id')->nullable()->constrained('lead_documents')->cascadeOnDelete();
            $table->foreignId('agreement_id')->nullable()->constrained('agreements')->cascadeOnDelete();
            $table->string('service', 24);
            $table->unique(['document_id', 'service']);
            $table->unique(['agreement_id', 'service']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_agreement_services');
    }
};
