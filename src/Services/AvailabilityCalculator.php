<?php

namespace Zapol\Booking\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use InvalidArgumentException;
use Zapol\Booking\Contracts\CalendarProvider;

/**
 * Computes available booking slots = (configured weekly windows, or the
 * 'date_overrides' windows of a specific date) minus (busy intervals reported
 * by the active calendar driver), with notice, advance, buffer, and step
 * constraints applied.
 *
 * Which calendars count as busy is the driver's business, not ours.
 */
class AvailabilityCalculator
{
    public function __construct(
        private CalendarProvider $calendar,
        private array $config,
    ) {}

    /**
     * @return array<int,array{start:string,end:string}> ISO 8601 with offset, in organiser TZ.
     */
    public function slots(string $eventTypeSlug, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $eventType = $this->config['event_types'][$eventTypeSlug] ?? null;
        if (!$eventType) {
            throw new InvalidArgumentException("Unknown event type: {$eventTypeSlug}");
        }

        $tz = $this->config['organizer']['timezone'] ?? 'UTC';
        $duration = (int)($eventType['duration_minutes'] ?? 30);
        $step = (int)($eventType['slot_step_minutes'] ?? $duration);
        [$bufferBefore, $bufferAfter] = $this->buffers($eventType);
        $minNoticeHours = (int)($eventType['min_notice_hours'] ?? 0);
        $maxAdvanceDays = (int)($eventType['max_advance_days'] ?? 90);

        $from = $from->setTimezone($tz);
        $to = $to->setTimezone($tz);

        $earliest = CarbonImmutable::now($tz)->addHours($minNoticeHours);
        $latest = CarbonImmutable::now($tz)->addDays($maxAdvanceDays);

        $rangeFrom = $from->lessThan($earliest) ? $earliest : $from;
        $rangeTo = $to->greaterThan($latest) ? $latest : $to;

        if ($rangeFrom->greaterThanOrEqualTo($rangeTo)) {
            return [];
        }

        $candidates = $this->candidateSlots($eventType, $rangeFrom, $rangeTo, $duration, $step, $tz);
        if (empty($candidates)) {
            return [];
        }

        $busy = $this->calendar->freeBusy(
            $rangeFrom->subMinutes($bufferBefore),
            $rangeTo->addMinutes($duration + $bufferAfter),
        );

        $free = [];
        foreach ($candidates as $candidate) {
            $candStart = $candidate->subMinutes($bufferBefore);
            $candEnd = $candidate->addMinutes($duration + $bufferAfter);

            if ($this->overlapsAny($candStart, $candEnd, $busy)) {
                continue;
            }

            $free[] = [
                'start' => $candidate->toIso8601String(),
                'end'   => $candidate->addMinutes($duration)->toIso8601String(),
            ];
        }

        return $free;
    }

    /**
     * Whether a slot starting at $start is still bookable: the same busy test
     * slots() applies, so [start - buffer before, end + buffer after] must not
     * overlap any busy interval. Used by the booking write path as a race-condition guard.
     *
     * $ignore is the booking's own current interval when rescheduling: time
     * the moved booking already holds does not block its new slot.
     *
     * @param array<string,mixed> $eventType resolved event type config
     * @param array{start:CarbonImmutable,end:CarbonImmutable}|null $ignore
     */
    public function isFree(array $eventType, CarbonImmutable $start, ?array $ignore = null): bool
    {
        $duration = (int)($eventType['duration_minutes'] ?? 30);
        [$bufferBefore, $bufferAfter] = $this->buffers($eventType);

        $windowStart = $start->subMinutes($bufferBefore);
        $windowEnd = $start->addMinutes($duration + $bufferAfter);

        $busy = $this->calendar->freeBusy($windowStart, $windowEnd);
        if ($ignore !== null) {
            $busy = $this->subtract($busy, $ignore['start'], $ignore['end']);
        }

        return !$this->overlapsAny($windowStart, $windowEnd, $busy);
    }

    /**
     * Free minutes required before and after a meeting. buffer_minutes sets
     * both sides; buffer_before_minutes / buffer_after_minutes override one.
     *
     * @param array<string,mixed> $eventType
     * @return array{int,int}
     */
    private function buffers(array $eventType): array
    {
        $both = $eventType['buffer_minutes'] ?? 0;

        return [
            (int) ($eventType['buffer_before_minutes'] ?? $both),
            (int) ($eventType['buffer_after_minutes'] ?? $both),
        ];
    }

    /**
     * Cut [$from, $to] out of each busy interval. Free/busy APIs merge
     * touching events into one block, so dropping an exact match is not enough.
     *
     * @param array<int,array{start:CarbonImmutable,end:CarbonImmutable}> $intervals
     * @return array<int,array{start:CarbonImmutable,end:CarbonImmutable}>
     */
    private function subtract(array $intervals, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        foreach ($intervals as $busy) {
            if ($busy['end']->lessThanOrEqualTo($from) || $busy['start']->greaterThanOrEqualTo($to)) {
                $out[] = $busy;
                continue;
            }
            if ($busy['start']->lessThan($from)) {
                $out[] = ['start' => $busy['start'], 'end' => $from];
            }
            if ($busy['end']->greaterThan($to)) {
                $out[] = ['start' => $to, 'end' => $busy['end']];
            }
        }
        return $out;
    }

    /**
     * @return array<int,CarbonImmutable>
     */
    private function candidateSlots(
        array $eventType,
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $duration,
        int $step,
        string $tz,
    ): array {
        $availability = $eventType['availability'] ?? [];
        $overrides = $eventType['date_overrides'] ?? [];
        $slots = [];

        $day = $from->startOfDay();
        $end = $to->endOfDay();

        while ($day->lessThanOrEqualTo($end)) {
            $weekday = (int) $day->isoWeekday(); // 1..7
            // A date override replaces the weekday's windows; [] closes the day.
            $windows = $overrides[$day->format('Y-m-d')] ?? $availability[$weekday] ?? [];

            foreach ($windows as $window) {
                if (!is_array($window) || count($window) !== 2) {
                    continue;
                }
                [$startHM, $endHM] = $window;
                $winStart = $this->applyTime($day, $startHM, $tz);
                $winEnd = $this->applyTime($day, $endHM, $tz);
                if (!$winStart || !$winEnd || $winEnd->lessThanOrEqualTo($winStart)) {
                    continue;
                }

                $cursor = $winStart;
                $stepInterval = CarbonInterval::minutes($step);
                while ($cursor->copy()->addMinutes($duration)->lessThanOrEqualTo($winEnd)) {
                    if ($cursor->greaterThanOrEqualTo($from) && $cursor->lessThanOrEqualTo($to)) {
                        $slots[] = $cursor;
                    }
                    $cursor = $cursor->add($stepInterval);
                }
            }

            $day = $day->addDay();
        }

        return $slots;
    }

    private function applyTime(CarbonImmutable $day, string $hm, string $tz): ?CarbonImmutable
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $hm, $m)) {
            return null;
        }
        return $day->setTimezone($tz)->setTime((int)$m[1], (int)$m[2], 0);
    }

    /**
     * @param array<int,array{start:CarbonImmutable,end:CarbonImmutable}> $intervals
     */
    private function overlapsAny(CarbonImmutable $start, CarbonImmutable $end, array $intervals): bool
    {
        foreach ($intervals as $busy) {
            if ($start->lessThan($busy['end']) && $end->greaterThan($busy['start'])) {
                return true;
            }
        }
        return false;
    }
}
