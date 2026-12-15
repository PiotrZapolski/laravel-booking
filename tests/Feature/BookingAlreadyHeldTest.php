<?php

namespace Zapol\Booking\Tests\Feature;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The reschedule/cancel link must not touch a meeting that has already
 * started or taken place; a future meeting works as before.
 */
class BookingAlreadyHeldTest extends BookingFlowTestCase
{
    /** @return array<string,array{string,string,string,int}> */
    public static function cases(): array
    {
        return [
            'page, held'          => ['get', '/booking/reschedule/%s', '2030-06-03T10:15:00+02:00', 410],
            'page, future'        => ['get', '/booking/reschedule/%s', '2030-06-01T09:00:00+02:00', 200],
            'show, held'          => ['get', '', '2030-06-03T10:15:00+02:00', 410],
            'show, future'        => ['get', '', '2030-06-01T09:00:00+02:00', 200],
            'reschedule, held'    => ['post', '/reschedule', '2030-06-03T11:00:00+02:00', 410],
            'reschedule, future'  => ['post', '/reschedule', '2030-06-01T09:00:00+02:00', 200],
            'cancel, held'        => ['post', '/cancel', '2030-06-04T09:00:00+02:00', 410],
            'cancel, future'      => ['post', '/cancel', '2030-06-01T09:00:00+02:00', 200],
        ];
    }

    #[DataProvider('cases')]
    public function test_link_of_held_meeting_is_gone(string $method, string $suffix, string $now, int $status): void
    {
        $token = $this->book('2030-06-03T10:00:00+02:00')->assertStatus(201)->json('token');
        $before = $this->calendar->events['evt-1'];

        CarbonImmutable::setTestNow(CarbonImmutable::parse($now));
        $url = str_contains($suffix, '%s') ? sprintf($suffix, $token) : "/booking/api/bookings/{$token}{$suffix}";
        $response = $method === 'get'
            ? $this->getJson($url)
            : $this->postJson($url, ['slot' => '2030-06-10T14:00:00+02:00']);
        CarbonImmutable::setTestNow();

        $response->assertStatus($status);
        if ($status === 410) {
            if (str_contains($suffix, '%s')) {
                $response->assertSee('This meeting has already taken place.');
            } else {
                $response->assertJson(['error' => 'booking_already_held']);
            }
            $this->assertSame($before, $this->calendar->events['evt-1']);
        }
    }
}
