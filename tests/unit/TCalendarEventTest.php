<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\TCalendarBuilder;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;

class TCalendarEventTest extends PHPUnit\Framework\TestCase
{
	private static function berlin(string $time): DateTimeImmutable
	{
		return new DateTimeImmutable($time, new DateTimeZone('Europe/Berlin'));
	}

	private static function event(): TCalendarEvent
	{
		$event = new TCalendarEvent();
		$event->setUid('1@example.com');
		$event->setSummary('Weekly review');
		$event->setLastModified(new DateTimeImmutable('2027-01-01 12:00', new DateTimeZone('UTC')));
		$event->setStart(self::berlin('2027-01-11 09:00'));
		$event->setEnd(self::berlin('2027-01-11 10:30'));
		return $event;
	}

	/** @return string[] the lines of the published components */
	private static function lines(TCalendarEvent $event): array
	{
		return explode("\r\n", trim(str_replace("\r\n ", '', (new TICalWriter())->write(...$event->toComponents()))));
	}

	public function testARepeatingEvent()
	{
		$event = self::event();
		$event->setRecurrenceRule('FREQ=WEEKLY;BYDAY=MO;UNTIL=20270701');
		$event->addExceptionDate('2027-02-15');
		$event->addExceptionDate(new DateTimeImmutable('2027-07-05 07:00', new DateTimeZone('UTC')));
		$event->addRecurrenceDate(self::berlin('2027-02-16 11:00'));
		$this->assertSame([
			'BEGIN:VEVENT',
			'UID:1@example.com',
			'SUMMARY:Weekly review',
			'LAST-MODIFIED:20270101T120000Z',
			'DTSTART;TZID=Europe/Berlin:20270111T090000',
			'DTEND;TZID=Europe/Berlin:20270111T103000',
			'RRULE:FREQ=WEEKLY;UNTIL=20270701T215959Z;BYDAY=MO',
			'DTSTAMP:20270101T120000Z',
			'RDATE;TZID=Europe/Berlin:20270216T110000',
			'EXDATE;TZID=Europe/Berlin:20270215T090000',
			'EXDATE;TZID=Europe/Berlin:20270705T090000',
			'END:VEVENT',
		], self::lines($event));
		$this->assertSame('FREQ=WEEKLY;UNTIL=20270701;BYDAY=MO', (string) $event->getRecurrenceRule(), 'publishing does not change the event');
	}

	public function testAnOverrideKeepsTheLengthAcrossAClockChange()
	{
		$event = self::event();
		$event->setRecurrenceRule('FREQ=WEEKLY');
		$event->addReminder('PT15M');
		$override = $event->createOverride('2027-07-12');
		$override->setLocation('Room 4');
		$components = $event->toComponents();
		$this->assertCount(2, $components);
		$this->assertNull($components[1]->getProperty('RRULE'));
		$this->assertSame('RECURRENCE-ID;TZID=Europe/Berlin:20270712T090000', (string) $components[1]->getProperty('RECURRENCE-ID'));
		$this->assertSame('DTEND;TZID=Europe/Berlin:20270712T103000', (string) $components[1]->getProperty('DTEND'));
		$this->assertSame(['1@example.com', 'Room 4'], [$components[1]->getText('UID'), $components[1]->getText('LOCATION')]);
		$this->assertNull($event->getLocation());

		$moved = $event->createOverride('2027-07-19');
		$moved->setStart(self::berlin('2027-07-20 14:00'));
		$moved->setDuration('PT1H');
		$this->assertSame('20270719T090000', (string) $moved->getRecurrenceId());
		$this->assertSame('20270720T150000', (string) $moved->getEnd());
	}

	public function testOverridesOfOtherForms()
	{
		$days = new TCalendarEvent();
		$days->setDays('2027-01-11', '2027-01-13');
		$override = $days->createOverride('2028-02-28');
		$this->assertSame(['20280228', '20280302'], [(string) $override->getStart(), (string) $override->getEnd()]);

		$floating = new TCalendarEvent();
		$floating->setStart(TICalDateTime::fromString('20270111T220000'));
		$floating->setEnd(TICalDateTime::fromString('20270112T010000'));
		$this->assertSame('20270119T010000', (string) $floating->createOverride('2027-01-18')->getEnd());
	}

	public function testAllDay()
	{
		$event = new TCalendarEvent();
		$event->setDays('2027-01-11', self::berlin('2027-01-13 23:00'));
		$this->assertTrue($event->getAllDay());
		$this->assertContains('DTSTART;VALUE=DATE:20270111', self::lines($event));
		$this->assertContains('DTEND;VALUE=DATE:20270114', self::lines($event));
		$event->setDays('2027-01-31');
		$this->assertSame('20270201', (string) $event->getEnd());
	}

	public function testTheEndWithoutADtend()
	{
		$event = new TCalendarEvent();
		$this->assertNull($event->getEnd());
		$event->setStart('2027-01-11');
		$this->assertSame('20270112', (string) $event->getEnd());
		$event->setStart(self::berlin('2027-01-11 09:00'));
		$this->assertSame('20270111T090000', (string) $event->getEnd());
	}

