<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('highlevel_access')->default(false);
            $table->string('highlevel_user_id')->nullable()->unique();
            $table->string('highlevel_sync_status')->nullable();
        });
        Schema::create('unified_crm_email_sends', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('lead_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('sender_name');
            $table->string('recipient');
            $table->string('subject');
            $table->text('body');
            $table->string('provider_id')->nullable()->unique();
            $table->string('status');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unified_crm_email_sends');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['highlevel_user_id']);
            $table->dropColumn(['highlevel_access', 'highlevel_user_id', 'highlevel_sync_status']);
        });
    }
};
