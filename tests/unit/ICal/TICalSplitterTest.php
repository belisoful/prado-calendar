<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalLimits;
use Belisoful\Prado\Util\Calendar\ICal\TICalSplitter;
use Prado\Exceptions\TInvalidDataValueException;

class TICalSplitterTest extends PHPUnit\Framework\TestCase
{
	private const TEXT = <<<'ICS'
		BEGIN:VCALENDAR
		VERSION:2.0
		METHOD:PUBLISH
		BEGIN:VEVENT
		UID:a
		DTSTART;TZID="Zone:1":20270111T090000
		END:VEVENT
		BEGIN:VEVENT
		UID:b
		DTSTART:20270111T090000Z
		BEGIN:VALARM
		UID:alarm
		END:VALARM
		END:VEVENT
		BEGIN:VEVENT
		UID:a
		RECURRENCE-ID;TZID=Zone2:20270118T090000
		END:VEVENT
		BEGIN:VTODO
		SUMMARY:no uid
		bad line
		END:VTODO
		BEGIN:VTIMEZONE
		TZID:Zone:1
		END:VTIMEZONE
		BEGIN:VTIMEZONE
		TZID:Zone2
		END:VTIMEZONE
		BEGIN:VTIMEZONE
		TZID:Unused
		END:VTIMEZONE
		BEGIN:VEVENT
		UID:cut
		BEGIN:VEVENT
		UID:last
		END:VEVENT
		END:VCALENDAR
		ICS;

	private static function describe(TICalComponent $calendar): string
	{
		return implode(' ', array_map(fn ($component) => $component->getName() . '=' . ($component->getText('UID') ?? $component->getText('TZID')), $calendar->getComponents()));
	}

	public function testGroupsByUidWithTheZonesNeeded()
	{
		$splitter = new TICalSplitter();
		$groups = iterator_to_array($splitter->split(self::TEXT), false);
		$this->assertSame([
			'VTIMEZONE=Zone:1 VTIMEZONE=Zone2 VEVENT=a VEVENT=a',
			'VEVENT=b',
			'VTODO=',
			'VEVENT=last',
		], array_map(self::describe(...), $groups));
		$this->assertSame('PUBLISH', $groups[1]->getText('METHOD'));
		$this->assertCount(1, $groups[1]->getComponents()[0]->getComponents());
		$this->assertSame([[21, 'calendar_line_malformed'], [0, 'calendar_component_unfinished']], array_map(fn ($problem) => [$problem->getLine(), $problem->getCode()], $splitter->getProblems()));
	}

	public function testLimitsAndMissingCalendars()
	{
		$splitter = new TICalSplitter();
		$limits = new TICalLimits();
		$limits->setMaxComponents(3);
		$splitter->setLimits($limits);
		foreach ([self::TEXT => 'components', 'nothing' => 'no calendar'] as $text => $message) {
			try {
				iterator_to_array($splitter->split($text), false);
				$this->fail($message);
			} catch (TInvalidDataValueException $e) {
				$this->assertStringContainsString($message, $e->getMessage());
			}
		}
	}

	public function testStrict()
	{
		$splitter = new TICalSplitter();
		$splitter->setStrict(true);
		$this->expectException(TInvalidDataValueException::class);
		iterator_to_array($splitter->split(self::TEXT), false);
	}
}
