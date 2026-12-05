<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('case_invoice_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->uuid('draft_key')->unique();
            $table->uuid('revision');
            $table->string('number_key', 40)->unique();
            $table->json('options');
            $table->json('invoice');
            $table->string('client_name');
            $table->decimal('total', 15, 2);
            $table->longText('pdf')->nullable();
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_invoice_drafts');
    }
};
