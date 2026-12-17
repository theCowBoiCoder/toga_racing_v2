<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            // The Discord message is out of date while synced_version is behind content_version.
            $table->unsignedInteger('content_version')->default(0);
            $table->unsignedInteger('synced_version')->default(0);
            $table->string('sync_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('race_events', function (Blueprint $table) {
            $table->dropColumn(['content_version', 'synced_version', 'sync_error']);
        });
    }
};
