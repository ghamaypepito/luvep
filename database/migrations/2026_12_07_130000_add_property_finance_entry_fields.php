<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodation_properties', function (Blueprint $table) {
            $table->string('finance_display_name')->nullable();
            $table->boolean('finance_summary_included')->default(false);
            $table->timestamp('finance_summary_archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accommodation_properties', function (Blueprint $table) {
            $table->dropColumn(['finance_display_name', 'finance_summary_included', 'finance_summary_archived_at']);
        });
    }
};
