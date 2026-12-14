<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'immigration_employer_document_drafts' => ['employer_id', 'kind'],
        'immigration_employer_engagements' => ['employer_id'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($name, $columns) {
                $table->dropForeign(['job_check_id']);
                $table->foreignId('job_check_id')->nullable()->change();
                $table->foreign('job_check_id')->references('id')->on('immigration_job_checks')->cascadeOnDelete();
                $table->foreignId('employer_id')->nullable()->constrained('immigration_employers')->cascadeOnDelete();
                $table->unique($columns, $name.'_employer_scope_unique');
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $name) {
            if (DB::table($name)->whereNotNull('employer_id')->exists()) {
                throw new RuntimeException('Employer-level documents exist and must be preserved.');
            }
        }

        foreach (array_keys(self::TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropUnique($name.'_employer_scope_unique');
                $table->dropConstrainedForeignId('employer_id');
                $table->dropForeign(['job_check_id']);
                $table->foreignId('job_check_id')->nullable(false)->change();
                $table->foreign('job_check_id')->references('id')->on('immigration_job_checks')->cascadeOnDelete();
            });
        }
    }
};
