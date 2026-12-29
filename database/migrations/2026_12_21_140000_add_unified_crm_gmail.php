<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unified_crm_gmail_accounts', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('email')->unique();
            $table->text('refresh_token');
        });
        Schema::table('unified_crm_email_sends', function (Blueprint $table) {
            $table->string('gmail_sender')->nullable();
            $table->string('gmail_thread')->nullable();
            $table->index(['lead_id', 'gmail_thread']);
        });
    }

    public function down(): void
    {
        Schema::table('unified_crm_email_sends', function (Blueprint $table) {
            $table->dropIndex(['lead_id', 'gmail_thread']);
            $table->dropColumn(['gmail_sender', 'gmail_thread']);
        });
        Schema::dropIfExists('unified_crm_gmail_accounts');
    }
};
