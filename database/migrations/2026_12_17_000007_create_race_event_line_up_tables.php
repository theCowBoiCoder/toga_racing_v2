<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->foreignId('confirmed_slot_id')->nullable()->constrained('race_event_slots')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            // Stops two managers overwriting each other's line-up.
            $table->unsignedInteger('line_up_version')->default(1);
        });

        Schema::create('race_event_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_event_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('race_event_class_id');
            $table->string('name', 80);
            $table->string('car', 120)->nullable();
            $table->timestamps();
            $table->unique(['race_event_id', 'name']);
            $table->unique(['race_event_id', 'id']);
            $table->foreign(['race_event_id', 'race_event_class_id'], 'race_event_entries_class_foreign')
                ->references(['race_event_id', 'id'])->on('race_event_classes')->cascadeOnDelete();
        });

        // One row per driver per event, so nobody can be in two cars. Rows are kept after a driver leaves.
        Schema::create('race_event_selections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_event_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('race_event_entry_id')->nullable();
            $table->string('discord_user_id', 32);
            $table->string('discord_name', 120);
            $table->string('role', 20);
            $table->string('override_reason', 300)->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->dateTime('withdrawn_at')->nullable();
            $table->dateTime('removed_at')->nullable();
            $table->timestamps();
            $table->unique(['race_event_id', 'discord_user_id']);
            $table->foreign(['race_event_id', 'race_event_entry_id'], 'race_event_selections_entry_foreign')
                ->references(['race_event_id', 'id'])->on('race_event_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('race_event_selections');
        Schema::dropIfExists('race_event_entries');
        Schema::table('race_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('confirmed_slot_id');
            $table->dropColumn(['confirmed_at', 'line_up_version']);
        });
    }
};
