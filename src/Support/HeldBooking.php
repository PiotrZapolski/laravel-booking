<?php

namespace Zapol\Booking\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * A meeting that has started (or is over) is history: its link must not
 * move or delete it, although the token stays valid for weeks.
 */
final class HeldBooking
{
    public const ERROR = 'booking_already_held';

    /** @param array<string,mixed>|null $event */
    public static function started(?array $event): bool
    {
        if (empty($event['start'])) {
            return false;
        }

        try {
            return !CarbonImmutable::parse($event['start'])->isFuture();
        } catch (Throwable $e) {
            return false;
        }
    }
}
