<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\ICal\TICalWriter;
use Belisoful\Prado\Util\Calendar\TimeZone\TSystemTimeZone;
use Belisoful\Prado\Util\Calendar\TimeZone\TVTimeZoneBuilder;

require_once __DIR__ . '/../../test_tools/VTimeZoneEvaluator.php';

class TVTimeZoneBuilderTest extends PHPUnit\Framework\TestCase
{
	/** 2026-06-01, so the result does not depend on the day the tests run. */
	private const NOW = 1780272000;

	private static function write(string $zone, int $first, ?int $last = null): string
	{
		return (new TICalWriter())->write((new TVTimeZoneBuilder(self::NOW))->build($zone, $first, $last));
	}

	/**
	 * Compares the offsets a subscriber finds with those PHP has, around every change.
	 * @dataProvider zones
	 */
	public function testGivesTheOffsetsOfTheZone(string $id, int $year, int $lastYear = 2036)
	{
		$evaluator = new VTimeZoneEvaluator((new TVTimeZoneBuilder(self::NOW))->build($id, $year, $lastYear), $lastYear);
		$zone = new TSystemTimeZone($id);
		$start = gmmktime(0, 0, 0, 1, 1, $year);
		$instants = [$start];
		foreach ($zone->getDateTimeZone()->getTransitions($start, gmmktime(0, 0, 0, 12, 30, $lastYear)) ?: [] as $transition) {
			array_push($instants, max($start, $transition['ts'] - 1), $transition['ts'], $transition['ts'] + 1);
		}
		foreach ($instants as $instant) {
			$this->assertSame($zone->getOffset($instant), $evaluator->getOffset($instant), gmdate('c', $instant));
		}
	}

	public static function zones(): array
	{
		return [
			['America/New_York', 2026], ['America/New_York', 1970], ['America/New_York', 2027, 2060], ['Europe/Berlin', 1996], ['Europe/Dublin', 2000],
			['Asia/Tokyo', 2026], ['Asia/Kathmandu', 1980], ['Australia/Lord_Howe', 2026], ['Pacific/Apia', 2010], ['Pacific/Apia', 2026],
			['Africa/Casablanca', 2010], ['Africa/Casablanca', 2026, 2045], ['Africa/Cairo', 2026], ['America/Santiago', 2026], ['America/Nuuk', 2020],
			['Asia/Tehran', 2015], ['Asia/Jerusalem', 2026], ['Asia/Gaza', 2026], ['America/Caracas', 2000], ['Africa/Monrovia', 1965],
			['UTC', 2026], ['CET', 2026], ['EST', 2026], ['Etc/GMT+5', 2026], ['America/New_York', 1901],
		];
	}

	public function testAYearlyPatternIsShort()
	{
		$this->assertSame(implode("\r\n", [
			'BEGIN:VTIMEZONE',
			'TZID:Europe/Berlin',
			'BEGIN:DAYLIGHT',
			'DTSTART:20260329T020000',
			'TZOFFSETFROM:+0100',
			'TZOFFSETTO:+0200',
			'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
			'TZNAME:CEST',
			'END:DAYLIGHT',
			'BEGIN:STANDARD',
			'DTSTART:20261025T030000',
			'TZOFFSETFROM:+0200',
			'TZOFFSETTO:+0100',
			'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
			'TZNAME:CET',
			'END:STANDARD',
			'END:VTIMEZONE',
			'',
		]), self::write('Europe/Berlin', 2027));
	}

	public function testAZoneWithoutAPatternIsListed()
	{
		// The clocks of Egypt go back at the end of the last Thursday of October, which can be 1 November.
		$text = self::write('Africa/Cairo', 2027);
		$this->assertStringNotContainsString('RRULE', $text);
		$this->assertStringContainsString("\r\nRDATE:2036", $text);
		$this->assertStringNotContainsString("\r\nRDATE:2037", $text);
	}

	public function testAFixedZoneHasOneObservance()
	{
		$this->assertSame(1, substr_count(self::write('Asia/Tokyo', 2027), 'BEGIN:STANDARD'));
		$this->assertStringNotContainsString('DAYLIGHT', self::write('Asia/Tokyo', 2027));
	}

	public function testAddsWhatACalendarUsesAndLacks()
	{
		$calendar = (new TICalReader())->read(implode("\n", [
			'BEGIN:VCALENDAR',
			'BEGIN:VTIMEZONE', 'TZID:Asia/Tokyo', 'END:VTIMEZONE',
			'BEGIN:VEVENT', 'DTSTART;TZID=Europe/Berlin:20270111T090000', 'DTEND;TZID=Asia/Tokyo:20270111T190000', 'RDATE;TZID=Nowhere:20270111T090000',
			'BEGIN:VALARM', 'X-AT;TZID=/vendor.example/2020/America/Argentina/Ushuaia:20270111T090000', 'END:VALARM', 'END:VEVENT', 'END:VCALENDAR',
		]));
		$builder = new TVTimeZoneBuilder(self::NOW);
		$this->assertSame(['Nowhere'], $builder->addTo($calendar));
		$this->assertSame(['Nowhere'], $builder->addTo($calendar));
		$this->assertSame(
			['Europe/Berlin', '/vendor.example/2020/America/Argentina/Ushuaia', 'Asia/Tokyo'],
			array_map(fn ($zone) => $zone->getText('TZID'), $calendar->getComponents('VTIMEZONE'))
		);
		$this->assertSame('VEVENT', $calendar->getComponents()[3]->getName());
	}
}
