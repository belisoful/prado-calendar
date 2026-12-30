prado-calendar
==============

iCalendar (RFC 5545) for PRADO 4.4: read `.ics` files, write them, publish an application's
events as a feed that calendar programs subscribe to, find when recurring events take place,
keep calendars in a database, invite people to events by email, and remind users of events.

The package has no dependency beyond PRADO; only invitations and answers by email need
`pradosoft/prado-email`.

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

Stored calendars
----------------

```xml
<module id="calendarstore" class="Belisoful\Prado\Util\Calendar\Store\TDbCalendarStore"
	ConnectionID="db" TablePrefix="app_" />
<module id="belisoful/prado-calendar" StoreID="calendarstore" DefaultTimeZone="Europe/Berlin" />
```

SQLite, MySQL and PostgreSQL work, and the tables are made on first use. A MySQL connection needs
the character set `utf8mb4`. Without a `ConnectionID`, an SQLite file in the runtime path is used.

```php
$module = $this->getApplication()->getModule('belisoful/prado-calendar');

$calendar = new TCalendarInfo();
$calendar->setName('Work');
$calendar->setOwner($this->getUser()->getName());
$id = $module->saveCalendar($calendar)->getID();

$module->saveEvent($id, $event);
$rows = $module->getOccurrences([$id], $from, $to, 'Europe/Berlin')->toRows('Europe/Berlin');

$stored = $module->getObject($id, $uid);                          // change an event
$event = $stored->getEvent();
$event->setSummary('New title');
$module->saveEvent($id, $event, $stored->getETag());              // fails if someone was faster

$result = $module->import($id, file_get_contents($file));         // an .ics file
$text = (new TICalWriter())->write($module->export($id));         // and back
```

- **Without a `TPermissionsManager` in the application, the module checks no permissions.** With
  one, signed-in owners may do everything with their calendars, and others need `calendar_read`,
  `calendar_write` or `calendar_manage`. `TCalendarModule` describes sharing.
- Importing a file again changes nothing. An event with a known UID replaces the stored one, also
  when the stored one is newer. One bad event is refused, the others are kept.
- An import of 28,000 events took between 7 and 26 seconds, depending on the database. Run large
  ones from cron or a queue. A stopped import can simply be repeated.
- The size of a whole calendar has no limit here. `OnObjectSaving` can refuse an event, and is the
  place for a quota.
- After an update of the time zone database, run `prado-cli calendar/reindex`. With a
  `TPermissionsManager`, it needs a rule that allows `calendar_shell`.

### Private feed links

```xml
<feed id="calendar" class="Belisoful\Prado\Util\Calendar\TCalendarFeed" SourceID="belisoful/prado-calendar" />
```

```php
$token = $module->createFeedToken($id, TCalendarFeedToken::DETAIL_BUSY, 'Colleagues');
$path = $this->getRequest()->constructUrl('feed', 'calendar', ['token' => $token->getSecret()], false);
```

Whoever has the address can read the calendar. A `busy` link shows only when there are events. The
secret cannot be shown again, as only its hash is stored. `getFeedTokens()` lists the links of a
calendar and when they were last used; `revokeFeedToken()` ends one.

Invitations
-----------

```xml
<modules>
	<module id="email" class="Prado\Email\TEmailModule" From="Calendar &lt;calendar@example.com&gt;"> ... </module>
	<module id="belisoful/prado-calendar" StoreID="calendarstore">
		<invitations ReplyUrl="https://www.example.com/index.php?invitation=reply">
			<transport class="Belisoful\Prado\Util\Calendar\Invite\TEmailInvitationTransport" EmailModuleID="email" />
		</invitations>
	</module>
</modules>
<services>
	<service id="invitation" class="Belisoful\Prado\Util\Calendar\Invite\TInvitationReplyService" />
</services>
```

```php
$event->setOrganizer('ann@example.com', 'Ann');
$event->addAttendee('bob@example.net', 'Bob');
$module->saveEvent($id, $event);                                     // sends nothing
$result = $module->sendInvitations($id, $event->getUid(), 'ann@example.com');

$module->getObject($id, $uid)->getEvent()->getAttendeeStatus('bob@example.net');   // ACCEPTED
$module->cancelInvitations($id, $uid, 'ann@example.com');            // before deleting the event
```

