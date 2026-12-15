<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accommodation_move_outs', function (Blueprint $table) {
            $table->unsignedInteger('pathway_sequence')->default(0);
            $table->string('pathway_stage', 32)->nullable();
            $table->unique(['tenant_id', 'agreement_ends_on', 'pathway_sequence'], 'accommodation_pathway_term_sequence_unique');
        });

        Schema::table('accommodation_move_outs', function (Blueprint $table) {
            $table->dropUnique('accommodation_move_out_term_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('accommodation_move_outs')->whereNotNull('tenant_id')
            ->groupBy('tenant_id', 'agreement_ends_on')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('The old schema cannot retain multiple pathway history records for an agreement term.');
        }

        Schema::table('accommodation_move_outs', function (Blueprint $table) {
            $table->unique(['tenant_id', 'agreement_ends_on'], 'accommodation_move_out_term_unique');
        });

        Schema::table('accommodation_move_outs', function (Blueprint $table) {
            $table->dropUnique('accommodation_pathway_term_sequence_unique');
            $table->dropColumn(['pathway_sequence', 'pathway_stage']);
        });
    }
};
