<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_payment_refunds', function (Blueprint $table) {
            $table->string('email_alert_status', 16)->nullable()->index();
            $table->string('portal_alert_status', 16)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('case_payment_refunds', function (Blueprint $table) {
            $table->dropIndex(['email_alert_status']);
            $table->dropIndex(['portal_alert_status']);
            $table->dropColumn(['email_alert_status', 'portal_alert_status']);
        });
    }
};
