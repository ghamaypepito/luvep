<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodation_tenants', function (Blueprint $table) {
            $table->string('finance_display_name')->nullable();
            $table->boolean('finance_rent_roll_included')->default(false);
            $table->timestamp('finance_rent_roll_archived_at')->nullable();
        });

        Schema::create('accommodation_weekly_rent_rates', function (Blueprint $table) {
            $table->foreignId('tenant_id')->constrained('accommodation_tenants')->cascadeOnDelete();
            $table->date('week_start');
            $table->decimal('weekly_rent_nzd', 10, 2);
            $table->decimal('weekly_utilities_nzd', 10, 2);
            $table->primary(['tenant_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_weekly_rent_rates');

        Schema::table('accommodation_tenants', function (Blueprint $table) {
            $table->dropColumn(['finance_display_name', 'finance_rent_roll_included', 'finance_rent_roll_archived_at']);
        });
    }
};
