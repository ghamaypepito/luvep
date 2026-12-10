<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pre_tenancy_forms', function (Blueprint $table) {
            $table->foreignId('renewal_move_out_id')->nullable()->constrained('accommodation_move_outs')->restrictOnDelete();
        });
        Schema::table('accommodation_move_outs', function (Blueprint $table) {
            $table->string('renewal_token_hash', 64)->nullable()->unique();
            $table->timestamp('renewal_token_expires_at')->nullable();
            $table->foreignId('renewal_form_id')->nullable()->constrained('pre_tenancy_forms')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('accommodation_move_outs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('renewal_form_id');
            $table->dropUnique(['renewal_token_hash']);
            $table->dropColumn(['renewal_token_hash', 'renewal_token_expires_at']);
        });
        Schema::table('pre_tenancy_forms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('renewal_move_out_id');
        });
    }
};
