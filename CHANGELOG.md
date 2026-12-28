# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `TICalReader`, `TICalWriter` and `TICalSplitter` read and write iCalendar text, with `TICalLimits`
  on the input and a list of problems for what was left out.
- `TCalendarEvent` and `TCalendarBuilder` make events, changed occurrences and calendars.
- `TCalendarFeed` publishes the calendar of an `ICalendarSource` through `TFeedService`.
- `TRecurrenceRule` reads, checks, builds and writes recurrence rules. It does not expand them.
- `TVTimeZoneBuilder` writes the `VTIMEZONE` of any zone in the time zone database.
- `TCalendarModule` holds the product ID and default time zone of an application.
