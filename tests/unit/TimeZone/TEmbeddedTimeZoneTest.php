<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Belisoful\Prado\Util\Calendar\TimeZone\TEmbeddedTimeZone;
use Belisoful\Prado\Util\Calendar\TimeZone\TSystemTimeZone;
use Belisoful\Prado\Util\Calendar\TimeZone\TVTimeZoneBuilder;
use Prado\Exceptions\TInvalidDataValueException;

class TEmbeddedTimeZoneTest extends PHPUnit\Framework\TestCase
{
	/** Berlin the way Outlook writes it. */
	private const OUTLOOK = "BEGIN:VTIMEZONE\nTZID:%s\nBEGIN:STANDARD\nDTSTART:16010101T030000\nTZOFFSETFROM:+0200\nTZOFFSETTO:+0100\nRRULE:FREQ=YEARLY;INTERVAL=1;BYDAY=-1SU;BYMONTH=10\nEND:STANDARD\n"
		. "BEGIN:DAYLIGHT\nDTSTART:16010101T020000\nTZOFFSETFROM:+0100\nTZOFFSETTO:+0200\nRRULE:FREQ=YEARLY;INTERVAL=1;BYDAY=-1SU;BYMONTH=3\nEND:DAYLIGHT\nEND:VTIMEZONE\n";

	private const FIXED = "BEGIN:VTIMEZONE\nTZID:%s\nBEGIN:STANDARD\nDTSTART:19700101T000000\nTZOFFSETFROM:+0345\nTZOFFSETTO:+0345\nEND:STANDARD\nEND:VTIMEZONE\n";

	private static function calendar(string $zone, string $start = ''): TICalComponent
	{
		return (new TICalReader())->read("BEGIN:VCALENDAR\n{$zone}BEGIN:VEVENT\nUID:1\nDTSTART{$start}\nEND:VEVENT\nEND:VCALENDAR");
	}

	private static function zone(string $text): TEmbeddedTimeZone
	{
		return new TEmbeddedTimeZone(self::calendar(sprintf($text, 'Custom'))->getComponents('VTIMEZONE')[0]);
	}

	/** @dataProvider systemZones */
	public function testReadsWhatTheBuilderWrites(string $id, int $year)
	{
		$zone = new TEmbeddedTimeZone((new TVTimeZoneBuilder(1780272000))->build($id, $year, 2036));
		$system = new TSystemTimeZone($id);
		foreach ($system->getDateTimeZone()->getTransitions(gmmktime(0, 0, 0, 1, 2, $year), gmmktime(0, 0, 0, 12, 30, 2036)) as $transition) {
			$time = $transition['ts'];
			$this->assertSame([$system->getOffset($time - 1), $system->getOffset($time)], [$zone->getOffset($time - 1), $zone->getOffset($time)], $transition['time']);
			foreach ([$time + $transition['offset'], $time + $transition['offset'] - 1800] as $local) {
				$this->assertSame($system->toTimestamp(intdiv($local, 86400), $local % 86400), $zone->toTimestamp(intdiv($local, 86400), $local % 86400), $transition['time']);
			}
		}
		$this->assertSame($id, $zone->getId());
	}

	public static function systemZones(): array
	{
		return [['America/New_York', 1970], ['Australia/Lord_Howe', 1985], ['Pacific/Apia', 2010], ['Africa/Casablanca', 2010], ['Africa/Cairo', 2020], ['Asia/Kathmandu', 1980], ['Europe/Dublin', 2000], ['Etc/GMT+5', 2020]];
	}

	public function testAZoneFromOutlook()
	{
		$zone = self::zone(self::OUTLOOK);
		$system = new TSystemTimeZone('Europe/Berlin');
		// The second time is past the years looked at first, the third past all of them.
		foreach ([gmmktime(12, 0, 0, 7, 1, 2026), gmmktime(12, 0, 0, 7, 1, 2120)] as $time) {
			$this->assertSame(7200, $zone->getOffset($time));
			$this->assertSame(3600, $zone->getOffset($time + 180 * 86400));
			$this->assertSame($system->getOffset($time), $zone->getOffset($time));
		}
		$this->assertSame(3600, $zone->getOffset(gmmktime(12, 0, 0, 7, 1, 2300)));
	}

	public function testRulesThatEnd()
	{
		$zone = self::zone("BEGIN:VTIMEZONE\nTZID:X\nBEGIN:STANDARD\nDTSTART:20000101T000000\nTZOFFSETFROM:+0000\nTZOFFSETTO:+0100\nRRULE:FREQ=YEARLY;COUNT=2\nEND:STANDARD\n"
			. "BEGIN:DAYLIGHT\nDTSTART:20000601T000000\nTZOFFSETFROM:+0100\nTZOFFSETTO:+020030\nRRULE:FREQ=YEARLY;UNTIL=20020531T230000Z\nEND:DAYLIGHT\n"
			. "BEGIN:STANDARD\nDTSTART:20050101T000000\nTZOFFSETFROM:+0200\nTZOFFSETTO:-0300\nRDATE:20060101T000000,20070101T000000\nEND:STANDARD\nEND:VTIMEZONE\n");
		$this->assertSame([0, 3600, 7230, 3600, 7230, 7230, -10800], array_map(fn ($date) => $zone->getOffset(strtotime($date . ' UTC')), ['1999-01-01', '2000-02-01', '2000-07-01', '2001-02-01', '2001-07-01', '2002-07-01', '2008-01-01']));
	}

