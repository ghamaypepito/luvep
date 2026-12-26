<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_equipment', function (Blueprint $table) {
            $table->unsignedBigInteger('hr_employee_id')->nullable()->change();
            $table->string('category', 32)->nullable();
            $table->string('serial_number', 100)->nullable();
            $table->json('details')->nullable();
        });

        Schema::create('hr_equipment_issuances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_equipment_id')->constrained('hr_equipment')->restrictOnDelete();
            $table->foreignId('hr_employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('asset_version');
            $table->unique(['hr_equipment_id', 'asset_version'], 'hr_equipment_issuance_version_unique');
            $table->string('status', 24)->default('pending');
            $table->unsignedInteger('revision')->default(1);
            $table->json('snapshot');
            $table->text('declaration');
            $table->text('consent');
            $table->text('concern')->nullable();
            $table->string('signature_method', 12)->nullable();
            $table->string('signed_name')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->longText('signed_pdf')->nullable();
            $table->timestamps();
            $table->index(['hr_employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_equipment_issuances');
        Schema::table('hr_equipment', fn (Blueprint $table) => $table->dropColumn(['category', 'serial_number', 'details']));
    }
};
