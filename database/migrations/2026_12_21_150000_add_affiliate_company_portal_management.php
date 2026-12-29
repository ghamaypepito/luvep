<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_applications', function (Blueprint $table) {
            $table->timestamp('consented_at')->nullable()->change();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verification_deferred_at')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('affiliate_company_representative')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('affiliate_company_representative'));
        Schema::table('affiliate_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registered_by');
            $table->dropColumn('verification_deferred_at');
            // Staff-created records can legitimately have no recorded consent.
        });
    }
};
