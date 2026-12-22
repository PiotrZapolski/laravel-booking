# Changelog

All notable changes to this package are listed here. Versions follow [Semantic Versioning](https://semver.org/).

## Unreleased

- The widget no longer changes height between steps. The month grid always has six weeks, the loading line is out of the flow (still the paragraph right after `.bw-grid`), and the card keeps the tallest height it has had at the current width, so the page below does not jump when going from date to times to form or when changing month. A new window width starts the measure over; an error or the final screen is never measured.
- `buffer_before_minutes` and `buffer_after_minutes` set the free time on each side of a booking separately; both fall back to `buffer_minutes`.
- `hold_after_minutes` (with `hold_title`) adds a private, busy event without attendees right after the meeting. It follows the booking on reschedule and cancel; a calendar error is logged and never blocks the booking. Calendar drivers get an optional `private` key in the `createEvent()` draft.
- Booking now re-checks the slot with `buffer_minutes` (the same test as the slot list) and the widget reloads times when a day is picked or a booking hits 409 (#9).
- Reschedule runs the same check (time held by the moved booking itself does not block it) and answers 409 `slot_no_longer_available`; the widget reloads times like for a new booking (#11).

## 1.0.1

### Fixed

- `persist_bookings` now does what the README says. In 1.0.0 the option was never read, so switching it on stored nothing. With the option on and the `booking_bookings` table migrated, a booking is written on create, its times are updated on reschedule, and its status becomes `cancelled` on cancel (#6).
- A failed write to the bookings table (no connection, table not migrated) is reported and never blocks the booking in the calendar or its emails.

### Unchanged

- `persist_bookings` stays `false` by default, and with it off the package runs no database queries. HTTP API, tokens, calendar drivers and the widget are untouched.

## 1.0.0

- First tagged release.
