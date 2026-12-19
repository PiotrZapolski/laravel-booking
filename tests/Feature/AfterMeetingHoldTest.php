<?php

namespace Zapol\Booking\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/** hold_after_minutes: a private busy event that follows the booking around. */
class AfterMeetingHoldTest extends BookingFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('booking.event_types.consultation.hold_after_minutes', 30);
        config()->set('booking.event_types.consultation.hold_title', 'Wrap-up');
    }

    public function test_hold_is_created_moved_and_removed_with_the_booking(): void
    {
        $token = $this->book('2030-06-03T12:00:00+02:00')->assertStatus(201)->json('token');

        $this->assertCount(2, $this->calendar->events);
        $hold = $this->calendar->events['evt-2'];
        $this->assertSame('Wrap-up', $hold['summary']);
        $this->assertSame('2030-06-03T12:30:00+02:00', $hold['start']);
        $this->assertSame('2030-06-03T13:00:00+02:00', $hold['end']);
        $this->assertTrue($hold['private']);
        $this->assertSame([], $hold['attendees']);
        $this->assertFalse($this->calendar->events['evt-1']['private']);

        // The calendar reports the meeting and its hold as one busy block:
        // the booking may still move onto time it already takes.
        $this->calendar->busy = [[
            'start' => CarbonImmutable::parse('2030-06-03T12:00:00+02:00'),
            'end'   => CarbonImmutable::parse('2030-06-03T13:00:00+02:00'),
        ]];
        $this->postJson("/booking/api/bookings/{$token}/reschedule", ['slot' => '2030-06-03T12:30:00+02:00'])
            ->assertOk();
        $this->assertSame('2030-06-03T13:00:00+02:00', $this->calendar->events['evt-2']['start']);
        $this->assertSame('2030-06-03T13:30:00+02:00', $this->calendar->events['evt-2']['end']);

        $this->postJson("/booking/api/bookings/{$token}/cancel")->assertOk();
        $this->assertSame([], $this->calendar->events);
    }

    public function test_failed_hold_is_logged_and_the_booking_stands(): void
    {
        Log::spy();
        $this->calendar->failOnSummary = 'Wrap-up';

        $token = $this->book()->assertStatus(201)->json('token');

        $this->assertCount(1, $this->calendar->events);
        Log::shouldHaveReceived('warning')->once();

        $this->postJson("/booking/api/bookings/{$token}/reschedule", ['slot' => '2030-06-03T15:00:00+02:00'])
            ->assertOk();
        $this->postJson("/booking/api/bookings/{$token}/cancel")->assertOk();
    }
}
