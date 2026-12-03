<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('immigration_employers', function (Blueprint $table) {
            $table->string('priority', 12)->nullable();
            $table->foreignId('referred_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('update_summary')->nullable();
            $table->timestamp('archived_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('immigration_employers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referred_to');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropIndex(['archived_at']);
            $table->dropColumn(['priority', 'update_summary', 'archived_at']);
        });
    }
};
