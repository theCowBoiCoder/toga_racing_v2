<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('race_event_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_event_id')->constrained()->cascadeOnDelete();
            $table->string('discord_user_id', 32)->index();
            $table->string('discord_name', 120);
            // Could have answered when the poll closed. Roles change, so this cannot be worked out later.
            $table->boolean('was_eligible')->default(false);
            // Null until a manager says. Never inferred from availability or selection.
            $table->boolean('attended')->nullable();
            $table->string('attendance_by_discord_id', 32)->nullable();
            $table->string('attendance_by_name', 120)->nullable();
            $table->dateTime('attendance_at')->nullable();
            $table->timestamps();
            $table->unique(['race_event_id', 'discord_user_id']);
        });
        Schema::table('race_events', function (Blueprint $table) {
            $table->dateTime('eligibility_recorded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('race_event_participants');
        Schema::table('race_events', function (Blueprint $table) {
            $table->dropColumn('eligibility_recorded_at');
        });
    }
};
