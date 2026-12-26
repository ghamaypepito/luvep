<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ep_budget_accounts', function (Blueprint $table) {
            $table->string('pilot_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('ep_budget_accounts')->whereNotNull('pilot_key')->exists()) {
            throw new RuntimeException('Disable generation and preserve the pilot budget history.');
        }
        Schema::table('ep_budget_accounts', function (Blueprint $table) {
            $table->dropUnique(['pilot_key']);
            $table->dropColumn('pilot_key');
        });
    }
};
