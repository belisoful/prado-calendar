# prado-calendar: plan

Package `belisoful/prado-calendar`, namespace `Belisoful\Prado\Util\Calendar\`, PHP 8.2+, PRADO 4.4, BSD-3-Clause.
Status, 2026-12-29: phases 1 to 5 are written and their automated checks pass. A feed (phase 1), an invitation (phase 4) and a mailed answer (phase 5) have not been tried with Google Calendar, Apple Calendar and Outlook, which section 13 requires.

RFC statements were read from rfc-editor.org, including the verified errata. Statements about other packages come from reading their working trees. Statements marked *measured* come from scripts run on PHP 8.2.36 with timezone data 2024.2. Limits and speed figures for our own code are proposals until it exists.

## 1. Main decisions

| Question | Decision |
|---|---|
| Wrap a library or write one? | **Write our own**, with no runtime dependency beyond PRADO. Use `rlanvin/php-rrule` (MIT) in `require-dev` only, to cross-check results. Section 3 has the evidence. |
| CalDAV | **Its own package**, `belisoful/prado-caldav`, later. It extends `prado-webdav` classes, which would force that dependency on every calendar user. Section 11. |
| Month grid | Belongs to the framework's `TCalendarView` (pradosoft/prado#1403). This package supplies the rows. Section 10. |
| First release | Reading, writing and publishing `.ics`. No database and no recurrence expansion: a feed sends the rule and the subscriber expands it. |
| Expansion | Computed when queried, over a bounded window. Occurrences are not stored as rows. |
| Stored form | The original iCalendar text is kept byte for byte, with indexed columns beside it. |
| Email, notifications, queue | Optional. The package works without them. |

## 2. Scope

In scope, across all phases:

- Read and write iCalendar (RFC 5545), with RFC 7986 properties and RFC 6868 parameter encoding. Unknown properties, parameters and components survive.
- Recurrence: `RRULE`, `RDATE` (including periods), `EXDATE`, `RECURRENCE-ID` overrides, `RANGE=THISANDFUTURE`.
- Time zones: IANA names, embedded `VTIMEZONE`, Windows names, floating and all-day values.
- An event store with range queries, import, subscribe feeds and free/busy.
- Invitations: outgoing `REQUEST` and `CANCEL`; incoming `REPLY`.
- Reminders, handed to the application or to `prado-notifications`.

Out of scope:

- Payments, an auth package and migrations, as for the whole group.
- CalDAV here (separate package), and CardDAV anywhere.
- Calendar user interface.
- `EXRULE` expansion. RFC 5545 dropped it; the property is kept and reported.
- Non-Gregorian rules (RFC 7529 `RSCALE`). A rule with `RSCALE` is kept and reported, not expanded.
- Task handling. `VTODO` and `VJOURNAL` are read, kept and written, not queried. RFC 10051 (October 2026) has just redefined much of `VTODO`; wait for demand.
- jCal and xCal, `VAVAILABILITY`, and room booking.
- S/MIME. RFC 6047 requires it of a compliant iMIP implementation, so we will say "iMIP message format, without S/MIME" and not claim full compliance.
- Using `TTimeScheduler` for events. It runs cron schedules, and its rules differ: it skips a time in the daylight-saving gap, where RFC 5545 moves it.

## 3. Existing libraries

Read and run on 2026-12-23.

| Library | Licence, version | Runtime needs | Finding |
|---|---|---|---|
| `sabre/vobject` | BSD-3, 5.0.0 (July 2026) | `sabre/xml`, `sabre/uri` | Maintained and the most widely used complete one. Wrong or missing recurrence results, below. |
| `rlanvin/php-rrule` | MIT, 3.0.0 (July 2026) | none | Rules only. Correct in every valid case tried. Not built for range queries or hostile rules. |
| `craigk5n/php-icalendar-core` | MIT, 1.2.1 (October 2026) | none | 225 downloads a month, 2 stars. Ignored `BYHOUR` in a weekly rule and hung on a rule that never matches. |
| `simshaun/recurr` | MIT, 6.0.0 | PHP 8.4, `doctrine/collections` | PHP version too high. Not run. |
| `eluceo/ical`, `spatie/icalendar-generator` | MIT | PHP 8.4 | PHP version too high. Not run. |
| `johngrogg/ics-parser` | MIT, 3.6.0 | none | Not run. |
| `kigkonsult/icalcreator` | LGPL-3.0-or-later, 2.41.92 (January 2025) | five PHP extensions | Different licence from the PRADO family. Not run. |

*Measured* on vobject at commit `07b55f4`:

| Input | Result | Correct |
|---|---|---|
| `RRULE` with `RDATE` | the rule is dropped, only the `RDATE` remains | both |
| `RANGE=THISANDFUTURE` | applies to one occurrence | applies to all later ones |
| Custom `VTIMEZONE` at +03:45 | silently read in PHP's default zone (tried with UTC and New York) | +03:45 |
| `FREQ=MINUTELY` | repeats the start time forever | every minute |
| `FREQ=WEEKLY;BYHOUR=9,10` | every day | once a week |
| `FREQ=YEARLY;BYYEARDAY=366` | 1 January in ordinary years | leap years only |
| `FREQ=YEARLY;BYMONTH=1,6;BYDAY=MO;BYSETPOS=1` | one per month | one per year |
| `RDATE;VALUE=PERIOD` | exception | an occurrence with its own length |
| 02:30 daily with `BYHOUR` over the spring change | the day is skipped | moved to 03:30 |
| Unknown property value `va\,l;ue` | rewritten as `va\,l\;ue` | unchanged |
| 1 MB file of small events | 41 MB of memory; 10 MB exceeded 256 MB | |

Several of these are open issues there, including endless loops reported in 2016 and 2022 and open fixes from November and December 2026. Upstream may fix them.

*Measured* on php-rrule at commit `e54f0ff`:

- It walks from `DTSTART` and caches every occurrence. An hourly rule from 1970, asked for one day in 2026, took 3.4 s and 159 MB. The minutely rule ran out of memory at 256 MB.
- 20,000 `EXDATE` values took 34 s.
- `INTERVAL=9999999999999` raised a PHP `Error`.
- There is no way to give it a work limit, and it only knows PHP time zones.

**Verdict.** For a personal project that needs a calendar soon, vobject is the sensible choice. For this package, writing our own is better:

- What we need most is what vobject lacks: correct recurrence sets, embedded zones, bounded work and unchanged unknown data. We would replace its hardest part and keep the easy one, plus three dependencies.
- php-rrule is the stronger candidate. Its rule logic could be wrapped by expanding in plain local time and converting zones ourselves. The walk from `DTSTART`, the cache and the missing limit are in its main loop, so wrapping would not fix them.

The cost is real: recurrence is easy to get subtly wrong. Comparing against php-rrule in tests is how we control that. The user approved this verdict.

## 4. Classes

`src/` maps to the namespace root. ★ marks interfaces that applications or other packages implement. Every type needs an entry in `config/classes.json`, as the package standard test requires.

### `ICal\`: text and structure

| Type | Responsibility |
|---|---|
| `TICalReader` | Stream or string to components. Unfolds bytes, enforces limits, collects problems. |
| `TICalWriter` | Components to text: CRLF, folding at 75 octets without splitting a UTF-8 character. |
| `TICalComponent` | Name, ordered properties, child components. Generic, so unknown types are ordinary. |
| `TICalProperty` | Name, ordered parameters, raw value. Typed access decodes on demand. |
| `TICalDateTime` | A DATE, floating, UTC or zoned value. Immutable. |
| `TICalDuration`, `TICalPeriod` | Value types. A duration keeps days apart from seconds. |
| `TICalSplitter` | Groups a large file by UID, with the zones each group needs. |
| `TICalLimits` | Input limits (section 7). |
| `TICalProblem` | Line number, message code, severity. |

```php
class TICalReader extends TComponent {
	public function read(string|StreamInterface $source): TICalComponent;   // the VCALENDAR
	public function getProblems(): array;                                   // TICalProblem[]
	public function setStrict($value);                                      // default false
	public function setLimits(TICalLimits $limits);
}
class TICalProperty {
	public function getRawValue(): string;                  // as received, unfolded
	public function getText(): string;                      // unescaped
	public function getDateTimes(): array;                  // TICalDateTime[]
	public function getParameter(string $name): ?string;
	public function withText(string $text): static;         // escapes
	public function withRawValue(string $value): static;    // refuses CR, LF and other controls
}
```

An untouched property is written from its raw value. Changing one property never rewrites another.

### `TimeZone\`

| Type | Responsibility |
|---|---|
| `ICalendarTimeZone` ★ | Local time to instant, and instant to offset. |
| `TSystemTimeZone` | Wraps `DateTimeZone`. |
| `TEmbeddedTimeZone` | Evaluates a `VTIMEZONE`. PHP cannot build a `DateTimeZone` from custom rules. |
| `TCalendarTimeZoneResolver` | TZID to zone (section 6). |
| `TVTimeZoneBuilder` | Writes a `VTIMEZONE` for an IANA zone. |

```php
interface ICalendarTimeZone {
	public function getId(): string;
	public function toTimestamp(int $day, int $second): int;   // days since 1970-01-01, second of day, local
	public function getOffset(int $timestamp): int;            // seconds east of UTC
}
```

### `Recurrence\`

| Type | Responsibility |
|---|---|
| `TRecurrenceRule` | An immutable, validated `RRULE`. Parses, writes, and builds from code. |
| `TRecurrenceFrequency` | Enum. |
| `TRecurrenceRuleExpander` | One rule to local times. Integer arithmetic only, no zones. |
| `TRecurrenceSet` | One UID: master, overrides, `RDATE`, `EXDATE`, zones. Produces occurrences. |
| `TRecurrenceLimits` | Work limits (section 5). |
| `TOccurrence` | Start, end, recurrence id, all-day flag, and the component that applies. |
| `TOccurrenceList` | Countable and iterable result, with `getIsTruncated()`. |

```php
class TRecurrenceSet {
	public static function fromCalendar(TICalComponent $calendar, ?string $uid = null,
		?TCalendarTimeZoneResolver $zones = null): static;
	public function getOccurrences(int $from, int $to, ?TRecurrenceLimits $limits = null): TOccurrenceList;
	public function getNextOccurrence(int $after, ?TRecurrenceLimits $limits = null): ?TOccurrence;
	public function getRange(?TRecurrenceLimits $limits = null): array;   // [first start, last end or null when unbounded]
}
```

### `Store\`

| Type | Responsibility |
|---|---|
| `ICalendarStore` ★ | Calendars and calendar objects. |
| `TDbCalendarStore` | SQLite, MySQL, PostgreSQL, through `TDbPropertiesTrait`. |
| `TMemoryCalendarStore` | Tests and small uses. |
| `TCalendarInfo` | Name, owner, colour, default zone, change number. |
| `TCalendarObject` | One UID: resource name, text, ETag, index values. |

```php
interface ICalendarStore {
	public function getCalendar(int $id): ?TCalendarInfo;
	public function getCalendars(string $owner): array;
	public function saveCalendar(TCalendarInfo $calendar): TCalendarInfo;
	public function deleteCalendar(int $id): bool;
	public function getObject(int $calendarId, string $name): ?TCalendarObject;
	public function getObjectByUid(int $calendarId, string $uid): ?TCalendarObject;
	public function findObjects(array $calendarIds, int $from, int $to, int $limit): iterable;   // candidates
	public function putObject(int $calendarId, string $name, string $data, ?string $ifMatch = null): TCalendarObject;
	public function deleteObject(int $calendarId, string $name, ?string $ifMatch = null): bool;
}
```

Resource names, ETags and conditional writes are there from the start because CalDAV needs all three, and adding them later would change the interface.

### Root

| Type | Responsibility |
|---|---|
| `TCalendarModule` | The bootstrap module: settings, store, permissions, events. |
| `TCalendarEvent` | Friendly builder over a component set, for application code. |
| `TCalendarImporter`, `TCalendarImportResult` | Import with added, changed, unchanged, refused, and problems. |
| `TFreeBusyCalculator`, `TFreeBusyPeriod` | Busy time from occurrences; reads and writes `VFREEBUSY`. |
| `ICalendarSource` ★ | Supplies the calendar a feed publishes. |
| `TCalendarFeed` | An `IFeedContentProvider` for `TFeedService`. |
| `TCalendarFeedToken` | Secret feed links that can be revoked. |

```php
class TCalendarModule extends TPluginModule implements IPermissions, ICalendarSource {
	public function getOccurrences(array $calendarIds, int $from, int $to, ?string $timeZone = null): TOccurrenceList;
	public function saveEvent(int $calendarId, TCalendarEvent $event, ?string $ifMatch = null): TCalendarObject;
	public function import(int $calendarId, string|StreamInterface $source): TCalendarImportResult;
	public function getFreeBusy(array $calendarIds, int $from, int $to): array;
	public function onObjectSaving($param);     // may refuse
	public function onObjectSaved($param);
	public function onObjectDeleted($param);
}
interface ICalendarSource {
	public function getCalendarData(THttpRequest $request): ?TICalComponent;   // null gives a 404
}
```

### `Invite\`, `Reminder\` and `Cron\`

| Type | Responsibility |
|---|---|
| `TItipMessage` | Method, sender, recipient, calendar. |
| `TItipBuilder` | Compares the event with what an attendee was told; makes the `REQUEST` and `CANCEL` needed. |
| `TInvitationManager` | Sends, remembers, makes reply links and takes answers. |
| `TInvitation`, `TInvitationResult`, `TInvitationDetails` | What an attendee was told; who got a message; what a person reads. |
| `TInvitationReplyService` | The page of a reply link. |
| `TItipProcessor`, `TReplyOutcome` | Checks an incoming message and applies a `REPLY`, or holds it. |
| `TItipReply`, `TItipMailReader` | One answer; finds the calendar and the addresses in a mail. |
| `IInvitationTransport` ★ | `send(TItipMessage $message): bool` |
| `TEmailInvitationTransport` | Uses a configured `TEmailModule` by composition, so its class loads without `prado-email`. |
| `TReminderPlanner` | Which reminders of an event are due, and when to look at it again. |
| `TReminderManager`, `TReminder` | Stores due reminders and hands each to one process. |
| `TCalendarReminderTask`, `TCalendarReplyTask` | The cron tasks. |

## 5. Recurrence expansion

### Rules of the calculation

1. **Expand in local time, convert last.** The expander works on day numbers and seconds of the day. Zone conversion is a separate step, so embedded and system zones behave the same.
2. **Gap.** A local time that does not exist uses the offset before the gap, so 02:30 becomes 03:30. RFC 5545 section 3.3.10 contradicts itself here; verified erratum 4271 settles it this way.
3. **Overlap.** A local time that occurs twice means the first one. An hourly rule therefore gives 01:30 once on the autumn change.
4. **Duplicates.** Occurrences at the same instant count once, `COUNT` included.
5. **`UNTIL`** is inclusive and compared as an instant for zoned events. A floating or mismatched `UNTIL` is read in the event's zone and reported.
6. **Length.** `DTEND` gives an exact length in seconds. `DURATION` gives a nominal length: days on the calendar, then seconds. All-day events count days.
7. **`DTSTART`** is always the first occurrence, even when it does not match the rule. The RFC calls that case undefined; the mismatch is reported. php-rrule leaves it out, so the comparison tests must allow for this.
8. **Overrides** match by the instant of the original start, or by date for all-day events. Overrides moved into the window from outside are found; those moved out are dropped.
9. **`THISANDFUTURE`** moves later occurrences by the same difference and gives them its length and properties, except those with their own override.
10. An object may hold overrides without a master. Each is an occurrence.

### Method

- Work one interval at a time (a year, month, week or day), applying the filters in the RFC's order.
- Time-of-day values stay as three short lists. `BYSETPOS` picks a day and a time by division, so `BYHOUR`, `BYMINUTE` and `BYSECOND` are never multiplied into up to 86,400 values per day.
- Sub-daily rules test the day first and skip days that do not match. Within a day, the first matching second comes from modular arithmetic.
- **Without `COUNT`**, jump straight to the interval holding the window start, less the longest occurrence length. An old rule then costs the same as a new one.
- **With `COUNT`**, start from `DTSTART`, because earlier occurrences must be counted.
- `EXDATE` is a hash lookup; `RDATE` is a sorted merge.
- Leap second 60 is read as 59, as the RFC advises. PHP would roll it into the next minute.

### Limits

All are `TRecurrenceLimits` properties, set on the module.

| Limit | Default | When reached |
|---|---|---|
| Occurrences per object and query | 5,000 | stop, mark truncated |
| Occurrences per query, all objects | 20,000 | stop, mark truncated |
| Work steps per object (days or intervals tested) | 200,000 | stop, mark truncated |
| Window length | 5 years | exception: a caller error |
| Latest year considered | 2200 | no more occurrences |
| `COUNT` | 100,000 | rule refused |
| `INTERVAL` | 100,000 | rule refused |
| `RDATE` + `EXDATE` per object | 10,000 | object refused |
| Overrides per object | 2,000 | object refused |

A truncated result is never silent: `getIsTruncated()` is true and the module logs the UID. Free/busy treats a truncated object as busy for the rest of the window, so it cannot report false free time. A never-matching rule such as 30 February ends at the window end or the year limit.

## 6. Time zones

A TZID is resolved in this order:

1. An IANA name PHP knows, checked without regard to case against `DateTimeZone::listIdentifiers(ALL_WITH_BC)`, except `Factory`. PHP's constructor also accepts bare offsets, so it is not used as the check.
2. A prefixed global name, such as `/vendor.example/Europe/Berlin`, by its IANA ending.
3. The `VTIMEZONE` in the same file.
4. A Windows name, through `IntlTimeZone::getIDForWindowsID()`. PRADO already requires `intl`.
5. Otherwise the calendar's default zone, with a reported problem. This is never silent.

Step 1 before 3 is a choice. The embedded copy is formally the definition, but exported copies are often outdated, and system data is updated. If the two disagree for the event's own times, that is reported. `PreferEmbedded="true"` reverses it.

- **Floating and all-day** values take the viewer's zone, passed to the query. The database range is widened by 14 hours each way and filtered exactly in PHP.
- **Writing.** Every TZID used gets a `VTIMEZONE`. The builder looks for a yearly pattern in the zone's coming transitions and verifies it over ten years. Zones without one, such as Morocco, get explicit dates up to a horizon.
- **Embedded zones** go through the same expander and limits. At most 200 observances per zone.
- **Future changes.** When a government changes its rules, stored first and last instants go stale. A `reindex` shell action recomputes them. Run it after a timezone data update.

## 7. Hostile input

| Threat | Defence |
|---|---|
| Oversized file | 5 MB limit, counted while reading, also after decompression |
| Endless line | 1 MB per unfolded line; joined in pieces, not by repeated concatenation |
| Deep nesting | 8 levels |
| Too many parts | 50,000 components, 500 properties per component, 50 parameters per property |
| Memory | Import groups text by UID and parses one group at a time |
| Malformed line | Lenient: skip it, report the line, keep the event. Strict: refuse the file |
| Missing `END`, wrong nesting | The incomplete component is refused, others are kept |
| Bad encoding | A byte order mark is removed. Invalid UTF-8 is reported and replaced in decoded text only |
| Endless or huge recurrence | Section 5 |
| Line injection on writing | Text is escaped. Raw values and names with control characters are refused. Parameters use RFC 6868 |
| Web content in descriptions | Nothing is trusted as HTML. Documentation says so; `ALTREP` and `X-ALT-DESC` are data |
| Fetching | `ATTACH`, `IMAGE`, `TZURL`, `SOURCE` and `CONFERENCE` addresses are never opened |
| Alarms in imported events | Email and procedure alarms never run. Only display reminders are used, and only if the calendar allows them |
| Invitations by import | Importing never sends mail, whatever `ATTENDEE` lines a file has |

Limits belong to the reader, so a caller cannot forget them. `TICalLimits` can raise them.

**Subscribing to other people's feeds** means the server opens an address a user typed, which can reach internal systems. `THttpClient` is built and merged, but it cannot restrict the addresses it connects to (pradosoft/prado#1775) or limit the size of a decoded response (pradosoft/prado#1776). Both were reproduced on master at `f296fe253`. This feature waits for them; until then the application fetches and calls `import()`.

## 8. Tables

Created on first use, as sibling packages do. Names take a configurable prefix. Times are Unix seconds in `BIGINT`.

**`calendar`**

| Column | Type | Notes |
|---|---|---|
| `id` | key | |
| `owner` | VARCHAR(190) | user name; indexed |
| `name` | VARCHAR(190) | |
| `description` | TEXT | |
| `color` | VARCHAR(32) | |
| `timezone` | VARCHAR(64) | default zone |
| `change_number` | BIGINT | raised by every write; feed ETag now, CalDAV sync later |
| `created`, `updated` | BIGINT | |

**`calendar_object`**: one row per UID, holding the master and its overrides, as CalDAV requires

| Column | Type | Notes |
|---|---|---|
| `id` | key | |
| `calendar_id` | INTEGER | |
| `name` | VARCHAR(190) | resource name |
| `uid` | TEXT | incoming UIDs may be long |
| `name_key`, `uid_key` | CHAR(64) | SHA-256 of the calendar and the name or UID; unique |
| `component` | VARCHAR(16) | `VEVENT`, `VTODO`, `VJOURNAL` |
| `data` | MEDIUMTEXT or TEXT | the original text |
| `etag` | CHAR(64) | SHA-256 of `data` |
| `first_start`, `last_end` | BIGINT | unbounded rules store 253402300799, so the index works without `OR` |
| `is_recurring` | SMALLINT | |
| `summary` | VARCHAR(255) | shortened, for lists |
| `sequence`, `dtstamp` | INTEGER, BIGINT | message ordering |
| `created`, `updated` | BIGINT | |

Index `(calendar_id, first_start, last_end)`. The range query is `first_start <= :to AND last_end >= :from`; PHP then removes false matches.

**`calendar_feed_token`** (phase 3): `id`, `calendar_id`, `token_hash` CHAR(64) unique, `detail` (`full` or `busy`), `label`, `created`, `last_used`, `revoked`.

**`calendar_invitation`** (phase 4): `calendar_id`, `uid`, `uid_key`, `email`, `email_key` (unique), `salt`, `sequence`, `digest`, `parts`, `sent`, `replied`, `claimed`. The answer itself is the PARTSTAT in the event. `reply_sequence` and `reply_stamp` (phase 5) are those of the last mailed reply: RFC 5546 section 2.1.5 requires keeping the sequence and time of each last reply, so late messages can be discarded.

**`calendar_reminder`** (phase 5): `calendar_id`, `uid`, `uid_key`, `reminder_key` (unique), `starts`, `due`, `message`, `claimed`. Holds only reminders that are due and not yet handled. `calendar_object` has `reminded` (handled until) and `next_reminder` (when to look again; indexed), and `calendar` has `reminders`.

**Why not one row per occurrence:** unbounded rules need a horizon and a job to extend it, and a rule change rewrites many rows. If measurement shows range queries are too slow, an occurrence cache can be added without changing `ICalendarStore`.

## 9. Behaviour and configuration

**Feeds.** `TCalendarFeed` runs under the existing `TFeedService`, so no new service is needed. It sends `text/calendar`, an ETag, `304` when unchanged, and `REFRESH-INTERVAL`. Private feeds use a 256-bit token in the link; only its hash is stored. A `busy` token shows times only. `CLASS:PRIVATE` events appear as busy, and attendees are left out unless enabled.

**Free/busy** follows the RFC 4791 section 7.10 table: transparent and cancelled events are free, tentative ones are `BUSY-TENTATIVE`, and overlapping periods of one type are merged.

**Permissions.** `calendar_read`, `calendar_write` and `calendar_manage`, checked with the calendar's owner so the framework's `TUserOwnerRule` works. Sharing between users is left to the application through a `dy` event.

**UIDs** we create are random UUIDs, as RFC 7986 requires that they reveal nothing.

Phase 1, publishing an application's own events:

```xml
<modules>
	<module id="belisoful/prado-calendar" ProductID="-//Example//Events//EN" />
