<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_applications', function (Blueprint $table) {
            $table->string('applicant_type', 16)->default('individual');
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_applications', fn (Blueprint $table) => $table->dropColumn(['applicant_type', 'archived_at']));
    }
};
