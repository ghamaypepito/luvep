<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('immigration_employers', function (Blueprint $table) {
            $table->timestamp('portal_requested_at')->nullable();
            $table->foreignId('portal_requested_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('immigration_employer_id')->nullable()->unique()
                ->constrained('immigration_employers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['immigration_employer_id']);
            $table->dropUnique(['immigration_employer_id']);
            $table->dropColumn('immigration_employer_id');
        });
        Schema::table('immigration_employers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('portal_requested_by');
            $table->dropColumn('portal_requested_at');
        });
    }
};
