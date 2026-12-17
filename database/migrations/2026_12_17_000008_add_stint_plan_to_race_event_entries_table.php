<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_event_entries', function (Blueprint $table) {
            $table->foreignId('stint_plan_id')->nullable()->unique()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('race_event_entries', function (Blueprint $table) {
            $table->dropForeign(['stint_plan_id']);
            $table->dropUnique(['stint_plan_id']);
            $table->dropColumn('stint_plan_id');
        });
    }
};
