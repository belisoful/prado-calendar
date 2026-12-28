<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalDuration;
use Belisoful\Prado\Util\Calendar\ICal\TICalPeriod;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;

class TICalDateTimeTest extends PHPUnit\Framework\TestCase
{
	private static function php(string $time, string $zone): DateTimeImmutable
	{
		return new DateTimeImmutable($time, new DateTimeZone($zone));
	}

	public function testForms()
	{
		$date = TICalDateTime::fromString('20270111', 'Europe/Berlin');
		$this->assertTrue($date->getIsDate());
		$this->assertNull($date->getTimeZoneId());
		$floating = TICalDateTime::fromString('20270111T090000');
		$this->assertTrue($floating->getIsFloating());
		$utc = TICalDateTime::fromString('20270111t090000z', 'Europe/Berlin');
		$this->assertTrue($utc->getIsUtc());
		$this->assertSame('20270111T090000Z', (string) $utc);
		$zoned = TICalDateTime::fromString('20270111T090000', 'Europe/Berlin');
		$this->assertSame(['2027-01-11T09:00:00+01:00', '2027-01-11T09:00:00+00:00'], [$zoned->toDateTime()->format('c'), $utc->toDateTime()->format('c')]);
	}

	/** @dataProvider invalid */
	public function testInvalid(string $value)
	{
		$this->expectException(TInvalidDataValueException::class);
		TICalDateTime::fromString($value);
	}

	public static function invalid(): array
	{
		return array_map(fn ($value) => [$value], ['', '2027', '20270229', '20271301', '00000101', '20270111T', '20270111T240000', '20270111T096000', '20270111T0900', '2027-01-11', '20270111Z', '20270111T090000+01', "20270111T090000\n1", '２０２７0111']);
	}

	public function testALeapSecondIsReadAsTheSecondBefore()
	{
		$this->assertSame('20161231T235959Z', (string) TICalDateTime::fromString('20161231T235960Z'));
	}

	public function testPhpDates()
	{
		$this->assertSame('Europe/Berlin', TICalDateTime::fromDateTime(self::php('2027-07-01 09:00', 'europe/berlin'))->getTimeZoneId());
		foreach (['UTC', '+02:00', 'EST', 'CEST', 'CET', 'Etc/UTC'] as $zone) {
			$value = self::php('2027-07-01 09:00', $zone);
			$converted = TICalDateTime::fromDateTime($value);
			$this->assertTrue($converted->getIsUtc(), $zone);
			$this->assertSame($value->getTimestamp(), $converted->getTimestamp(), $zone);
		}
	}

	public function testTheSecondOfTwoEqualLocalTimesBecomesUtc()
	{
		$zone = new DateTimeZone('America/New_York');
		$first = self::php('2026-11-01 05:30', 'UTC')->setTimezone($zone);
		$second = self::php('2026-11-01 06:30', 'UTC')->setTimezone($zone);
		$this->assertSame('01:30', $second->format('H:i'));
		$this->assertSame('America/New_York', TICalDateTime::fromDateTime($first)->getTimeZoneId());
		$this->assertSame('20261101T063000Z', (string) TICalDateTime::fromDateTime($second));
	}

	public function testDateAndFloating()
	{
		$value = self::php('2027-01-11 23:30', 'America/New_York');
		$this->assertSame('20270111', (string) TICalDateTime::date($value));
		$this->assertSame('20270111T233000', (string) TICalDateTime::floating($value));
		$this->expectException(TInvalidDataValueException::class);
		TICalDateTime::date('11.01.2027');
	}

	public function testDatesAndFloatingTimesTakeTheDefaultZone()
	{
		$zones = new TCalendarTimeZoneResolver('Asia/Kathmandu');
		$this->assertSame('2027-01-11T00:00:00+05:45', TICalDateTime::date('2027-01-11')->toDateTime($zones)->format('c'));
		$this->assertSame('2027-01-11T09:00:00+05:45', TICalDateTime::fromString('20270111T090000')->toDateTime($zones)->format('c'));
	}

