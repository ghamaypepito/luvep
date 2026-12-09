<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $this->replaceMySqlConstraint($table, $rule);

                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($rule) {
                $blueprint->dropForeign(['property_id']);
                $blueprint->foreign('property_id')->references('id')->on('accommodation_properties')->onDelete($rule);
            });
        }
    }

    private function replaceMySqlConstraint(string $table, string $rule): void
    {
        $constraints = collect(Schema::getForeignKeys($table))->filter(fn (array $key) =>
            $key['columns'] === ['property_id']
            && $key['foreign_table'] === 'accommodation_properties'
            && $key['foreign_columns'] === ['id']
        );

        $grammar = DB::connection()->getQueryGrammar();
        $changes = $constraints->where('on_delete', '!=', $rule)
            ->map(fn (array $key) => 'DROP FOREIGN KEY '.$grammar->wrap($key['name']))
            ->all();

        if (! $constraints->contains('on_delete', $rule)) {
            $name = $grammar->wrap($table.'_property_id_'.$rule);
            $parent = $grammar->wrapTable('accommodation_properties');
            $changes[] = "ADD CONSTRAINT {$name} FOREIGN KEY (`property_id`) REFERENCES {$parent} (`id`) ON DELETE ".strtoupper($rule);
        }

        // One ALTER avoids both an unprotected interval and competing delete rules.
        if ($changes) {
            DB::statement('ALTER TABLE '.$grammar->wrapTable($table).' '.implode(', ', $changes));
        }
    }
};
