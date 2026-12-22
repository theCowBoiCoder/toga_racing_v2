<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_event_entries', function (Blueprint $table) {
            // Text, because 7 and 07 are different race numbers.
            $table->string('number', 3)->nullable();
            $table->dateTime('channel_requested_at')->nullable();
            $table->string('channel_id', 32)->nullable()->unique();
            $table->string('channel_error', 500)->nullable();
            $table->unique(['race_event_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::table('race_event_entries', function (Blueprint $table) {
            $table->dropUnique(['race_event_id', 'number']);
            $table->dropUnique(['channel_id']);
            $table->dropColumn(['number', 'channel_requested_at', 'channel_id', 'channel_error']);
        });
    }
};