</modules>
<services>
	<service id="feed" class="Prado\Web\Services\TFeedService">
		<feed id="events" class="Belisoful\Prado\Util\Calendar\TCalendarFeed"
			SourceClass="Application\Calendar\EventSource" RefreshInterval="PT12H" />
	</service>
</services>
```

```php
$event = new TCalendarEvent();
$event->setSummary('Weekly review');
$event->setStart(new DateTimeImmutable('2027-01-11 09:00', new DateTimeZone('Europe/Berlin')));
$event->setDuration('PT1H');
$event->setRecurrenceRule('FREQ=WEEKLY;BYDAY=MO');
```

From phase 3, with a store:

```xml
<module id="db" class="Prado\Data\TDataSourceConfig">
	<database ConnectionString="sqlite:protected/runtime/app.db" />
</module>
<module id="calendarstore" class="Belisoful\Prado\Util\Calendar\Store\TDbCalendarStore"
	ConnectionID="db" TablePrefix="app_" />
<module id="belisoful/prado-calendar" StoreID="calendarstore"
	DefaultTimeZone="Europe/Berlin" RecurrenceLimits.MaxOccurrences="5000" />
```

From phases 4 and 5:

```xml
<module id="belisoful/prado-calendar" StoreID="calendarstore">
	<invitations ReplyUrl="https://www.example.com/index.php?invitation=reply" ReplyAddress="calendar+*@example.com">
		<transport class="Belisoful\Prado\Util\Calendar\Invite\TEmailInvitationTransport" EmailModuleID="email" />
	</invitations>
	<reminders MaxDelay="3600" />
