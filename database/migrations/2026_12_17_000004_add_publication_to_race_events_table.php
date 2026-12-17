<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->string('publish_state', 20)->nullable();
            $table->string('publish_error', 500)->nullable();
            $table->string('discord_guild_id', 32)->nullable();
            $table->string('discord_message_id', 32)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->dropUnique(['discord_message_id']);
            $table->dropColumn(['publish_state', 'publish_error', 'discord_guild_id', 'discord_message_id']);
        });
    }
};