	/** @dataProvider unusable */
	public function testUnusableZonesAreRefused(string $observance)
	{
		$text = "BEGIN:VTIMEZONE\nTZID:%s\n{$observance}\nEND:VTIMEZONE\n";
		$zones = (new TCalendarTimeZoneResolver('Asia/Tokyo'))->withCalendar(self::calendar(sprintf($text, 'Custom')));
		$this->assertSame('Asia/Tokyo', $zones->resolve('Custom')->getId());
		$this->assertSame(['Custom'], $zones->getUnresolved());
		$this->expectException(TInvalidDataValueException::class);
		self::zone($text);
	}

	public static function unusable(): array
	{
		$standard = fn (string $lines, string $to = '+0100') => "BEGIN:STANDARD\nTZOFFSETFROM:+0000\nTZOFFSETTO:{$to}\n{$lines}\nEND:STANDARD";
		return [
			'empty' => ['X-A:1'],
			'no start' => [$standard('X-A:1')],
			'no offset' => ["BEGIN:STANDARD\nDTSTART:20000101T000000\nTZOFFSETTO:+0100\nEND:STANDARD"],
			'a bad offset' => [$standard('DTSTART:20000101T000000', '+2500')],
			'a bad rule' => [$standard("DTSTART:20000101T000000\nRRULE:FREQ=NEVER")],
			'every second' => [$standard("DTSTART:20000101T000000\nRRULE:FREQ=SECONDLY")],
			'a change every minute of a month' => [$standard("DTSTART:20000101T000000\nRRULE:FREQ=MONTHLY;BYMONTHDAY=1;BYHOUR=" . implode(',', range(0, 23)) . ';BYMINUTE=' . implode(',', range(0, 59)))],
			'a list of commas' => [$standard("DTSTART:20000101T000000\nRDATE:" . str_repeat(',', 30000))],
			'too many parts' => [implode("\n", array_fill(0, 201, $standard('DTSTART:20000101T000000')))],
		];
	}

	/** @dataProvider names */
	public function testWhereAZoneComesFrom(string $text, string $id, string $expected, int $offset, bool $preferEmbedded = false)
	{
		$zones = new TCalendarTimeZoneResolver('Asia/Tokyo');
		$zones->setPreferEmbedded($preferEmbedded);
		$zones = $zones->withCalendar(self::calendar(sprintf($text, $id)));
		$this->assertSame($expected, $zones->resolve($id)->getId());
		$this->assertSame($offset, $zones->resolve($id)->getOffset(gmmktime(0, 0, 0, 1, 1, 2026)));
		$this->assertSame([], $zones->getUnresolved());
	}

	public static function names(): array
	{
		return [
			'the system' => [self::FIXED, 'Europe/Berlin', 'Europe/Berlin', 3600],
			'the calendar, when asked' => [self::FIXED, 'Europe/Berlin', 'Europe/Berlin', 13500, true],
			'the calendar' => [self::FIXED, 'My zone', 'My zone', 13500],
			'the calendar before Windows' => [self::FIXED, 'W. Europe Standard Time', 'W. Europe Standard Time', 13500],
			'Windows' => ['', 'W. Europe Standard Time', 'Europe/Berlin', 3600],
			'Windows in America' => ['', 'Pacific Standard Time', 'America/Los_Angeles', -28800],
		];
	}

	public function testAnEventInACustomZone()
	{
		$set = TRecurrenceSet::fromCalendar(self::calendar(sprintf(self::FIXED, 'My zone'), ';TZID=My zone:20260105T090000'))[0];
		$occurrence = $set->getNextOccurrences(0)->toArray()[0];
		$this->assertSame(gmmktime(5, 15, 0, 1, 5, 2026), $occurrence->getStartTimestamp());
		$this->assertSame('20260105T090000', (string) $occurrence->getStart());
		$this->assertSame([], $set->getProblems());
	}

	public function testAZoneThatDiffersFromTheSystemIsReported()
	{
		$set = TRecurrenceSet::fromCalendar(self::calendar(sprintf(self::FIXED, 'Europe/Berlin'), ';TZID=Europe/Berlin:20260105T090000'))[0];
		$this->assertSame(['calendar_timezone_differs'], array_map(fn ($problem) => $problem->getCode(), $set->getProblems()));
		$same = TRecurrenceSet::fromCalendar(self::calendar(sprintf(self::OUTLOOK, 'Europe/Berlin'), ';TZID=Europe/Berlin:20260105T090000'))[0];
		$this->assertSame([], $same->getProblems());
	}

	public function testAWindowsZoneIsWrittenWithItsDefinition()
	{
		$calendar = self::calendar('', ';TZID=Romance Standard Time:20260105T090000');
		$this->assertSame([], (new TVTimeZoneBuilder())->addTo($calendar));
		$this->assertSame('Romance Standard Time', $calendar->getComponents('VTIMEZONE')[0]->getText('TZID'));
	}
}
