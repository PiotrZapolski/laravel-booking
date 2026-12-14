<?php

namespace Zapol\Booking\Tests\Feature;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The booking write path must apply buffer_minutes exactly like the slot
 * list does, so a stale widget cannot book right next to a busy event (#9).
 */
class BookingBufferTest extends BookingFlowTestCase
{
    /** @return array<string,array{string,int}> */
    public static function slots(): array
    {
        return [
            'inside buffer after busy event' => ['2030-06-03T12:30:00+02:00', 409],
            'clear of buffer'                => ['2030-06-03T13:00:00+02:00', 201],
        ];
    }

    /**
     * @dataProvider slots
     */
    #[DataProvider('slots')]
    public function test_booking_respects_buffer_minutes(string $slot, int $status): void
    {
        config()->set('booking.event_types.consultation.buffer_minutes', 30);
        $this->calendar->busy = [[
            'start' => CarbonImmutable::parse('2030-06-03T12:00:00+02:00'),
            'end'   => CarbonImmutable::parse('2030-06-03T12:30:00+02:00'),
        ]];

        $response = $this->book($slot)->assertStatus($status);

        if ($status === 409) {
            $response->assertJson(['error' => 'slot_no_longer_available']);
            $this->assertSame([], $this->calendar->events);
        } else {
            $this->assertCount(1, $this->calendar->events);
        }
    }
}
