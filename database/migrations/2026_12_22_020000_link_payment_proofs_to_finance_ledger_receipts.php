<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_proof_reviews', function (Blueprint $table) {
            $table->foreignId('ledger_payment_id')->nullable()->constrained('finance_payments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_proof_reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ledger_payment_id');
        });
    }
};
