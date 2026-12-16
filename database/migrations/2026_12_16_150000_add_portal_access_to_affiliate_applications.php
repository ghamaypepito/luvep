<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_applications', function (Blueprint $table) {
            $table->timestamp('agreement_signed_at')->nullable();
            $table->timestamp('portal_access_requested_at')->nullable()->index();
            $table->foreignId('portal_access_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('portal_access_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('portal_access_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('portal_access_requested_by');
            $table->dropConstrainedForeignId('portal_access_approved_by');
            $table->dropIndex(['portal_access_requested_at']);
            $table->dropColumn(['agreement_signed_at', 'portal_access_requested_at', 'portal_access_sent_at']);
        });
    }
};
