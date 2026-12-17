<?php

namespace App\Services\TeamEvents;

/** Who performed an action. A null ID means the application itself (the scheduler). */
final readonly class Actor
{
    public function __construct(public ?string $discordId, public string $name) {}

    public static function system(): self
    {
        return new self(null, 'Scheduler');
    }
}
