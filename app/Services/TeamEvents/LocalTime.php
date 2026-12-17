<?php

namespace App\Services\TeamEvents;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Converts a wall-clock time typed by a person into one UTC instant. Times that
 * do not exist, or that happen twice when clocks go back, are never guessed.
 */
class LocalTime
{
    /** @param 'first'|'second'|null $occurrence which of the two instants an ambiguous time means */
    public static function toUtc(string $local, string $timezone, ?string $occurrence = null): CarbonImmutable
    {
        if (! self::isTimezone($timezone)) {
            throw new InvalidArgumentException('Choose a valid timezone.');
        }

        $wall = self::wallClock($local);
        if (! $wall) {
            throw new InvalidArgumentException('"'.$local.'" is not a valid date and time. Use YYYY-MM-DD HH:MM.');
        }

        $instants = self::instants($wall, new DateTimeZone($timezone));
        $label = $wall->format('Y-m-d H:i');

        if ($instants === []) {
            throw new InvalidArgumentException("{$label} does not exist in {$timezone} because the clocks go forward. Choose another time.");
        }

        if (count($instants) > 1 && ! in_array($occurrence, ['first', 'second'], true)) {
            throw new InvalidArgumentException("{$label} happens twice in {$timezone} because the clocks go back. Say whether you mean the first or second.");
        }

        return CarbonImmutable::createFromTimestamp(
            count($instants) > 1 && $occurrence === 'second' ? $instants[1] : $instants[0],
            'UTC',
        );
    }

    public static function isAmbiguous(?string $local, ?string $timezone): bool
    {
        $wall = self::wallClock((string) $local);

        return $wall && self::isTimezone((string) $timezone)
            && count(self::instants($wall, new DateTimeZone($timezone))) > 1;
    }

    /** Which occurrence an existing instant is, or null when its local time is unambiguous. */
    public static function occurrence(DateTimeInterface $instant, string $timezone): ?string
    {
        $zone = new DateTimeZone($timezone);
        $local = (new DateTimeImmutable('@'.$instant->getTimestamp()))->setTimezone($zone)->format('Y-m-d H:i');
        $instants = self::instants(self::wallClock($local), $zone);

        return count($instants) < 2 ? null : ($instants[0] === $instant->getTimestamp() ? 'first' : 'second');
    }

    private static function isTimezone(string $timezone): bool
    {
        return in_array($timezone, DateTimeZone::listIdentifiers(), true);
    }

    private static function wallClock(string $local): ?DateTimeImmutable
    {
        $local = str_replace('T', ' ', trim($local));
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new DateTimeZone('UTC'));

        return $wall && $wall->format('Y-m-d H:i') === $local ? $wall : null;
    }

    /** @return list<int> every UTC timestamp whose local wall clock reads $wall, earliest first */
    private static function instants(DateTimeImmutable $wall, DateTimeZone $zone): array
    {
        $target = $wall->getTimestamp();
        $offsets = array_unique(array_map(
            fn (int $nearby) => $zone->getOffset(new DateTimeImmutable('@'.$nearby)),
            [$target - 86400, $target + 86400],
        ));

        $instants = [];
        foreach ($offsets as $offset) {
            if ($zone->getOffset(new DateTimeImmutable('@'.($target - $offset))) === $offset) {
                $instants[] = $target - $offset;
            }
        }
        sort($instants);

        return $instants;
    }
}
