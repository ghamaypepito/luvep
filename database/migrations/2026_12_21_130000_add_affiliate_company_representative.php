<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_applications', function (Blueprint $table) {
            $table->string('representative_name')->nullable();
            $table->string('representative_email')->nullable();
            $table->string('representative_phone', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_applications', fn (Blueprint $table) => $table->dropColumn([
            'representative_name', 'representative_email', 'representative_phone',
        ]));
    }
};