</module>
<module id="cron" class="Prado\Util\Cron\TCronModule">
	<job Name="reminders" Schedule="* * * * *" Task="Belisoful\Prado\Util\Calendar\Cron\TCalendarReminderTask" />
	<job Name="replies" Schedule="* * * * *" Task="Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask" Dsn="imaps://..." />
</module>
```

## 10. Other packages

| Package | Relation |
|---|---|
| `TCalendarView` (pradosoft/prado#1403) | **There:** the grid, keyboard use, accessibility, paging, templates, multi-day bars. **Here:** `TOccurrenceList::toRows($timeZone)` with id, title, start, end, all-day, colour and URL. The control should bind by field names, like other data-bound controls, so neither needs the other. The issue does not yet mention multi-day events, all-day events or a display zone; it needs all three. |
| `TDatePicker` | Unrelated. It is an input control for one date. |
| `prado-email` | Needed one addition, below. |
| `prado-notifications` | Optional. Its plan has `notify(type, recipients, data, options)`. After `onReminderDue` we raise `fxNotify` with the same fields and one `DedupeKey` per occurrence and time. It has no code yet, so nothing calls it directly. |
| `prado-queue` | Optional. An invitation job is one recipient and one message, carrying ids only, matching its published contract. |
| `prado-webdav` | Used only by the later `prado-caldav`. |

### Invitations and `prado-email`

Mail programs show accept and decline buttons when the calendar is a `text/calendar; method=REQUEST` alternative to the message text, and RFC 6047 requires the `method` parameter. When this was planned, `prado-email` could not write that:

- `TEmailMimeBuilder::getContent()` puts only plain text and HTML in `multipart/alternative`.
- `TEmailFile` refuses a MIME type with parameters.

It needed a small `addAlternative(content, type, parameters)` that also survives its stored queue. That is now in its `main`, not yet in a release.

### Replies

- **Signed links first (phase 4).** Each invitation has a personal link to a small page. The answer is saved by a button press, never by opening the link, because mail scanners open links.
- **Mailbox replies (phase 5).** `TImapMailbox` fetches them. `prado-email` has no general MIME reader, so `TItipMailReader` is a small one of our own.
- A `From` address is easy to forge. A mailed `REPLY` is applied automatically only if it carries the attendee's secret, in a tagged reply address. Others are held for the organizer to confirm.
- Incoming `REQUEST` and `CANCEL` are never applied automatically.
- Replies older than the last by sequence, then time, are discarded.

## 11. CalDAV

RFC 4791 requires WebDAV class 1, access control (RFC 3744), ETags, TLS and three reports: `calendar-query`, `calendar-multiget` and `free-busy-query`.

`prado-webdav` already gives a good base: methods, locks, conditional `PUT`, safe XML parsing, extended `MKCOL`, properties, replaceable storage, and `dyHandleUnknownMethod` for new methods. Missing, from reading `TWebDAVService.php`:

| Gap | Where |
|---|---|
| `resourcetype` can only be a collection or empty, so a collection cannot be marked as a calendar | `appendPropertyNode()`, line 1522 |
| `displayname` and `resourcetype` cannot be set, so clients cannot name or create calendars | `PROTECTED_PROPS`, line 121 |
| Errors are plain text; CalDAV needs XML condition codes | `sendError()` and `sendStatus()` |
| `Allow` is a fixed `self::` constant | `ALLOWED_METHODS`, line 119 |
| A missing `Depth` means infinity; for `REPORT` it means 0 | `parseDepth()`, line 472 |
| `REPORT` and `MKCALENDAR` have no permission mapping | `TWebDAVPermissions` |
| No principals, `current-user-principal`, access control properties or sync reports | absent |

The package also has no commits yet, allows PHP 8.1, maps its classes to the `Prado\` root, and uses the older bootstrap setting.

**A separate package is right** because its classes must extend `TWebDAVService` and implement `IWebDAVFileSystem`. The package standard test loads every class in the map, so they cannot sit here as an optional part. Most users of feeds or invitations do not want a WebDAV server.

`prado-caldav` would hold the service, a file system over `ICalendarStore`, principals, the three reports, `sync-collection` (RFC 6578) and discovery. Mail-based scheduling (RFC 6638) would come after that. This plan prepares for it with the verbatim text, resource names, ETags, conditional writes and change number.

## 12. Tests

The skeleton's `composer fulltest` and package standard test apply. PHPStan at level 6 or higher; this is mostly pure code.

| Area | Method |
|---|---|
| Rules | Every example in RFC 5545 section 3.8.5.3, with errata 1913, 3779, 3883, 4271 and 4414 |
| Cross-check | Several thousand generated rules compared with php-rrule. Known differences are listed in the test: unmatched `DTSTART`, its 28-year search limit, and any difference in counting duplicates at a clock change |
| Self-check | A jump to a window equals a walk from the start, for random rules and windows |
| Known failures | Each row of the vobject table in section 3 becomes a test |
| Zones | New York, Lord Howe (30 minutes), Apia (skipped 30 December 2011), Casablanca, Kathmandu, a custom zone, a zone conflicting with its IANA name |
| Round trip | Read then write is identical after unfolding; changing one property leaves the rest |
| Real files | Small samples we make by exporting from Google, Apple, Outlook, Thunderbird and Nextcloud, with personal data removed |
| Hostile input | A test per row of section 7, run with a 64 MB memory limit and a time limit. Random damage to valid files must never give a PHP error |
| Store | One shared test class for memory, SQLite, MySQL and PostgreSQL, including conflicting writes |
| iTIP | Message sequences from RFC 5546 section 4: update, cancel, one occurrence, late replies, forged sender |
| By hand | Subscribe to a feed and answer an invitation in Google Calendar, Apple Calendar and Outlook before each release that touches them |

Other projects' test files are not copied: libical is MPL or LGPL, and ical.js is MPL. The old Apple CalDAV test suite is archived but Apache-2.0, and may help `prado-caldav`.

Speed targets, to be checked in phase 2: one month of a weekly rule started 10 years ago under 1 ms; one month of 1,000 mixed recurring objects under 300 ms; import of 5 MB under 64 MB of memory.

## 13. Order of work

Each phase is a release that is useful alone.

| Phase | Contents | Done when |
|---|---|---|
| **1. 0.1 Publish** | `ICal\`, `TRecurrenceRule` (parse, check, write), system zones, `VTIMEZONE` writing, `TCalendarEvent`, `ICalendarSource`, `TCalendarFeed` | An application's events appear correctly in Google, Apple and Outlook; round-trip and hostile-input tests pass |
| **2. 0.2 Expand** | Expander, `TRecurrenceSet`, embedded and Windows zones, free/busy, `toRows()` | The cross-check passes; speed targets measured |
| **3. 0.3 Store** | Store, module queries, import, permissions, feed tokens, reindex action | Store tests pass on three databases |
| **4. 0.4 Invite** | Building messages, email transport, reply links | Accept and decline buttons appear in the three clients. **Needs the `prado-email` addition** |
| **5. 0.5 Remind** | Reminders, notifications bridge, mailbox replies | One reminder per occurrence with two cron workers running |
| **Separate** | `prado-caldav` | After phase 3 and the `prado-webdav` changes |

Phase 2 is the largest and riskiest. Phases 4 and 5 can change places.

### Phase 1 as built

- Added to the plan: `TCalendarBuilder` (events to a `VCALENDAR` with its zones), `TICalLineReader` and `TICalProblemTrait` (shared by reader and splitter), `TICalLimits::MaxTotalProperties` (many tiny properties used too much memory), and `BusyOnly` on the feed. Phase 3 adds the tokens.
- A yearly time zone pattern must hold for 28 years, not ten, because only then has each date fallen on each weekday.
- PHP reads `CET`, `EET`, `EST`, `HST`, `MET`, `MST` and `WET` as fixed offsets. They are mapped to the zones the database links them to.
- Morocco has no more clock changes after 2026 in the current zone data (seen in 2026.3), so Egypt is now the example of a zone without a yearly pattern.
- PHP takes the second of two equal local times on Lord Howe Island. `TSystemTimeZone` works it out itself, to always take the first.
- Embedded and Windows zones are left to phase 2. Until then such a TZID is read in the default zone and listed by the resolver.
- The feed's entity tag ignores `DTSTAMP`, which may be the time of the request.

### Phase 2 as built

- `TRecurrenceSet::fromCalendar()` gives one set for each event of a calendar, and `query()` searches several under common limits. A set can also be made from a `TCalendarEvent`. `getNextOccurrences()` returns a list, so that it can say when it is truncated.
- Added to the plan: `TEventTiming` (start and length of one `VEVENT`), `TLocalTimeTrait`, `TFreeBusyType`, and the limits `MaxTotalSteps` and `LastYear`.
- `COUNT` and `UNTIL` are applied by the set, not the expander, because two local times can be one instant.
- A truncated list says from which instant each event is incomplete. Logging it is left to the module queries of phase 3, and so are the limits as module settings.
- `BYWEEKNO` without a day takes the weekday of `DTSTART`, as RFC 5545 section 3.3.10 says. php-rrule takes all seven days.
- php-rrule 3.0.0 numbers weeks wrongly around some New Years: it misses 1 January 2039 in week 52. The tests compare weeks with PHP's own ISO dates instead.
- Only yearly and monthly rules are accepted in a `VTIMEZONE`.
- Measured on the development machine, PHP 8.2: a month of a weekly rule begun ten years earlier, 0.07 ms; a month of 1,000 mixed events, 280 ms for 7,800 occurrences. The targets were 1 ms and 300 ms, so the second has little room. A rule with a large `COUNT` is followed from its start: 70 ms for 20,000 days.

### Phase 3 as built

- `putObject()` takes a `TCalendarObject`, which `TCalendarObject::fromText()` makes and checks, so every store applies the same rules. Section 4 has the earlier form.
- Added to the plan: `TCalendarStoreTrait`, `TCalendarObjectEventParameter`, `TCalendarShellAction`, and in the interface `getObjects()`, `transact()`, `reindex()` and the feed links.
- `name_key` and `uid_key` replace `uid_hash`: each is one hash of the calendar and the value. With two columns, PostgreSQL without fresh statistics chose the range index and read the whole calendar for each lookup, so a large first import became slower as it went.
- Ranges are worked out in UTC and queries are widened by two days, more than two zones can differ. So the zone of a calendar can change without a new index.
- Finding the last end takes at most 10,000 steps, and an import shares one budget. Beyond that an event counts as unbounded, which costs a query time but never an event.
- An object is at most 1 MB. A query reads at most `MaxObjects` events and 16 MB of text, and says so when there is more.
- An event that is imported without a UID gets one made from its content, so importing it again changes nothing. A new `DTSTAMP` or `PRODID` alone is not a change.
- Being the owner counts only for signed-in users: all other visitors have the same name.
- Limits are set as `RecurrenceLimits.MaxOccurrences` and `ImportLimits.MaxInputSize`, not as `MaxOccurrences`.
- The feed still makes the whole calendar to work out its ETag. `change_number` could answer sooner; 1,000 events take 20 to 40 ms, so this waits until it is needed.
- Deleting a calendar raises no event for each object. Phases 4 and 5 have to clean up their own tables.
- Measured, PHP 8.2: a month of 1,000 mixed events from the database, 150 ms; an import of 4.5 MB with 28,000 events, 38 MB of memory and 7 s (SQLite), 13 s (MySQL) or 26 s (PostgreSQL).

### Phase 4 as built

- Sending compares the event with what each attendee was told, not an old event with a new one. So it can be repeated after a failure, after several changes, or by two processes, and sends each thing once. A process that dies while sending blocks its attendees for 15 minutes.
- Saving never sends. The application calls `sendInvitations()` with the address of its user, which must be that of the organizer.
- SEQUENCE is one number for an event with all its changed occurrences, and grows on saving. RFC 5546 section 3.2.5 asks for a new one also when a single attendee is taken off.
- An occurrence that is cancelled, or that an attendee of the series is not invited to, is an EXDATE in the message to that attendee. So one message says all.
- A change of `RANGE=THISANDFUTURE` that leaves out an attendee of the series cannot be told that way, and is not told.
- Reply links are a MAC of a random salt in the database with the key of the security manager, instead of a stored hash. So all emails to an attendee have the same link, and it stays valid.
- An answer by link counts for all occurrences the attendee is invited to.
- When a new time is changed back before it was sent, those who had answered are asked again.
- The mail program's own buttons send a REPLY to the organizer. Phase 5 reads it.
- Measured, PHP 8.2: messages to 200 attendees about a series with 1,900 changed occurrences, 4 s and 9 MB without sending. sabre/vobject finds no problem in the messages and applies them.

### Phase 5 as built

- **Reminders are not filled 48 hours ahead.** Each event keeps the time its reminders are handled until and when to look at it again. A changed event then needs no cleaning up, and a run with nothing due is one indexed query.
- A due reminder is stored in the same transaction that moves the time of its event, so two processes cannot both find it. One process then claims it, tells the handlers, and deletes it.
- A handler that fails is asked again after 5 minutes, until the reminder is later than `MaxDelay` (1 hour). So a handler can see a reminder twice after a failure, with the same `DedupeKey`.
- Reminders of events that are over are left out, unless the alarm itself is meant to come after the end.
- The tasks are jobs of the cron module, like those of `prado-email`, instead of settings in `<reminders>`. A cron module that keeps its tasks in a database is offered them too.
- Limits: 20 alarms per component, 400 days before the event, 20 reminders per event and run.
- The secret reply address is the ORGANIZER of the message, because that is where mail programs send answers. Reply-To stays the real organizer.
- A mailed answer to one occurrence of a series is held, unless that occurrence has its own changes. Applying it would need a new changed occurrence, which the attendees would then be told of.
- Checked with 4 processes at once: 30 events on SQLite, MySQL and PostgreSQL, and `cron/run` in a real application with `prado-email` reading from a scripted IMAP server. Each reminder came once.
- Measured, PHP 8.2, 10,000 events: the first look at all of them 5 to 8 s, spread over several runs by `MaxObjects`; a run with nothing due below 2 ms; 12 reminders in about 20 ms.

## 14. Risks

| Risk | Response |
|---|---|
| Subtle recurrence errors | Cross-checks, RFC examples, and the self-check. No store release before phase 2 passes |
| Clients disagree with the RFC | Follow the RFC and errata, report the difference, and record it in the documentation |
| Old time zone data on the server | Report disagreement with the embedded zone; show the version in the shell action |
| Many recurring events in one calendar | Measured in phase 2; an occurrence cache is possible later |
| `prado-email`, `prado-webdav` or `THttpClient` changes arrive late | Only phase 4, `prado-caldav` and remote subscriptions wait for them |
| Feed links leak | Revocable tokens, busy-only links, no attendees by default |
| Maintenance of our own engine | Small, no dependencies, and no zone data of our own |

## 15. Decisions

Decided by the user:

1. **Own engine.** php-rrule is used only in tests.
2. **CalDAV is a separate package**, `belisoful/prado-caldav`, after phase 3, with the section 11 changes made in `prado-webdav`.
3. **`prado-email` gains alternative parts.** Phase 4 depends on it.

Settled in this plan unless someone objects: the first release has no database; system zone data wins over embedded; no S/MIME; tasks are kept but not queried; remote subscriptions wait for pradosoft/prado#1775 and pradosoft/prado#1776.

No open questions remain for phase 1.
