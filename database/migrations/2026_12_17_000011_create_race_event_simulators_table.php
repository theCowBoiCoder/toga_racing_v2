<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Empty until a manager first saves the simulators page; until then the .env lists apply.
        Schema::create('race_event_simulators', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            // The name it was added under, which features built for one simulator recognise after a rename.
            $table->string('original_name', 40);
            $table->string('discord_channel_id', 32)->nullable();
            $table->string('driver_role_id', 32)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('updated_by_discord_id', 32)->nullable();
            $table->string('updated_by_name', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('race_event_simulators');
    }
};
