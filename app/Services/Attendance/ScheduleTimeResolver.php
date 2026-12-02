<?php

namespace App\Services\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class ScheduleTimeResolver
{
    public function isValidIanaTimezone(string $timezone): bool
    {
        return in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }

    public function localDateTimeToUtc(string $date, string $time, string $timezone): DateTimeImmutable
    {
        if (! $this->isValidIanaTimezone($timezone)) {
            throw new InvalidArgumentException('A valid IANA timezone is required.');
        }

        $wallTime = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $date.' '.substr($time, 0, 5).':00',
            new DateTimeZone('UTC'),
        );
        if ($wallTime === false) {
            throw new InvalidArgumentException('The local schedule date or time is invalid.');
        }

        $zone = new DateTimeZone($timezone);
        $wallTimestamp = $wallTime->getTimestamp();
        $transitions = $zone->getTransitions($wallTimestamp - 172800, $wallTimestamp + 172800);
        if ($transitions === false) {
            throw new InvalidArgumentException('The timezone does not provide transition data.');
        }

        $offsets = array_values(array_unique(array_map(
            fn (array $transition): int => (int) $transition['offset'],
            $transitions,
        )));
        $matchingInstants = [];
        foreach ($offsets as $offset) {
            $timestamp = $wallTimestamp - $offset;
            $local = (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone);
            if ($local->format('Y-m-d H:i:s') === $wallTime->format('Y-m-d H:i:s')) {
                $matchingInstants[] = $timestamp;
            }
        }

        if ($matchingInstants !== []) {
            sort($matchingInstants, SORT_NUMERIC);

            return (new DateTimeImmutable('@'.$matchingInstants[0]))->setTimezone(new DateTimeZone('UTC'));
        }

        for ($index = 1; $index < count($transitions); $index++) {
            $transition = $transitions[$index];
            $previousOffset = (int) $transitions[$index - 1]['offset'];
            $nextOffset = (int) $transition['offset'];
            if ($nextOffset <= $previousOffset) {
                continue;
            }

            $transitionTimestamp = (int) $transition['ts'];
            $gapStart = $transitionTimestamp + $previousOffset;
            $gapEnd = $transitionTimestamp + $nextOffset;
            if ($wallTimestamp >= $gapStart && $wallTimestamp < $gapEnd) {
                return (new DateTimeImmutable('@'.$transitionTimestamp))
                    ->setTimezone(new DateTimeZone('UTC'));
            }
        }

        throw new InvalidArgumentException('The local schedule time cannot be resolved in the timezone.');
    }
}
