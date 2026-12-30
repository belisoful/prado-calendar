<?php

use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Belisoful\Prado\Util\Calendar\TimeZone\TSystemTimeZone;
use Prado\Exceptions\TInvalidDataValueException;

class TCalendarTimeZoneResolverTest extends PHPUnit\Framework\TestCase
{
	/** @dataProvider names */
	public function testFindsNames(string $id, ?string $expected)
	{
		$this->assertSame($expected, TCalendarTimeZoneResolver::findName($id));
	}

	public static function names(): array
	{
		return [
			['europe/BERLIN', 'Europe/Berlin'],
			['CET', 'Europe/Brussels'],
			['/freeassociation.sourceforge.net/Tzfile/Europe/Berlin', 'Europe/Berlin'],
			['/a/America/Argentina/Ushuaia', 'America/Argentina/Ushuaia'],
			['/x/UTC', 'UTC'],
			['x/Europe/Berlin', null],
			['+02:00', null], ['EDT', null], ['Factory', null], ['', null], ['/', null], ['W. Europe Standard Time', null], ["Europe/Berlin\0", null],
		];
	}

	public function testOldNames()
	{
		$this->assertContains(TCalendarTimeZoneResolver::findName('US/Eastern'), ['US/Eastern', 'America/New_York']);
		// Debian and Ubuntu leave these names out, unless the package tzdata-legacy is installed.
		$names = array_diff(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), ['US/Eastern', 'Asia/Calcutta', 'GB', 'PRC', 'Cuba']);
		$names = array_combine(array_map(strtolower(...), $names), $names);
		$old = (new ReflectionMethod(TCalendarTimeZoneResolver::class, 'findOldNames'))->invoke(null, $names);
		$expected = ['us/eastern' => 'America/New_York', 'asia/calcutta' => 'Asia/Kolkata', 'gb' => 'Europe/London', 'prc' => 'Asia/Shanghai', 'cuba' => 'America/Havana'];
		$this->assertEquals($expected, array_intersect_key($old, $expected));
		foreach (['ist', 'pst', 'ect'] as $abbreviation) {
			$this->assertArrayNotHasKey($abbreviation, $old);
		}
	}

	public function testAnUnknownZoneIsTheDefaultAndIsListed()
	{
		$zones = new TCalendarTimeZoneResolver('Europe/Berlin');
		$this->assertSame('Asia/Tokyo', $zones->resolve('Asia/Tokyo')->getId());
		$this->assertSame('Europe/Berlin', $zones->resolve('Customized Time Zone')->getId());
		$zones->resolve('Customized Time Zone');
		$zones->resolve('7');
		$this->assertSame(['Customized Time Zone', '7'], $zones->getUnresolved());
	}

	public function testAnUnknownDefaultIsRefused()
	{
		$this->expectException(TInvalidDataValueException::class);
		new TCalendarTimeZoneResolver('Mars/Olympus');
	}

	/** @dataProvider localTimes */
	public function testLocalTimes(string $zone, string $local, string $utc)
	{
		$local = (new DateTimeImmutable($local . 'Z'))->getTimestamp();
		$day = (int) floor($local / 86400);
		$this->assertSame($utc, gmdate('Y-m-d H:i', (new TSystemTimeZone($zone))->toTimestamp($day, $local - $day * 86400)));
	}

	public static function localTimes(): array
	{
		return [
			'winter' => ['America/New_York', '2026-01-11 09:00', '2026-01-11 14:00'],
			'summer' => ['America/New_York', '2026-07-11 09:00', '2026-07-11 13:00'],
			'a skipped time' => ['America/New_York', '2026-03-08 02:30', '2026-03-08 07:30'],
			'just before the gap' => ['America/New_York', '2026-03-08 01:59', '2026-03-08 06:59'],
			'just after the gap' => ['America/New_York', '2026-03-08 03:00', '2026-03-08 07:00'],
			'a repeated time is the first' => ['America/New_York', '2026-11-01 01:30', '2026-11-01 05:30'],
			'after the overlap' => ['America/New_York', '2026-11-01 02:00', '2026-11-01 07:00'],
			'half an hour repeated' => ['Australia/Lord_Howe', '2026-04-05 01:45', '2026-04-04 14:45'],
			'a skipped day' => ['Pacific/Apia', '2011-12-30 12:00', '2011-12-30 22:00'],
			'before 1970' => ['Europe/Berlin', '1960-01-01 00:30', '1959-12-31 23:30'],
		];
	}
}