- Call `sendInvitations()` after any change. It sends only to those for whom something changed, and
  again to those whose last email failed (`$result->getFailed()`).
- **The last argument is the address of the user who is signed in.** It has to be the organizer
  of the event, so nobody can send an imported event in the name of somebody else.
- The email has a link to a page with buttons to accept or decline. An answer is saved in the event
  and raises `OnInvitationReplied`. When the time changes, everybody has to answer again.
- Answers given with the buttons of a mail program go to the organizer by email. The calendar gets
  them only with a [mailbox for answers](#answers-by-email).
- Whoever has a link can answer with it. Links are made from the validation key of the security
  manager; when the application sets none, PRADO keeps a random one in the runtime path.
- Attendees see each other, unless `ShowAttendees` is false. `MaxAttendees` is 200.
- With many attendees, let the email module queue its emails, so the request does not wait.
- The version of `prado-email` needs `TEmailMessage::addAlternative()`.
- For another way to send, write an `IInvitationTransport`.

### Answers by email

Give the answers a mailbox of their own, on a mail server that delivers `calendar+anything@` to it:

```xml
<invitations ReplyUrl="..." ReplyAddress="calendar+*@example.com"> ... </invitations>
```

```xml
<module id="cron" class="Prado\Util\Cron\TCronModule">
	<job Name="replies" Schedule="* * * * *" Task="Belisoful\Prado\Util\Calendar\Cron\TCalendarReplyTask"
		Dsn="imaps://calendar%40example.com:password@imap.example.com/INBOX" />
</module>
```

- Each attendee gets an address with a secret in place of the `*`. **A sender is easy to forge, so
  only an answer that comes to this address, from that attendee, is saved.** It raises
  `OnInvitationReplied`, as the link does.
- Mail programs then show this address as the organizer's. People who press "reply" still write to
  the organizer.
- `OnReplyHeld` gets every other answer. Show it to the organizer, and call
  `$module->applyReply($id, $param->getReply())` when they confirm it.
- An answer for one occurrence of a series is held too, unless that occurrence was changed on its
  own before. Confirming does not save such an answer.
- Late answers, and those to an older time of the event, are ignored.
- The task marks every message of the mailbox as seen, so do not use the inbox of a person.

Reminders
---------

```xml
<module id="cron" class="Prado\Util\Cron\TCronModule">
	<job Name="reminders" Schedule="* * * * *" Task="Belisoful\Prado\Util\Calendar\Cron\TCalendarReminderTask" />
</module>
```

```php
$event->addReminder('PT15M');
$module->saveEvent($id, $event);

$module->attachEventHandler('onReminderDue', function ($module, $param) {
	$param->getRecipients();                          // the owner of the calendar; setRecipients() changes it
	$param->getMessage();                             // what to say
	$param->getOccurrence()->getStartTimestamp();     // when it takes place
	$param->setUrl('/calendar/event/...');
});
```

- **The package only says that a reminder is due. The application shows or sends it**, in a handler of
  `OnReminderDue`, or of the global event `fxNotify`, which is raised after it with an array of
  `type`, `recipients`, `data` and `options`.
- Any number of cron processes may run at the same time; each reminder is handled by one of them.
- When a handler throws an exception, the reminder comes again after five minutes, until it is later
  than `MaxDelay`. `getDedupeKey()` is the same each time, for handlers that already sent something.
- When cron was down, reminders up to an hour late still come, unless the event is over:
  `<reminders MaxDelay="3600" />`.
- Reminders of imported events count too. Those that ask to send email or run a program never do.
- `TCalendarInfo::setReminders(false)` turns them off for a calendar.

Development
-----------

`composer fulltest` runs the full check: compile, code style, static analysis, unit tests.
The store tests also run on MySQL and PostgreSQL when `CALENDAR_MYSQL_DSN` and
`CALENDAR_PGSQL_DSN` name a database for tests (`_USER` and `_PASSWORD` go with them), and are
skipped otherwise.
See AGENTS.md for the conventions this package holds to.
