<?php

namespace Zapol\Booking\Tests\Feature;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Reschedule must apply the same busy test as a new booking (buffer
 * included), while the moved booking's own time never blocks it (#11).
 */
class RescheduleAvailabilityTest extends BookingFlowTestCase
{
    /** @return array<string,array{string,int}> */
    public static function slots(): array
    {
        return [
            'onto a busy event'           => ['2030-06-03T12:00:00+02:00', 409],
            'inside buffer of busy event' => ['2030-06-03T12:30:00+02:00', 409],
            'free slot'                   => ['2030-06-03T14:00:00+02:00', 200],
            'overlapping only itself'     => ['2030-06-03T10:15:00+02:00', 200],
        ];
    }

    /**
     * @dataProvider slots
     */
    #[DataProvider('slots')]
    public function test_reschedule_checks_new_slot(string $slot, int $status): void
    {
        config()->set('booking.event_types.consultation.buffer_minutes', 30);
        $token = $this->book('2030-06-03T10:00:00+02:00')->assertStatus(201)->json('token');

        // The calendar now reports the booking itself and another event as busy.
        $this->calendar->busy = [
            [
                'start' => CarbonImmutable::parse('2030-06-03T10:00:00+02:00'),
                'end'   => CarbonImmutable::parse('2030-06-03T10:30:00+02:00'),
            ],
            [
                'start' => CarbonImmutable::parse('2030-06-03T12:00:00+02:00'),
                'end'   => CarbonImmutable::parse('2030-06-03T12:30:00+02:00'),
            ],
        ];

        $response = $this->postJson("/booking/api/bookings/{$token}/reschedule", ['slot' => $slot])
            ->assertStatus($status);

        $event = $this->calendar->events['evt-1'];
        if ($status === 409) {
            $response->assertJson(['error' => 'slot_no_longer_available']);
            $this->assertSame('2030-06-03T10:00:00+02:00', $event['start']);
        } else {
            $response->assertJson(['ok' => true]);
            $this->assertSame($slot, $event['start']);
        }
    }
}
