<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceLimits;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;
use Belisoful\Prado\Util\Calendar\TFreeBusyCalculator;
use Belisoful\Prado\Util\Calendar\TFreeBusyPeriod;
use Belisoful\Prado\Util\Calendar\TFreeBusyType;
use Prado\Exceptions\TInvalidDataValueException;

class TFreeBusyCalculatorTest extends PHPUnit\Framework\TestCase
{
	/** @return string[] */
	private static function show(array $periods): array
	{
		return array_map(fn (TFreeBusyPeriod $period) => gmdate('d H:i', $period->getStart()) . '-' . gmdate('d H:i', $period->getEnd()) . ' ' . $period->getType()->value, $periods);
	}

	private static function calculate(string $events, ?TRecurrenceLimits $limits = null): array
	{
		$sets = TRecurrenceSet::fromCalendar((new TICalReader())->read("BEGIN:VCALENDAR\n{$events}END:VCALENDAR"), null, $limits);
		[$from, $to] = [gmmktime(0, 0, 0, 1, 5, 2026), gmmktime(0, 0, 0, 1, 8, 2026)];
		return (new TFreeBusyCalculator())->calculate(TRecurrenceSet::query($sets, $from, $to), $from, $to);
	}

	private static function event(string $start, string $duration, string $lines = 'X-A:1'): string
	{
		return 'BEGIN:VEVENT' . "\nUID:" . md5($start . $duration . $lines) . "\nDTSTART:{$start}\nDURATION:{$duration}\n{$lines}\nEND:VEVENT\n";
	}

	public function testBusyTime()
	{
		$this->assertSame([
			'05 00:00-05 01:00 BUSY',
			'05 09:00-05 12:00 BUSY',
			'05 11:00-05 14:00 BUSY-TENTATIVE',
			'06 09:00-06 10:00 BUSY',
			'07 23:00-08 00:00 BUSY',
		], self::show(self::calculate(
			self::event('20260104T230000Z', 'PT2H')
			. self::event('20260105T100000Z', 'PT2H')
			. self::event('20260105T090000Z', 'PT1H')
			. self::event('20260105T110000Z', 'PT3H', 'STATUS:TENTATIVE')
			. self::event('20260105T150000Z', 'PT1H', 'STATUS:CANCELLED')
			. self::event('20260105T170000Z', 'PT1H', 'TRANSP:TRANSPARENT')
			. self::event('20260105T190000Z', 'PT0S')
			. self::event('20260106T090000Z', 'PT1H', 'STATUS:CONFIRMED')
			. self::event('20260107T230000Z', 'P1D')
		)));
	}

	public function testMissingOccurrencesCountAsBusy()
	{
		$limits = new TRecurrenceLimits();
		$limits->setMaxOccurrences(2);
		$this->assertSame(['05 09:00-05 09:10 BUSY', '05 10:00-05 10:10 BUSY', '05 11:00-08 00:00 BUSY'], self::show(self::calculate(self::event('20260105T090000Z', 'PT10M', 'RRULE:FREQ=HOURLY'), $limits)));
	}

	public function testRoundTrip()
	{
		$periods = [new TFreeBusyPeriod(3600, 7200), new TFreeBusyPeriod(7000, 9000, TFreeBusyType::Tentative), new TFreeBusyPeriod(86400, 90000), new TFreeBusyPeriod(90000, 93600, TFreeBusyType::Unavailable)];
		$calculator = new TFreeBusyCalculator();
		$component = $calculator->createComponent($periods, 0, 100000);
		$text = (new TICalWriter())->write($component);
		$this->assertStringContainsString("FREEBUSY;FBTYPE=BUSY:19700101T010000Z/19700101T020000Z,19700102T000000Z/19700102T010000Z\r\n", str_replace("\r\n ", '', $text));
		$this->assertStringContainsString("DTEND:19700102T034640Z\r\n", $text);
		$read = (new TICalReader())->read("BEGIN:VCALENDAR\r\n{$text}END:VCALENDAR")->getComponents()[0];
		$this->assertEquals($periods, $calculator->readComponent($read));
	}

	public function testReadingOtherKinds()
	{
		$text = "BEGIN:VCALENDAR\nBEGIN:VFREEBUSY\nFREEBUSY;FBTYPE=FREE:20260105T090000Z/PT1H\nFREEBUSY:20260105T100000Z/PT1H,20260105T103000Z/PT1H\nFREEBUSY;FBTYPE=X-GONE:20260105T113000Z/PT1H\nEND:VFREEBUSY\nEND:VCALENDAR";
		$this->assertSame(['05 10:00-05 12:30 BUSY'], self::show((new TFreeBusyCalculator())->readComponent((new TICalReader())->read($text)->getComponents()[0])));
	}

	/** @dataProvider unreadable */
	public function testUnreadableTimeIsRefused(string $value)
	{
		$component = (new TICalReader())->read("BEGIN:VCALENDAR\nBEGIN:VFREEBUSY\nFREEBUSY:{$value}\nEND:VFREEBUSY\nEND:VCALENDAR")->getComponents()[0];
		$this->expectException(TInvalidDataValueException::class);
		(new TFreeBusyCalculator())->readComponent($component);
	}

	public static function unreadable(): array
	{
		return [['20260105T100000Z/PT1H,later'], [str_repeat(',', 20001)]];
	}
}
