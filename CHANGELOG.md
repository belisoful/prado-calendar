# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.2.0 - unreleased

### Added

- `TRecurrenceSet` finds the occurrences of events in a window of time, or the next ones, with
  limits on the work in `TRecurrenceLimits`. `TOccurrenceList::toRows()` prepares them for display.
- `TFreeBusyCalculator` works out busy time, and reads and writes `VFREEBUSY`.
- Time zones defined by a calendar file, and Windows time zone names.

### Fixed

- `TCalendarEvent::fromCalendar()` no longer fails on a `RECURRENCE-ID` that cannot be read.

## 0.1.0 - unreleased

### Added

- `TICalReader`, `TICalWriter` and `TICalSplitter` read and write iCalendar text, with `TICalLimits`
  on the input and a list of problems for what was left out.
- `TCalendarEvent` and `TCalendarBuilder` make events, changed occurrences and calendars.
- `TCalendarFeed` publishes the calendar of an `ICalendarSource` through `TFeedService`.
- `TRecurrenceRule` reads, checks, builds and writes recurrence rules. It does not expand them.
- `TVTimeZoneBuilder` writes the `VTIMEZONE` of any zone in the time zone database.
- `TCalendarModule` holds the product ID and default time zone of an application.
