<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accommodation_email_messages', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 8);
            $table->string('message_id');
            $table->string('provider_message_id')->nullable()->index();
            $table->string('record_type', 24)->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('address');
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            $table->string('review_reason', 80)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();
            $table->unique(['direction', 'message_id']);
            $table->index(['record_type', 'record_id', 'occurred_at'], 'accommodation_mail_record_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_email_messages');
    }
};