	/** @dataProvider forms */
	public function testTakingTheFormOfAnother(string $value, ?string $zone, string $model, ?string $modelZone, string $expected, ?string $expectedZone)
	{
		$result = TICalDateTime::fromString($value, $zone)->withFormOf(TICalDateTime::fromString($model, $modelZone));
		$this->assertSame([$expected, $expectedZone], [(string) $result, $result->getTimeZoneId()]);
	}

	public static function forms(): array
	{
		return [
			['20270201T080000Z', null, '20270111T090000', 'Europe/Berlin', '20270201T090000', 'Europe/Berlin'],
			['20270701T090000', 'Europe/Berlin', '20270111T090000Z', null, '20270701T070000Z', null],
			['20270701T090000', 'Europe/Berlin', '20270111T090000', 'America/New_York', '20270701T030000', 'America/New_York'],
			['20270201', null, '20270111T090000', 'Europe/Berlin', '20270201T090000', 'Europe/Berlin'],
			['20270201T090000', 'Europe/Berlin', '20270111', null, '20270201', null],
			['20270201T090000', null, '20270111T100000', 'Europe/Berlin', '20270201T090000', 'Europe/Berlin'],
			['20270201T090000Z', null, '20270111T100000', null, '20270201T090000', null],
			// The second 01:30 of the night has no local form.
			['20261101T063000Z', null, '20260101T013000', 'America/New_York', '20261101T063000Z', null],
		];
	}

	/** @dataProvider durations */
	public function testDurations(string $value, int $days, int $seconds, bool $negative, string $written)
	{
		$duration = TICalDuration::fromString($value);
		$this->assertSame([$days, $seconds, $negative, $written], [$duration->getDays(), $duration->getSeconds(), $duration->getIsNegative(), (string) $duration]);
	}

	public static function durations(): array
	{
		return [
			['P1D', 1, 0, false, 'P1D'],
			['-P2W', 14, 0, true, '-P2W'],
			['+PT1H30M', 0, 5400, false, 'PT1H30M'],
			['P15DT5H0M20S', 15, 18020, false, 'P15DT5H0M20S'],
			['PT90M', 0, 5400, false, 'PT1H30M'],
			['P1W2D', 9, 0, false, 'P9D'],
			['-PT0S', 0, 0, true, 'PT0S'],
			['PT24H', 0, 86400, false, 'PT24H'],
		];
	}

	/** @dataProvider badDurations */
	public function testBadDurations(string $value)
	{
		$this->expectException(TInvalidDataValueException::class);
		TICalDuration::fromString($value);
	}

	public static function badDurations(): array
	{
		return array_map(fn ($value) => [$value], ['', 'P', 'PT', 'P1DT', '1D', 'P1H', 'PT1D', 'P1Y', 'PT9999999999S', 'P999999999W', 'P-1D', "P1D\nX"]);
	}

	public function testADayIsNotAlwaysTwentyFourHours()
	{
		$start = TICalDateTime::fromString('20270327T120000', 'Europe/Berlin');
		$this->assertSame('20270328T120000', (string) TICalPeriod::addDuration($start, TICalDuration::fromString('P1D')));
		$this->assertSame('20270328T130000', (string) TICalPeriod::addDuration($start, TICalDuration::fromString('PT24H')));
		$this->assertSame('20270326T110000', (string) TICalPeriod::addDuration($start, TICalDuration::fromString('-P1DT1H')));
	}

	public function testAPeriodNeedsTimes()
	{
		foreach (['20270111/PT1H', '20270111T090000Z', '20270111T090000Z/-PT1H', '20270111T090000Z/20270112', 'a/b/c'] as $value) {
			try {
				TICalPeriod::fromString($value);
				$this->fail($value);
			} catch (TInvalidDataValueException $e) {
				$this->assertNotSame('', $e->getMessage());
			}
		}
	}
}
