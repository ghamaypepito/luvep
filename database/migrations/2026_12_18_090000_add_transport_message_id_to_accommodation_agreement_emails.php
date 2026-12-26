<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodation_agreement_emails', function (Blueprint $table) {
            $table->string('transport_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accommodation_agreement_emails', function (Blueprint $table) {
            $table->dropColumn('transport_message_id');
        });
    }
};
