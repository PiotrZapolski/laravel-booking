<?php

namespace Zapol\Booking\Tests\Unit;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zapol\Booking\Contracts\CalendarProvider;
use Zapol\Booking\Services\AvailabilityCalculator;

class AvailabilityCalculatorTest extends TestCase
{
    public function test_multiple_windows_per_day_produce_distinct_slot_groups(): void
    {
        $busy = $this->busyService([]);

        $calc = new AvailabilityCalculator($busy, [
            'organizer' => ['timezone' => 'Europe/Warsaw'],
            'event_types' => [
                'consultation' => [
                    'duration_minutes'  => 60,
                    'slot_step_minutes' => 60,
                    'buffer_minutes'    => 0,
                    'min_notice_hours'  => 0,
                    'max_advance_days'  => 9999,
                    'availability' => [
                        // Monday: three windows
                        1 => [['09:00', '12:00'], ['13:00', '15:00'], ['16:00', '18:00']],
                    ],
                ],
            ],
        ]);

        // Pick a Monday far in the future to bypass "now" thresholding
        $monday = CarbonImmutable::parse('2030-06-03', 'Europe/Warsaw')->startOfDay();
        $slots = $calc->slots('consultation', $monday, $monday->endOfDay());

        $times = array_map(fn ($s) => substr($s['start'], 11, 5), $slots);

        // 9-12 -> 09:00, 10:00, 11:00 (each fits 60 min within window)
        // 13-15 -> 13:00, 14:00
        // 16-18 -> 16:00, 17:00
        $this->assertSame(['09:00', '10:00', '11:00', '13:00', '14:00', '16:00', '17:00'], $times);
    }

    public function test_busy_intervals_remove_overlapping_slots(): void
    {
        $busy = $this->busyService([
            [
                'start' => CarbonImmutable::parse('2030-06-03 10:00:00', 'Europe/Warsaw'),
                'end'   => CarbonImmutable::parse('2030-06-03 11:30:00', 'Europe/Warsaw'),
            ],
        ]);

        $calc = new AvailabilityCalculator($busy, [
            'organizer' => ['timezone' => 'Europe/Warsaw'],
            'event_types' => [
                'consultation' => [
                    'duration_minutes'  => 60,
                    'slot_step_minutes' => 60,
                    'buffer_minutes'    => 0,
                    'min_notice_hours'  => 0,
                    'max_advance_days'  => 9999,
                    'availability' => [
                        1 => [['09:00', '13:00']],
                    ],
                ],
            ],
        ]);

        $day = CarbonImmutable::parse('2030-06-03', 'Europe/Warsaw');
        $slots = $calc->slots('consultation', $day->startOfDay(), $day->endOfDay());

        $times = array_map(fn ($s) => substr($s['start'], 11, 5), $slots);
        // 09:00 ok, 10:00 overlaps busy 10-11:30, 11:00 overlaps busy, 12:00 ok
        $this->assertSame(['09:00', '12:00'], $times);
    }

    public function test_min_notice_drops_slots_too_close_to_now(): void
    {
        $busy = $this->busyService([]);

        $calc = new AvailabilityCalculator($busy, [
            'organizer' => ['timezone' => 'Europe/Warsaw'],
            'event_types' => [
                'consultation' => [
                    'duration_minutes'  => 30,
                    'slot_step_minutes' => 30,
                    'buffer_minutes'    => 0,
                    'min_notice_hours'  => 48,
                    'max_advance_days'  => 365,
                    'availability' => [
                        1 => [['09:00', '17:00']],
                        2 => [['09:00', '17:00']],
                        3 => [['09:00', '17:00']],
                        4 => [['09:00', '17:00']],
                        5 => [['09:00', '17:00']],
                    ],
                ],
            ],
        ]);

        $from = CarbonImmutable::now('Europe/Warsaw');
        $to = $from->addHours(24);
        $slots = $calc->slots('consultation', $from, $to);
        // 48h notice + only 24h ahead requested -> zero slots
        $this->assertSame([], $slots);
    }

    /**
     * @return array<string,array{string,array<int,string>}>
     */
    public static function datesWithOverrides(): array
    {
        // All three are Mondays.
        return [
            'override replaces the weekday' => ['2030-06-03', ['09:00', '10:00']],
            'other days keep the weekly windows' => ['2030-06-10', ['14:00']],
            'empty override closes the day' => ['2030-06-17', []],
        ];
    }

