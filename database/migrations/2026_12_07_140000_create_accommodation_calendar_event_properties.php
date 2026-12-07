<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accommodation_calendar_event_properties', function (Blueprint $table) {
            $table->foreignId('calendar_event_id')->constrained('accommodation_calendar_events', indexName: 'acc_calendar_event_fk')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('accommodation_properties', indexName: 'acc_calendar_property_fk')->cascadeOnDelete();
            $table->primary(['calendar_event_id', 'property_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_calendar_event_properties');
    }
};
