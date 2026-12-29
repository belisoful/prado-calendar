<?php

use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceLimits;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Prado\Exceptions\TInvalidDataValueException;

class TCalendarObjectTest extends PHPUnit\Framework\TestCase
{
	private static function make(string $content, string $name = '', ?TRecurrenceLimits $limits = null): TCalendarObject
	{
		return TCalendarObject::fromText(1, $name, "BEGIN:VCALENDAR\r\n" . str_replace("\n", "\r\n", $content) . "\r\nEND:VCALENDAR\r\n", $limits);
	}

	private static function event(string $lines): string
	{
		return "BEGIN:VEVENT\nUID:a\n{$lines}\nEND:VEVENT";
	}

	/** @dataProvider ranges */
	public function testRange(string $lines, ?string $start, ?string $end)
	{
		$object = self::make(self::event($lines));
		$this->assertSame($start === null ? TCalendarObject::EARLIEST : strtotime($start . ' UTC'), $object->getFirstStart());
		$this->assertSame($end === null ? TCalendarObject::UNBOUNDED : strtotime($end . ' UTC'), $object->getLastEnd());
	}

	public static function ranges(): array
	{
		return [
			'one' => ["DTSTART:20270111T090000Z\nDURATION:PT1H", '2027-01-11 09:00', '2027-01-11 10:00'],
			'whole day' => ['DTSTART;VALUE=DATE:20270111', '2027-01-11', '2027-01-12'],
			'forever' => ["DTSTART:20270111T090000Z\nRRULE:FREQ=DAILY", '2027-01-11 09:00', null],
			'count' => ["DTSTART:20270111T090000Z\nRRULE:FREQ=DAILY;COUNT=10", '2027-01-11 09:00', '2027-01-20 09:00'],
			'too long to count' => ["DTSTART:20270111T090000Z\nRRULE:FREQ=DAILY;COUNT=50000", '2027-01-11 09:00', null],
			'dates' => ["DTSTART:20270111T090000Z\nRDATE:20260101T090000Z,20280101T090000Z", '2026-01-01 09:00', '2028-01-01 09:00'],
			'no start' => ['SUMMARY:x', null, null],
			'only occurrence removed' => ["DTSTART:20270111T090000Z\nEXDATE:20270111T090000Z", null, null],
			'broken start' => ['DTSTART:tomorrow', null, null],
			'moved out of the series' => ["DTSTART:20270111T090000Z\nRRULE:FREQ=DAILY;COUNT=2\nEND:VEVENT\nBEGIN:VEVENT\nUID:a\nRECURRENCE-ID:20270112T090000Z\nDTSTART:20270601T090000Z", '2027-01-11 09:00', '2027-06-01 09:00'],
		];
	}

	public function testDetails()
	{
		$object = self::make("BEGIN:VEVENT\nUID:a\nRECURRENCE-ID:20270112T090000Z\nDTSTART:20270112T100000Z\nSUMMARY:moved\nEND:VEVENT\n" . self::event("DTSTART:20270111T090000Z\nRRULE:FREQ=DAILY\nSEQUENCE:99999999999\nDTSTAMP:never\nSUMMARY:" . str_repeat('ü', 300)));
		$this->assertSame(str_repeat('ü', 255), $object->getSummary(), 'of the event, not of a changed occurrence');
		$this->assertSame(2147483647, $object->getSequence());
		$this->assertSame(0, $object->getDtStamp());
		$this->assertTrue($object->getIsRecurring());
		$this->assertCount(1, $object->getEvent()->getOverrides());
		$object->getCalendar()->setComponents([]);
		$this->assertCount(2, $object->getCalendar()->getComponents());
		$this->assertMatchesRegularExpression('/^[0-9a-f]{40}\.ics$/', $object->getName());
		$this->assertNull(self::make("BEGIN:VTODO\nUID:a\nEND:VTODO")->getEvent());
	}

	/** @dataProvider refused */
	public function testRefused(string $code, string $content, string $name = '')
	{
		try {
			self::make($content, $name);
		} catch (TInvalidDataValueException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail('nothing was thrown');
	}

	public static function refused(): array
	{
		$event = self::event('DTSTART:20270111T090000Z');
		return [
			['calendar_object_empty', 'VERSION:2.0'],
			['calendar_object_several', $event . "\nBEGIN:VEVENT\nUID:b\nEND:VEVENT"],
			['calendar_object_several', $event . "\nBEGIN:VTODO\nUID:a\nEND:VTODO"],
			['calendar_object_component_invalid', $event . "\nBEGIN:VFREEBUSY\nUID:a\nEND:VFREEBUSY"],
			['calendar_object_uid_invalid', "BEGIN:VEVENT\nSUMMARY:x\nEND:VEVENT"],
			['calendar_object_uid_invalid', "BEGIN:VEVENT\nUID:" . str_repeat('u', 2001) . "\nEND:VEVENT"],
			['calendar_object_encoding', self::event("SUMMARY:\xff")],
			['calendar_object_encoding', self::event("SUMMARY:a\0b")],
			['calendar_object_too_large', self::event('SUMMARY:' . str_repeat('x', 1000000))],
			['calendar_object_name_invalid', $event, 'a/b'],
			['calendar_object_name_invalid', $event, "a\nb"],
			['calendar_object_name_invalid', $event, "a.ics\n"],
			['calendar_object_name_invalid', $event, 'trailing '],
			['calendar_object_name_invalid', $event, "\xff"],
			['calendar_object_name_invalid', $event, str_repeat('ü', 191)],
			['calendar_recurrence_dates_limit', self::event('DTSTART:20270111T090000Z' . str_repeat("\nRDATE:" . implode(',', array_fill(0, 100, '20270111T090000Z')), 101))],
		];
	}

	public function testSameContent()
	{
		$one = self::make(self::event("DTSTAMP:20270101T000000Z\nDTSTART:20270111T090000Z"));
		$this->assertTrue($one->hasSameContent(self::make("PRODID:-//Some very long name that a program folds\n  onto the next line\n" . self::event("DTSTAMP:20280101T000000Z\nDTSTART:20270111T090000Z"))));
		$this->assertFalse($one->hasSameContent(self::make(self::event("DTSTAMP:20270101T000000Z\nDTSTART:20270111T100000Z"))));
	}

	/** @dataProvider invalidInfo */
	public function testInvalidInfo(string $property, string $value)
	{
		$info = new TCalendarInfo();
		$this->expectException(TInvalidDataValueException::class);
		$info->{$property} = $value;
	}

	public static function invalidInfo(): array
	{
		return [
			['Name', str_repeat('x', 191)], ['Name', "\xff"], ['Owner', "a\0b"], ['Description', str_repeat('x', 10001)],
			['Color', 'red;background:url(x)'], ['Color', '#12'], ['TimeZone', 'Mars/Olympus'],
		];
	}
}
