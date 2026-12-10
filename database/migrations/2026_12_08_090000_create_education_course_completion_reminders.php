<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('education_course_completion_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrolment_id')->constrained('school_workspace_records')->cascadeOnDelete();
            $table->date('ends_on');
            $table->string('recipient', 191);
            $table->timestamp('claimed_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unique(['enrolment_id', 'ends_on', 'recipient'], 'education_completion_reminder_delivery');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('education_course_completion_reminders');
    }
};