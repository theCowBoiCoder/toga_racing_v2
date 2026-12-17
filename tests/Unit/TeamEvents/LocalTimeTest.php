<?php

namespace Tests\Unit\TeamEvents;

use App\Services\TeamEvents\LocalTime;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LocalTimeTest extends TestCase
{
    #[DataProvider('conversions')]
    public function test_it_converts_local_times_to_utc(string $local, string $zone, ?string $occurrence, string $utc): void
    {
        $this->assertSame($utc, LocalTime::toUtc($local, $zone, $occurrence)->format('Y-m-d H:i e'));
    }

    public static function conversions(): array
    {
        return [
            'UK winter' => ['2027-01-10 19:00', 'Europe/London', null, '2027-01-10 19:00 UTC'],
            'UK summer' => ['2027-07-10T19:00', 'Europe/London', null, '2027-07-10 18:00 UTC'],
            'first occurrence when clocks go back' => ['2026-10-25 01:30', 'Europe/London', 'first', '2026-10-25 00:30 UTC'],
            'second occurrence when clocks go back' => ['2026-10-25 01:30', 'Europe/London', 'second', '2026-10-25 01:30 UTC'],
            'an unneeded occurrence is ignored' => ['2027-07-10 19:00', 'Europe/London', 'second', '2027-07-10 18:00 UTC'],
            'just after the ambiguous hour' => ['2026-10-25 02:00', 'Europe/London', null, '2026-10-25 02:00 UTC'],
            'just after the missing hour' => ['2027-03-28 02:00', 'Europe/London', null, '2027-03-28 01:00 UTC'],
            'half-hour transition' => ['2027-04-04 01:45', 'Australia/Lord_Howe', 'second', '2027-04-03 15:15 UTC'],
            'US zone' => ['2027-03-14 03:00', 'America/New_York', null, '2027-03-14 07:00 UTC'],
        ];
    }

    #[DataProvider('rejections')]
    public function test_it_never_guesses(string $local, string $zone, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        LocalTime::toUtc($local, $zone);
    }

    public static function rejections(): array
    {
        return [
            'nonexistent' => ['2027-03-28 01:30', 'Europe/London', 'does not exist'],
            'ambiguous' => ['2026-10-25 01:30', 'Europe/London', 'happens twice'],
            'impossible date' => ['2027-02-30 12:00', 'Europe/London', 'not a valid date'],
            'nonsense' => ['next friday', 'Europe/London', 'not a valid date'],
            'unknown timezone' => ['2027-01-10 19:00', 'Mars/Olympus', 'valid timezone'],
        ];
    }

    public function test_it_names_the_occurrence_of_an_existing_instant(): void
    {
        $this->assertSame('first', LocalTime::occurrence(CarbonImmutable::parse('2026-10-25 00:30 UTC'), 'Europe/London'));
        $this->assertSame('second', LocalTime::occurrence(CarbonImmutable::parse('2026-10-25 01:30 UTC'), 'Europe/London'));
        $this->assertNull(LocalTime::occurrence(CarbonImmutable::parse('2026-10-25 12:00 UTC'), 'Europe/London'));
        $this->assertTrue(LocalTime::isAmbiguous('2026-10-25T01:30', 'Europe/London'));
        $this->assertFalse(LocalTime::isAmbiguous('', 'Europe/London'));
    }
}
