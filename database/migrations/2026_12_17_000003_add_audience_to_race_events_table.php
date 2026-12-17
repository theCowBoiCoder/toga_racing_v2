<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->string('discord_channel_id', 32)->nullable()->after('status');
            // Null means every configured driver role may respond.
            $table->string('audience_role_id', 32)->nullable()->after('discord_channel_id');
        });
    }

    public function down(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->dropColumn(['discord_channel_id', 'audience_role_id']);
        });
    }
};
