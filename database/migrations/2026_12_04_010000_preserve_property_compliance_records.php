<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'property_healthy_homes_documents',
        'property_safety_records',
        'property_document_reviews',
    ];

    public function up(): void
    {
        $this->setDeleteRule('restrict');
    }

    public function down(): void
    {
        $this->setDeleteRule('cascade');
    }

    private function setDeleteRule(string $rule): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($rule) {
                $blueprint->dropForeign(['property_id']);
                $blueprint->foreign('property_id')->references('id')->on('accommodation_properties')->onDelete($rule);
            });
        }
    }
};
