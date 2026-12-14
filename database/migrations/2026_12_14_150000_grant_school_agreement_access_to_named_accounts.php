<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('school_agreement_access')->default(false);
        });

        DB::table('users')->whereIn('role', ['admin', 'super_admin'])
            ->whereIn(DB::raw('LOWER(email)'), config('modules.school_agreement_accounts', []))
            ->update(['school_agreement_access' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('school_agreement_access');
        });
    }
};
