<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_payment_refunds', function (Blueprint $table) {
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('declined_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('declined_at')->nullable();
            $table->string('decline_reason', 500)->nullable();
        });

        Schema::create('case_refund_client_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_payment_refund_id')->constrained()->cascadeOnDelete();
            $table->string('event', 16);
            $table->string('recipient')->nullable();
            $table->string('status', 16)->index();
            $table->timestamps();
            $table->unique(['case_payment_refund_id', 'event'], 'case_refund_client_event_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_refund_client_emails');

        Schema::table('case_payment_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_by');
            $table->dropConstrainedForeignId('declined_by');
            $table->dropColumn(['approved_at', 'declined_at', 'decline_reason']);
        });
    }
};
