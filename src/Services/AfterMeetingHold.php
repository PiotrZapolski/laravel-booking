<?php

namespace Zapol\Booking\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;
use Zapol\Booking\Contracts\CalendarProvider;

/**
 * The optional private, busy event right after a meeting (hold_after_minutes):
 * time the organiser keeps free for an overrun or for notes. It has no
 * attendees and no conference.
 *
 * The hold is a courtesy to the organiser, never a condition of the booking:
 * every failure here is logged and the booking stands.
 */
class AfterMeetingHold
{
    public function __construct(private CalendarProvider $calendar) {}

    /** @param array<string,mixed> $type */
    public static function minutes(array $type): int
    {
        return max(0, (int) ($type['hold_after_minutes'] ?? 0));
    }

    /**
     * @param array<string,mixed> $type
     * @return string|null Calendar event id of the hold, null when there is none.
     */
    public function create(array $type, CarbonImmutable $meetingEnd, string $timezone): ?string
    {
        $minutes = self::minutes($type);
        if ($minutes === 0) {
            return null;
        }

        try {
            $created = $this->calendar->createEvent([
                'summary'              => (string) ($type['hold_title'] ?? 'Hold after meeting'),
                'description'          => '',
                'start'                => $meetingEnd,
                'end'                  => $meetingEnd->addMinutes($minutes),
                'timezone'             => $timezone,
                'attendee'             => ['email' => '', 'name' => ''],
                'additional_attendees' => [],
                'conference'           => null,
                'location'             => null,
                'private'              => true,
            ]);
        } catch (Throwable $e) {
            $this->warn('create', $e);
            return null;
        }

        return $created['id'];
    }

    /** @param array<string,mixed> $type */
    public function move(array $type, ?string $holdId, CarbonImmutable $meetingEnd, string $timezone): void
    {
        $minutes = self::minutes($type);
        if ($minutes === 0) {
            // Switched off since the booking was made: do not move it, drop it.
            $this->release($holdId);
            return;
        }
        if ($holdId === null) {
            return;
        }

        try {
            $this->calendar->updateEventTime($holdId, $meetingEnd, $meetingEnd->addMinutes($minutes), $timezone);
        } catch (Throwable $e) {
            $this->warn('move', $e);
        }
    }

    public function release(?string $holdId): void
    {
        if ($holdId === null) {
            return;
        }

        try {
            $this->calendar->deleteEvent($holdId);
        } catch (Throwable $e) {
            $this->warn('delete', $e);
        }
    }

    private function warn(string $action, Throwable $e): void
    {
        Log::warning("Booking package: could not {$action} the hold after a meeting; the booking itself is unaffected.", [
            'error' => $e->getMessage(),
        ]);
    }
}
