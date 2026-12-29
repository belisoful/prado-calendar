prado-calendar
==============

iCalendar (RFC 5545) for PRADO 4.4: read `.ics` files, write them, publish an application's
events as a feed that calendar programs subscribe to, and find when recurring events take place.

The package has no dependency beyond PRADO. This release does not store calendars or send
invitations; [PLAN.md](PLAN.md) has the order in which those come.

Installation
------------

```
composer require belisoful/prado-calendar
```

Load the extension by package name:

```xml
<modules>
	<module id="belisoful/prado-calendar" ProductID="-//Example//Events//EN" DefaultTimeZone="Europe/Berlin" />
</modules>
```

Publish a feed
--------------

Write a source that makes the calendar:

```php
namespace Application\Calendar;

class EventSource implements ICalendarSource
{
	public function getCalendarData(THttpRequest $request): ?TICalComponent
	{
		$builder = new TCalendarBuilder();
		foreach (EventRecord::finder()->findAll() as $record) {
			$event = new TCalendarEvent();
			$event->setUid("event-{$record->id}@example.com");
			$event->setSummary($record->title);
			$event->setStart(new DateTimeImmutable($record->starts, new DateTimeZone('Europe/Berlin')));
			$event->setDuration('PT1H');
			$builder->addEvent($event);
		}
		return $builder->build();
	}
}
```

Then name it in a feed. This one is at `index.php?feed=events`:

```xml
<service id="feed" class="Prado\Web\Services\TFeedService">
	<feed id="events" class="Belisoful\Prado\Util\Calendar\TCalendarFeed"
		SourceClass="Application\Calendar\EventSource" Name="Events" RefreshInterval="PT12H" />
</service>
```

The feed adds the time zones the events use and answers `304 Not Modified` when nothing changed.

**Give each event a UID that stays the same.** Calendar programs recognize an event by its UID.
With a new one at each request, every refresh would replace all events.

**The feed does not check who asks.** Calendar programs send no session, so protect a private
calendar with a secret in its address and check it in the source; return null to answer 404.

| Property | Default | Meaning |
|---|---|---|
| `SourceClass`, `SourceID` | | The source: a class, or the ID of a module. |
| `Name` | that of the source | The name programs show. |
| `RefreshInterval` | none | How often programs should look for changes. Many decide for themselves. |
| `IncludeAttendees` | `false` | Publish organizers, attendees and email reminders. |
| `IncludePrivate` | `false` | Publish events that are not `PUBLIC` whole. Otherwise only their times. |
| `BusyOnly` | `false` | Publish only the times of all events. |
| `BusyText` | `Busy` | The title of an event reduced to its times. |

Events
------

```php
$event->setStart(new DateTimeImmutable('2027-01-11 09:00', new DateTimeZone('Europe/Berlin')));
$event->setDuration('PT1H');                         // or setEnd()
$event->setRecurrenceRule('FREQ=WEEKLY;BYDAY=MO;UNTIL=20270701');
$event->addExceptionDate('2027-02-15');              // not on this day

$moved = $event->createOverride('2027-03-01');       // this one is different
$moved->setStart(new DateTimeImmutable('2027-03-02 14:00', new DateTimeZone('Europe/Berlin')));

$holiday->setDays('2027-08-02', '2027-08-13');       // whole days, the last one included
```

Give a repeating event a start in a named zone. One in UTC, or with only an offset, moves by an
hour when the clocks change.

Read a file
-----------

```php
$reader = new TICalReader();
$calendar = $reader->read($text);                    // text or a PSR-7 stream
foreach (TCalendarEvent::fromCalendar($calendar) as $event) {
	echo htmlspecialchars($event->getSummary() ?? '');
}
foreach ($reader->getProblems() as $problem) {
	// $problem->getLine(), $problem->getMessage()
}
```

- A malformed line or an unfinished event is left out and reported. `setStrict(true)` refuses
  the file instead.
- What the package does not know is kept, and unchanged properties are written back as they came.
- `TICalLimits` bounds the size, line length, nesting and counts of the input.
- `TICalSplitter` reads a large file one event at a time.
- **Nothing in a file is safe HTML**, and a link in it can have any scheme. Encode text for
  display, and check the scheme of a `URL` before making it a link.
- The package opens no address. To import a calendar from an address a user typed, the
  application has to fetch it, and has to refuse addresses inside its own network.

When events take place
----------------------

```php
$zones = new TCalendarTimeZoneResolver('Europe/Berlin');   // where the viewer is
$sets = TRecurrenceSet::fromCalendar($calendar, $zones);
$list = TRecurrenceSet::query($sets, $from, $to);          // Unix timestamps

foreach ($list as $occurrence) {
	echo $occurrence->getStart(), ' ', htmlspecialchars($occurrence->getEvent()->getSummary() ?? '');
}
$rows = $list->toRows('Europe/Berlin');                    // arrays for a list or a month view
$next = $sets[0]->getNextOccurrences(time(), 5);           // the next five of one event
```

For one event made in code, use `new TRecurrenceSet($event, $zones)`.

- Rules, `RDATE`, `EXDATE`, changed occurrences and `RANGE=THISANDFUTURE` are all applied.
- Whole days and times without a zone are read in the zone of the resolver.
- A time that clocks skip moves on: 02:30 becomes 03:30. A time that comes twice is the first.
- Zones a file defines itself and Windows names such as `W. Europe Standard Time` are understood.
  An unknown zone is read in the default one and reported.
- `getProblems()` of a set lists what could not be used, such as a broken rule.
- **A list can be incomplete.** A rule may ask for an occurrence every second, so the work has
  limits. Check `$list->getIsTruncated()`; `TRecurrenceLimits` has the numbers.
- A `CANCELLED` occurrence is listed with its status.
- A window can be five years long at most, unless the limits say otherwise.

Busy time comes from the same list:

```php
$calculator = new TFreeBusyCalculator();
$periods = $calculator->calculate($list, $from, $to);
$component = $calculator->createComponent($periods, $from, $to);   // a VFREEBUSY
```

When the list is incomplete, the rest of the window counts as busy.

Development
-----------

`composer fulltest` runs the full check: compile, code style, static analysis, unit tests.
See AGENTS.md for the conventions this package holds to.
