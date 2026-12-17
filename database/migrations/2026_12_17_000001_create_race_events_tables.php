<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('race_events', function (Blueprint $table) {
            $table->id();
            $table->string('name', 180);
            $table->string('simulator', 40);
            $table->string('race_type', 20);
            $table->string('track', 160);
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->string('timezone', 64);
            $table->dateTime('response_deadline_at')->nullable();
            $table->unsignedSmallInteger('required_drivers')->nullable();
            $table->string('status', 20)->default('draft')->index();
            // Changes whenever existing poll controls must stop working.
            $table->unsignedInteger('poll_version')->default(1);
            $table->string('created_by_discord_id', 32);
            $table->string('created_by_discord_name', 120);
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();
        });

        // A slot is identified by its instant: moving a slot retires one row and
        // adds another, so a response can never drift onto a different time.
        Schema::create('race_event_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_event_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['race_event_id', 'starts_at']);
            $table->unique(['race_event_id', 'id']);
        });

        Schema::create('race_event_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['race_event_id', 'name']);
            $table->unique(['race_event_id', 'id']);
        });

        Schema::create('race_event_responses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('race_event_id');
            $table->unsignedBigInteger('race_event_slot_id');
            $table->string('discord_user_id', 32)->index();
            $table->string('discord_name', 120);
            $table->string('status', 20);
            // Milliseconds since the epoch at which the driver acted.
            $table->unsignedBigInteger('acted_at_ms');
            $table->dateTime('invalidated_at')->nullable();
            $table->timestamps();
            $table->unique(['race_event_slot_id', 'discord_user_id']);
            $table->unique(['race_event_id', 'id']);
            $table->foreign(['race_event_id', 'race_event_slot_id'], 'race_event_responses_slot_foreign')
                ->references(['race_event_id', 'id'])->on('race_event_slots')->cascadeOnDelete();
        });

        Schema::create('race_event_response_classes', function (Blueprint $table) {
            $table->unsignedBigInteger('race_event_id');
            $table->unsignedBigInteger('race_event_response_id');
            $table->unsignedBigInteger('race_event_class_id');
            $table->primary(['race_event_response_id', 'race_event_class_id']);
            $table->foreign(['race_event_id', 'race_event_response_id'], 'race_event_response_classes_response_foreign')
                ->references(['race_event_id', 'id'])->on('race_event_responses')->cascadeOnDelete();
            $table->foreign(['race_event_id', 'race_event_class_id'], 'race_event_response_classes_class_foreign')
                ->references(['race_event_id', 'id'])->on('race_event_classes')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('race_event_response_classes');
        Schema::dropIfExists('race_event_responses');
        Schema::dropIfExists('race_event_classes');
        Schema::dropIfExists('race_event_slots');
        Schema::dropIfExists('race_events');
    }
};
