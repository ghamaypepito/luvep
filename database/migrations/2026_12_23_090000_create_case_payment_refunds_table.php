<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('case_payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_document_id')->constrained('lead_documents')->restrictOnDelete();
            $table->foreignId('case_payment_id')->nullable()->constrained('case_finance_payments')->restrictOnDelete();
            $table->foreignId('ledger_payment_id')->nullable()->constrained('finance_payments')->restrictOnDelete();
            $table->uuid('request_key')->unique();
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('status', 16)->default('pending');
            $table->string('reason', 500);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('refunded_on')->nullable();
            $table->string('transfer_reference', 160)->nullable();
            $table->string('proof_path')->nullable();
            $table->string('evidence_key', 67)->nullable();
            $table->unique(['case_payment_id', 'evidence_key'], 'case_refund_case_evidence_unique');
            $table->unique(['ledger_payment_id', 'evidence_key'], 'case_refund_ledger_evidence_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_payment_refunds');
    }
};
