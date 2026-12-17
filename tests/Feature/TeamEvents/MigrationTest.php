<?php

namespace Tests\Feature\TeamEvents;

use App\Models\StintPlan;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_the_migrations_reverse_without_touching_other_records(): void
    {
        StintPlan::create(['token' => fake()->uuid(), 'plan' => ['event' => 'Keep me']]);
        $before = Schema::getColumnListing('stint_plans');

        $this->artisan('migrate:rollback', ['--step' => count(glob(database_path('migrations/2026_12_17_*')))])->assertSuccessful();
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $this->assertDoesNotMatchRegularExpression('/^race_event|interaction_receipts/', $table);
        }
        $this->assertDatabaseCount('stint_plans', 1);

        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('race_event_response_classes'));
        $this->assertSame($before, Schema::getColumnListing('stint_plans'));
        $this->assertDatabaseCount('stint_plans', 1);
    }
}
