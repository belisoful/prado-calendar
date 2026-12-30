# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.5.0 - unreleased

### Added

- `TCalendarReminderTask` finds the reminders that are due, once each with any number of cron
  processes. `TCalendarModule` raises `OnReminderDue` and then the global event `fxNotify`.
- `TCalendarInfo::setReminders()` and the `<reminders>` element.
- `TCalendarReplyTask` reads the answers of mail programs from a mailbox. `ReplyAddress` gives each
  attendee an address with a secret; other answers raise `OnReplyHeld`, and
  `TCalendarModule::applyReply()` saves one that the organizer confirms.
- `ICalendarStore` keeps reminders. A store of an application needs `findObjectsToRemind()`,
  `saveReminders()`, `findReminders()`, `claimReminder()` and `deleteReminder()`.

### Changed

- The tables `calendar`, `calendar_object` and `calendar_invitation` have new columns, which are not
  added to existing tables. Databases made by an unreleased version have to be made again.

## 0.4.0 - unreleased

### Added

- `TCalendarModule::sendInvitations()` and `cancelInvitations()` tell attendees by email what is new
  for them, with `TEmailInvitationTransport` and `pradosoft/prado-email`.
- Reply links, answered on the page of `TInvitationReplyService`, and `OnInvitationReplied`.
- `TCalendarEvent::getAttendeeStatus()` and `readAddress()`.
- `ICalendarStore` keeps invitations. A store of an application needs `saveInvitation()`,
  `getInvitation()` and `getInvitations()`.

### Changed

- `TCalendarModule::saveEvent()` raises the SEQUENCE of an event with an organizer when its times,
  status or attendees change as RFC 5546 describes, and keeps the answers of attendees.

## 0.3.0 - unreleased

### Added

- `TDbCalendarStore` keeps calendars in SQLite, MySQL or PostgreSQL; `TMemoryCalendarStore` until
  the request ends.
- `TCalendarModule` saves, finds, imports and exports events of stored calendars, checks
  permissions, and raises `OnObjectSaving`, `OnObjectSaved` and `OnObjectDeleted`.
- Private feed links, whole or with busy times only, that can be revoked.
- The `calendar/reindex` command of prado-cli.
- `TOccurrence::getCalendarID()`, and `calendar_id` in the rows of `TOccurrenceList::toRows()`.

### Changed

- `TCalendarFeed::reduce()` is now the public and static `reduceEvent()`.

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
