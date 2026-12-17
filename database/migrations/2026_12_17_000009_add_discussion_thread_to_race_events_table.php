<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->dateTime('thread_requested_at')->nullable();
            $table->string('thread_channel_id', 32)->nullable();
            $table->string('thread_id', 32)->nullable()->unique();
            $table->dateTime('thread_archived_at')->nullable();
            $table->string('thread_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->dropUnique(['thread_id']);
            $table->dropColumn(['thread_requested_at', 'thread_channel_id', 'thread_id', 'thread_archived_at', 'thread_error']);
        });
    }
};