	/** @dataProvider mistakes */
	public function testMistakesAreRefused(string $code, callable $mistake)
	{
		$event = self::event();
		try {
			$mistake($event);
			$event->toComponents();
		} catch (TException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail("expected {$code}");
	}

	public static function mistakes(): array
	{
		return [
			['calendar_event_start_required', fn ($event) => $event->getComponent()->removeProperties('DTSTART')],
			['calendar_event_end_early', fn ($event) => $event->setEnd(self::berlin('2027-01-11 08:59'))],
			['calendar_event_end_early', fn ($event) => $event->setDuration('-PT1H')],
			['calendar_event_end_early', fn ($event) => $event->setDays('2027-01-11', '2027-01-10')],
			['calendar_event_end_form', fn ($event) => $event->setEnd('2027-01-12')],
			['calendar_event_end_form', function ($event) {
				$event->setStart('2027-01-11');
				$event->setDuration('PT1H');
			}],
			['calendar_event_uid_required', fn ($event) => $event->setUid(' ')],
			['calendar_event_url_invalid', fn ($event) => $event->setUrl("https://example.com/\nX:1")],
			['calendar_event_url_invalid', fn ($event) => $event->setUrl('/page')],
			['calendar_event_choice_invalid', fn ($event) => $event->setStatus('MAYBE')],
			['calendar_event_email_invalid', fn ($event) => $event->addAttendee('a@b.example, c@d.example')],
			['calendar_event_email_invalid', fn ($event) => $event->setOrganizer("a@example.com\r\nX:1")],
			['calendar_rrule_part_invalid', fn ($event) => $event->setRecurrenceRule('FREQ=SOMETIMES')],
			['calendar_event_component_invalid', fn () => new TCalendarEvent(new TICalComponent('VTODO'))],
		];
	}

	public function testPropertiesRoundTrip()
	{
		$event = self::event();
		$event->setDescription("Agenda:\n- one; two, three");
		$event->setLocation('Room 4');
		$event->setUrl('https://example.com/?a=1;b=2,3');
		$event->setCategories(['Work', 'a,b']);
		$event->setStatus('confirmed');
		$event->setClassification('private');
		$event->setTransparent('true');
		$event->setSequence('3');
		$event->setCreated(self::berlin('2027-01-01 00:00'));
		$event->setOrganizer('o%1@example.com', 'Jan "J" Smith, Ltd');
		$event->addAttendee('a@example.com');
		$event->addReminder('PT15M', 'Soon');
		$event->createOverride('2027-01-18');

		$builder = new TCalendarBuilder();
		$text = (new TICalWriter())->write($builder->addEvent($event)->build());
		$events = TCalendarEvent::fromCalendar((new TICalReader())->read($text));
		$this->assertCount(1, $events);
		$read = $events[0];
		$this->assertCount(1, $read->getOverrides());
		foreach (['Uid', 'Summary', 'Description', 'Location', 'Url', 'Categories', 'Status', 'Classification', 'Transparent', 'Sequence', 'Organizer', 'Attendees', 'AllDay'] as $name) {
			$this->assertSame($event->{$name}, $read->{$name}, $name);
		}
		$this->assertSame('o%1@example.com', $read->getOrganizer());
		$this->assertSame('Jan "J" Smith, Ltd', $read->getComponent()->getProperty('ORGANIZER')->getParameter('CN'));
		$this->assertSame('20261231T230000Z', (string) $read->getCreated());
		$this->assertSame('-PT15M', $read->getComponent()->getComponents('VALARM')[0]->getText('TRIGGER'));
		$this->assertSame('CONFIRMED', $read->getStatus());

		$read->setUrl(null);
		$read->setOrganizer(null);
		$read->setCategories([]);
		$read->setStatus(null);
		$read->setRecurrenceRule(null);
		$read->setCreated(null);
		$this->assertSame([null, null, [], null, null, null], [$read->getUrl(), $read->getOrganizer(), $read->getCategories(), $read->getStatus(), $read->getRecurrenceRule(), $read->getCreated()]);
	}

	public function testAnEventWithoutAUidGetsOneAndKeepsIt()
	{
		$event = new TCalendarEvent();
		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $event->getUid());
		$this->assertSame($event->getUid(), $event->getUid());
		$this->assertNotSame($event->getUid(), (new TCalendarEvent())->getUid());
	}

	public function testACopyIsSeparate()
	{
		$event = self::event();
		$event->createOverride('2027-01-18');
		$copy = clone $event;
		$copy->setSummary('Copy');
		$copy->getOverrides()[0]->setSummary('Copy');
		$this->assertSame(['Weekly review', 'Weekly review'], [$event->getSummary(), $event->getOverrides()[0]->getSummary()]);
	}

	public function testAnOverrideWithoutItsEventStandsAlone()
	{
		$calendar = (new TICalReader())->read("BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:1\nRECURRENCE-ID:20270111T090000Z\nDTSTART:20270111T090000Z\nEND:VEVENT\nEND:VCALENDAR");
		$this->assertCount(1, TCalendarEvent::fromCalendar($calendar));
	}

	public function testABuilderRefusesAZoneNobodyDefines()
	{
		$event = self::event();
		$event->setStart(TICalDateTime::fromString('20270111T090000', 'Mars/Olympus'));
		$builder = new TCalendarBuilder();
		$builder->addEvent($event);
		$this->expectException(TInvalidDataValueException::class);
		$this->expectExceptionMessage('Mars/Olympus');
		$builder->build();
	}

	public function testABuilderNamesTheCalendar()
	{
		$builder = new TCalendarBuilder();
		$builder->setProductID('-//Example//Events//EN');
		$builder->setName('Opening, hours');
		$builder->setDescription('All year');
		$builder->addComponent(new TICalComponent('VTODO'));
		$calendar = $builder->build();
		$this->assertSame(['2.0', '-//Example//Events//EN', 'Opening, hours', 'Opening, hours', 'All year'], array_map($calendar->getText(...), ['VERSION', 'PRODID', 'NAME', 'X-WR-CALNAME', 'DESCRIPTION']));
		$this->assertCount(1, $calendar->getComponents('VTODO'));
		$this->expectException(TInvalidDataValueException::class);
		$builder->setProductID('');
	}
}