    /**
     * @dataProvider datesWithOverrides
     *
     * @param array<int,string> $expected
     */
    #[DataProvider('datesWithOverrides')]
    public function test_date_override_takes_precedence_over_the_weekday(string $date, array $expected): void
    {
        $calc = new AvailabilityCalculator($this->busyService([]), [
            'organizer' => ['timezone' => 'Europe/Warsaw'],
            'event_types' => [
                'consultation' => [
                    'duration_minutes'  => 60,
                    'slot_step_minutes' => 60,
                    'max_advance_days'  => 9999,
                    'availability' => [
                        1 => [['14:00', '15:00']],
                    ],
                    'date_overrides' => [
                        '2030-06-03' => [['09:00', '11:00']],
                        '2030-06-17' => [],
                    ],
                ],
            ],
        ]);

        $day = CarbonImmutable::parse($date, 'Europe/Warsaw');
        $slots = $calc->slots('consultation', $day->startOfDay(), $day->endOfDay());

        $this->assertSame($expected, array_map(fn ($s) => substr($s['start'], 11, 5), $slots));
    }

    /**
     * Busy 12:00-12:30 inside an 11:00-14:00 window, 30 minute meetings.
     *
     * @return array<string,array{array<string,int>,array<int,string>}>
     */
    public static function buffers(): array
    {
        return [
            'no buffers' => [[], ['11:00', '11:30', '12:30', '13:00', '13:30']],
            'one value pads both sides' => [['buffer_minutes' => 30], ['11:00', '13:00', '13:30']],
            'only after the meeting' => [['buffer_after_minutes' => 30], ['11:00', '12:30', '13:00', '13:30']],
            'only before the meeting' => [['buffer_before_minutes' => 30], ['11:00', '11:30', '13:00', '13:30']],
            'one side overrides the shared value' => [
                ['buffer_minutes' => 30, 'buffer_before_minutes' => 0],
                ['11:00', '12:30', '13:00', '13:30'],
            ],
        ];
    }

    /**
     * @dataProvider buffers
     *
     * @param array<string,int> $buffers
     * @param array<int,string> $expected
     */
    #[DataProvider('buffers')]
    public function test_buffers_apply_to_their_side_in_the_slot_list_and_on_booking(array $buffers, array $expected): void
    {
        $type = $buffers + [
            'duration_minutes' => 30,
            'max_advance_days' => 9999,
            'availability'     => [1 => [['11:00', '14:00']]],
        ];
        $calc = new AvailabilityCalculator($this->busyService([[
            'start' => CarbonImmutable::parse('2030-06-03 12:00:00', 'Europe/Warsaw'),
            'end'   => CarbonImmutable::parse('2030-06-03 12:30:00', 'Europe/Warsaw'),
        ]]), [
            'organizer'   => ['timezone' => 'Europe/Warsaw'],
            'event_types' => ['consultation' => $type],
        ]);

        $day = CarbonImmutable::parse('2030-06-03', 'Europe/Warsaw');
        $slots = $calc->slots('consultation', $day->startOfDay(), $day->endOfDay());
        $this->assertSame($expected, array_map(fn ($s) => substr($s['start'], 11, 5), $slots));

        $bookable = array_filter(
            ['11:00', '11:30', '12:00', '12:30', '13:00', '13:30'],
            fn (string $time) => $calc->isFree($type, $day->setTimeFromTimeString($time)),
        );
        $this->assertSame($expected, array_values($bookable));
    }

    /**
     * @param array<int,array{start:CarbonImmutable,end:CarbonImmutable}> $intervals
     */
    private function busyService(array $intervals): CalendarProvider
    {
        return new class($intervals) implements CalendarProvider {
            public function __construct(private array $intervals) {}

            public function freeBusy(CarbonImmutable $from, CarbonImmutable $to): array
            {
                return $this->intervals;
            }

            public function createEvent(array $draft): array
            {
                return ['id' => 'evt', 'html_link' => null, 'meet_link' => null];
            }

            public function updateEventTime(string $eventId, CarbonImmutable $start, CarbonImmutable $end, string $timezone): void {}

            public function deleteEvent(string $eventId): void {}

            public function getEvent(string $eventId): ?array
            {
                return null;
            }

            public function supportedConferences(): array
            {
                return [];
            }
        };
    }
}
