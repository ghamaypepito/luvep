<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_task_workspace', function (Blueprint $table) {
            $table->string('key', 80)->primary();
            $table->longText('payload');
            $table->unsignedBigInteger('revision')->default(0);
        });
        DB::table('admin_task_workspace')->insert([
            'key' => 'tree',
            'payload' => json_encode([
                'luvep' => ['type' => 'company', 'name' => 'Luvep'],
                'inbox' => ['type' => 'project', 'name' => 'General', 'parent' => 'luvep'],
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_task_workspace');
    }
};
