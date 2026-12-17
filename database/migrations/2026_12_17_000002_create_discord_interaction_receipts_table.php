<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discord_interaction_receipts', function (Blueprint $table) {
            $table->string('interaction_id', 32)->primary();
            $table->dateTime('received_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discord_interaction_receipts');
    }
};
