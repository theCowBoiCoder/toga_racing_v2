<?php

namespace App\Enums;

enum Availability: string
{
    case Available = 'available';
    case Maybe = 'maybe';
    case Unavailable = 'unavailable';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function emoji(): string
    {
        return match ($this) {
            self::Available => '✅',
            self::Maybe => '🤔',
            self::Unavailable => '❌',
        };
    }
}
