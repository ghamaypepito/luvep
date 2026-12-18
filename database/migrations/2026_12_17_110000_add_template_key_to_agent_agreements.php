<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_agreements', function (Blueprint $table) {
            $table->string('template_key', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_agreements', function (Blueprint $table) {
            $table->dropColumn('template_key');
        });
    }
};
