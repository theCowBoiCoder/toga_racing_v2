<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('race_event_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_event_id')->constrained()->cascadeOnDelete();
            $table->string('action', 40);
            $table->string('actor_discord_id', 32)->nullable();
            $table->string('actor_name', 120);
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        // One message to one driver. The key makes asking twice harmless.
        Schema::create('race_event_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_event_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('discord_user_id', 32);
            $table->string('dedupe_key', 150)->unique();
            $table->text('body');
            // Whether the event channel may be used when the driver does not accept direct messages.
            $table->boolean('may_use_channel')->default(false);
            $table->string('state', 20)->default('pending');
            $table->string('error', 500)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
            $table->index(['race_event_id', 'kind', 'discord_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('race_event_notices');
        Schema::dropIfExists('race_event_audits');
    }
};
