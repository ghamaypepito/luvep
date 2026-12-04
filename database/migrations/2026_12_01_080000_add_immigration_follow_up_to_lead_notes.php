<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_notes', function (Blueprint $table) {
            $table->date('follow_up_on')->nullable();
            $table->unsignedTinyInteger('follow_up_day')->nullable();
            $table->string('follow_up_channel', 16)->nullable();
            $table->string('follow_up_activity', 16)->nullable();
            $table->index(['user_id', 'follow_up_on'], 'lead_notes_follow_up_report_index');
        });
    }

    public function down(): void
    {
        Schema::table('lead_notes', function (Blueprint $table) {
            $table->dropIndex('lead_notes_follow_up_report_index');
            $table->dropColumn(['follow_up_on', 'follow_up_day', 'follow_up_channel', 'follow_up_activity']);
        });
    }
};
