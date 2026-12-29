<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalReader;
use Belisoful\Prado\Util\Calendar\Recurrence\TOccurrenceList;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceLimits;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceSet;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;

class TRecurrenceSetTest extends PHPUnit\Framework\TestCase
{
	/** @return TRecurrenceSet[] */
	private static function sets(string $events, string $zone = 'UTC', ?TRecurrenceLimits $limits = null): array
	{
		return TRecurrenceSet::fromCalendar((new TICalReader())->read("BEGIN:VCALENDAR\n{$events}\nEND:VCALENDAR"), new TCalendarTimeZoneResolver($zone), $limits);
	}

	private static function set(string $lines, string $zone = 'UTC', ?TRecurrenceLimits $limits = null): TRecurrenceSet
	{
		return self::sets("BEGIN:VEVENT\nUID:1\n{$lines}\nEND:VEVENT", $zone, $limits)[0];
	}

	/** @return string[] the start and end of each occurrence, as the event writes them */
	private static function times(TOccurrenceList $list): array
	{
		return array_map(fn ($occurrence) => $occurrence->getStart() . '/' . $occurrence->getEnd(), $list->toArray());
	}

	private static function at(string $time): int
	{
		return (new DateTimeImmutable($time, new DateTimeZone('UTC')))->getTimestamp();
	}

	/** @dataProvider events */
	public function testNextOccurrences(string $lines, array $expected, bool $ends = true)
	{
		$list = self::set($lines)->getNextOccurrences(self::at('1990-01-01'), count($expected) + (int) $ends);
		$this->assertSame($expected, self::times($list));
		$this->assertFalse($list->getIsTruncated());
	}

	public static function events(): array
	{
		$ny = ';TZID=America/New_York:';
		return [
			'a single event' => ["DTSTART{$ny}20260105T090000\nDTEND{$ny}20260105T100000", ['20260105T090000/20260105T100000']],
			'without an end' => ['DTSTART:20260105T090000Z', ['20260105T090000Z/20260105T090000Z']],
			'a whole day' => ['DTSTART;VALUE=DATE:20260105', ['20260105/20260106']],
			'an end in another zone' => ["DTSTART{$ny}20260105T090000\nDTEND;TZID=Europe/Berlin:20260105T220000", ['20260105T090000/20260105T220000']],
			'rule and dates together' => [
				"DTSTART:20260105T090000Z\nDURATION:PT1H\nRRULE:FREQ=DAILY;COUNT=3\nRDATE:20260104T120000Z,20260106T090000Z,20260201T090000Z\nEXDATE:20260107T090000Z",
				['20260104T120000Z/20260104T130000Z', '20260105T090000Z/20260105T100000Z', '20260106T090000Z/20260106T100000Z', '20260201T090000Z/20260201T100000Z'],
			],
			'a date with its own length' => [
				"DTSTART:20260105T090000Z\nDURATION:PT1H\nRDATE;VALUE=PERIOD:20260106T090000Z/PT3H,20260107T090000Z/20260107T093000Z",
				['20260105T090000Z/20260105T100000Z', '20260106T090000Z/20260106T120000Z', '20260107T090000Z/20260107T093000Z'],
			],
			'the start does not match the rule and counts' => ["DTSTART:20260106T090000Z\nRRULE:FREQ=WEEKLY;BYDAY=MO;COUNT=3", ['20260106T090000Z/20260106T090000Z', '20260112T090000Z/20260112T090000Z', '20260119T090000Z/20260119T090000Z']],
			'a skipped time moves, and is one with the time it becomes' => [
				"DTSTART{$ny}20260307T023000\nRRULE:FREQ=DAILY;BYHOUR=2,3;BYMINUTE=30;COUNT=5",
				['20260307T023000/20260307T023000', '20260307T033000/20260307T033000', '20260308T033000/20260308T033000', '20260309T023000/20260309T023000', '20260309T033000/20260309T033000'],
			],
			'skipped times stay in order' => [
				"DTSTART{$ny}20260308T014500\nRRULE:FREQ=MINUTELY;INTERVAL=45;COUNT=5",
				['20260308T014500/20260308T014500', '20260308T031500/20260308T031500', '20260308T033000/20260308T033000', '20260308T040000/20260308T040000', '20260308T044500/20260308T044500'],
			],
			'an hourly rule when clocks go back' => [
				"DTSTART{$ny}20261101T000000\nRRULE:FREQ=HOURLY;COUNT=4",
				['20261101T000000/20261101T000000', '20261101T010000/20261101T010000', '20261101T020000/20261101T020000', '20261101T030000/20261101T030000'],
			],
			'an end is exact and a duration is nominal' => [
				"DTSTART{$ny}20260307T120000\nDURATION:P1D\nRRULE:FREQ=DAILY;COUNT=2",
				['20260307T120000/20260308T120000', '20260308T120000/20260309T120000'],
			],
			'an exact end over a clock change' => [
				"DTSTART{$ny}20260306T120000\nDTEND{$ny}20260307T120000\nRRULE:FREQ=DAILY;COUNT=2",
				['20260306T120000/20260307T120000', '20260307T120000/20260308T130000'],
			],
			'until is a day' => ["DTSTART{$ny}20260105T200000\nRRULE:FREQ=DAILY;UNTIL=20260106", ['20260105T200000/20260105T200000', '20260106T200000/20260106T200000']],
			'until is included' => ["DTSTART{$ny}20260105T200000\nRRULE:FREQ=DAILY;UNTIL=20260107T010000Z", ['20260105T200000/20260105T200000', '20260106T200000/20260106T200000']],
			'whole days with times in the exceptions' => ["DTSTART;VALUE=DATE:20260105\nRRULE:FREQ=DAILY;UNTIL=20260108T000000Z\nEXDATE:20260106T000000Z", ['20260105/20260106', '20260107/20260108', '20260108/20260109']],
			'a minutely rule of whole days' => ["DTSTART;VALUE=DATE:20260105\nRRULE:FREQ=HOURLY;COUNT=2", ['20260105/20260106', '20260106/20260107']],
			'no occurrence is left' => ["DTSTART:20260105T090000Z\nRRULE:FREQ=DAILY;COUNT=1\nEXDATE:20260105T090000Z", []],
			'an end before the start' => ["DTSTART:20260105T090000Z\nDTEND:20260105T080000Z", ['20260105T090000Z/20260105T090000Z']],
			'a broken rule' => ["DTSTART:20260105T090000Z\nRRULE:FREQ=OFTEN", ['20260105T090000Z/20260105T090000Z']],
		];
	}

	public function testTheWindow()
	{
		$set = self::set("DTSTART:20200106T090000Z\nDURATION:PT2H\nRRULE:FREQ=WEEKLY");
		$this->assertSame(['20260105T090000Z/20260105T110000Z', '20260112T090000Z/20260112T110000Z'], self::times($set->getOccurrences(self::at('2026-01-05 10:59'), self::at('2026-01-12 09:01'))));
		$this->assertCount(0, $set->getOccurrences(self::at('2026-01-05 11:00'), self::at('2026-01-12 09:00')));
		$moment = self::set('DTSTART:20260105T090000Z');
		$this->assertCount(1, $moment->getOccurrences(self::at('2026-01-05 09:00'), self::at('2026-01-05 09:01')));
		$this->assertCount(0, $moment->getOccurrences(self::at('2026-01-05 08:00'), self::at('2026-01-05 09:00')));
	}

	/** @dataProvider badWindows */
	public function testBadWindows(string $code, int $from, int $to)
	{
		try {
			TRecurrenceSet::query([], $from, $to);
			$this->fail("expected {$code}");
		} catch (TInvalidDataValueException $e) {
			$this->assertSame($code, $e->getErrorCode());
		}
	}

	public static function badWindows(): array
	{
		return [
			['calendar_recurrence_window_empty', 100, 100],
			['calendar_recurrence_window_long', 0, 1831 * 86400],
			['calendar_recurrence_window_long', 0, PHP_INT_MAX],
			['calendar_recurrence_window_long', PHP_INT_MIN, PHP_INT_MIN + 100],
		];
	}

	public function testWholeDaysAndFloatingTimesAreInTheZoneOfTheViewer()
	{
		$lines = 'DTSTART;VALUE=DATE:20260105';
		$this->assertSame(self::at('2026-01-05 05:00'), self::set($lines, 'America/New_York')->getNextOccurrences(0)->toArray()[0]->getStartTimestamp());
		$this->assertSame(self::at('2026-01-04 15:00'), self::set($lines, 'Asia/Tokyo')->getNextOccurrences(0)->toArray()[0]->getStartTimestamp());
		$this->assertCount(1, self::set($lines, 'Asia/Tokyo')->getOccurrences(self::at('2026-01-04 15:00'), self::at('2026-01-04 15:01')));
		$floating = self::set("DTSTART:20260705T090000\nDURATION:PT1H", 'America/New_York')->getNextOccurrences(0)->toArray()[0];
		$this->assertSame(self::at('2026-07-05 13:00'), $floating->getStartTimestamp());
		$this->assertSame(['20260705T090000', '20260705T100000'], [(string) $floating->getStart(), (string) $floating->getEnd()]);
	}

	private const SERIES = "BEGIN:VEVENT\nUID:1\nDTSTART;TZID=Europe/Berlin:20260302T090000\nDURATION:PT1H\nRRULE:FREQ=WEEKLY;COUNT=6\nSUMMARY:Series\nEND:VEVENT\n";

	private static function change(string $id, string $lines, string $parameters = ''): string
	{
		return "BEGIN:VEVENT\nUID:1\nRECURRENCE-ID{$parameters}:{$id}\n{$lines}\nEND:VEVENT\n";
	}

	public function testChangedOccurrences()
	{
		$sets = self::sets(self::SERIES
			. self::change('20260309T080000Z', "DTSTART:20260601T100000Z\nSUMMARY:Moved out")
			. self::change('20260316T080000Z', "DTSTART;VALUE=DATE:20260317\nSUMMARY:Whole day")
			. self::change('20260323', "DTSTART;TZID=Europe/Berlin:20260322T090000\nSTATUS:CANCELLED\nSUMMARY:Off", ';VALUE=DATE')
			. self::change('20270101T080000Z', "DTSTART:20260304T080000Z\nSUMMARY:Never made by the rule"));
		$this->assertCount(1, $sets);
		$list = $sets[0]->getOccurrences(self::at('2026-03-01'), self::at('2026-04-10'));
		$this->assertSame([
			['20260302T090000', 'Series', '20260302T090000'],
			['20260304T080000Z', 'Never made by the rule', '20270101T090000'],
			['20260317', 'Whole day', '20260316T090000'],
			['20260322T090000', 'Off', '20260323T090000'],
			['20260330T090000', 'Series', '20260330T090000'],
			['20260406T090000', 'Series', '20260406T090000'],
		], array_map(fn ($occurrence) => [(string) $occurrence->getStart(), $occurrence->getEvent()->getSummary(), (string) $occurrence->getRecurrenceId()], $list->toArray()));
		$this->assertSame(['Moved out'], array_map(fn ($occurrence) => $occurrence->getEvent()->getSummary(), $sets[0]->getOccurrences(self::at('2026-06-01'), self::at('2026-06-02'))->toArray()));
		$this->assertSame('20260304T080000Z', (string) $sets[0]->getNextOccurrences(self::at('2026-03-03'))->toArray()[0]->getStart());
	}

	public function testAChangeToAllLaterOccurrences()
	{
		$set = self::sets(self::SERIES
			. self::change('20260316T080000Z', "DTSTART;TZID=Europe/Berlin:20260317T140000\nDURATION:PT2H\nSUMMARY:New", ';RANGE=THISANDFUTURE')
			. self::change('20260330T070000Z', "DTSTART;TZID=Europe/Berlin:20260330T090000\nSUMMARY:Own change"))[0];
		$expected = ['20260302T090000/20260302T100000', '20260309T090000/20260309T100000', '20260317T140000/20260317T160000', '20260324T140000/20260324T160000', '20260330T090000/20260330T090000', '20260407T140000/20260407T160000'];
		$this->assertSame($expected, self::times($set->getOccurrences(self::at('2026-01-01'), self::at('2027-01-01'))));
		$this->assertSame([$expected[3]], self::times($set->getOccurrences(self::at('2026-03-24'), self::at('2026-03-25'))));
		$this->assertSame([], self::times($set->getOccurrences(self::at('2026-03-23'), self::at('2026-03-24'))));
		$this->assertSame(array_slice($expected, 3, 2), self::times($set->getNextOccurrences(self::at('2026-03-18'), 2)));
	}

	public function testAChangeInUtcKeepsTheLocalTimeOfLaterOccurrences()
	{
		$set = self::sets(self::SERIES . self::change('20260316T080000Z', "DTSTART:20260316T090000Z\nDTEND:20260316T100000Z", ';RANGE=THISANDFUTURE'))[0];
		$list = $set->getOccurrences(self::at('2026-04-06'), self::at('2026-04-07'));
		$this->assertSame(self::at('2026-04-06 08:00'), $list->toArray()[0]->getStartTimestamp());
		$this->assertSame(self::at('2026-04-06 09:00'), $list->toArray()[0]->getEndTimestamp());
	}

	public function testTheLastOfTwoChangesToOneOccurrenceCounts()
	{
		$change = fn (int $sequence, string $name) => self::change('20260309T080000Z', "DTSTART:20260309T080000Z\nSEQUENCE:{$sequence}\nSUMMARY:{$name}");
		foreach ([$change(2, 'new') . $change(1, 'old'), $change(1, 'old') . $change(2, 'new'), $change(1, 'old') . $change(1, 'new')] as $changes) {
			$list = self::sets(self::SERIES . $changes)[0]->getOccurrences(self::at('2026-03-09'), self::at('2026-03-10'));
			$this->assertSame(['new'], array_map(fn ($occurrence) => $occurrence->getEvent()->getSummary(), $list->toArray()));
		}
	}

	public function testChangesWithoutTheirEvent()
	{
		$sets = self::sets(self::change('20260309T080000Z', 'DTSTART:20260309T080000Z') . self::change('20260316T080000Z', 'DTSTART:20260316T080000Z'));
		$this->assertCount(2, TRecurrenceSet::query($sets, self::at('2026-03-01'), self::at('2026-04-01')));
	}

	/** @dataProvider problems */
	public function testProblemsAreListed(string $code, string $lines, int $occurrences = 1)
	{
		$set = self::set($lines);
		$this->assertContains($code, array_map(fn ($problem) => $problem->getCode(), $set->getProblems()));
		$this->assertCount($occurrences, $set->getNextOccurrences(0, 1));
	}

	public static function problems(): array
	{
		$start = 'DTSTART;TZID=Europe/Berlin:20260105T090000';
		return [
			['calendar_event_start_required', 'SUMMARY:No start', 0],
			['calendar_datetime_invalid', 'DTSTART:yesterday', 0],
			['calendar_rrule_part_invalid', "{$start}\nRRULE:FREQ=OFTEN"],
			['calendar_rrule_part_unknown', "{$start}\nRRULE:RSCALE=CHINESE;FREQ=YEARLY"],
			['calendar_recurrence_rules_several', "{$start}\nRRULE:FREQ=DAILY\nRRULE:FREQ=WEEKLY"],
			['calendar_recurrence_exrule', "{$start}\nRRULE:FREQ=DAILY\nEXRULE:FREQ=WEEKLY"],
			['calendar_recurrence_until_form', "{$start}\nRRULE:FREQ=DAILY;UNTIL=20270101"],
			['calendar_recurrence_start_unmatched', "{$start}\nRRULE:FREQ=DAILY;BYHOUR=10"],
			['calendar_datetime_invalid', "{$start}\nEXDATE:20260105T090000Z,never"],
			['calendar_event_end_early', "{$start}\nDURATION:-PT1H"],
			['calendar_event_end_form', "{$start}\nDTEND;VALUE=DATE:20260106"],
			['calendar_timezone_unresolved', 'DTSTART;TZID=Mars/Olympus:20260105T090000'],
		];
	}

	public function testAGoodEventHasNoProblems()
	{
		foreach (self::sets(self::SERIES . self::change('20260309T080000Z', 'DTSTART:20260309T080000Z')) as $set) {
			$this->assertSame([], $set->getProblems());
		}
	}

	public function testABrokenChangeDoesNotSpoilTheCalendar()
	{
		$set = self::sets(self::SERIES . self::change('sometime', 'DTSTART:20260309T080000Z'))[0];
		$this->assertCount(6, $set->getNextOccurrences(0, 10));
		$this->assertSame('calendar_datetime_invalid', $set->getProblems()[0]->getCode());
	}

	/** @dataProvider ranges */
	public function testRange(string $events, ?array $expected)
	{
		$this->assertSame($expected, self::sets($events)[0]->getRange());
	}

	public static function ranges(): array
	{
		$event = fn (string $lines) => "BEGIN:VEVENT\nUID:1\nDTSTART:20260105T090000Z\nDURATION:PT1H\n{$lines}\nEND:VEVENT\n";
		$start = self::at('2026-01-05 09:00');
		return [
			[$event('SUMMARY:One'), [$start, $start + 3600]],
			[$event('RRULE:FREQ=DAILY'), [$start, null]],
			[$event('RRULE:FREQ=DAILY;COUNT=3'), [$start, $start + 2 * 86400 + 3600]],
			[$event("RRULE:FREQ=DAILY;COUNT=3\nEXDATE:20260105T090000Z\nRDATE:20250105T090000Z,20270105T090000Z"), [self::at('2025-01-05 09:00'), self::at('2027-01-05 10:00')]],
			[$event("RRULE:FREQ=DAILY;COUNT=1\nEXDATE:20260105T090000Z"), null],
			[$event('RRULE:FREQ=DAILY;COUNT=2') . self::change('20260106T090000Z', "DTSTART:20250101T000000Z\nDTEND:20280101T000000Z"), [self::at('2025-01-01'), self::at('2028-01-01')]],
		];
	}

	public function testTheRangeOfARuleWithUntilIsLongEnough()
	{
		[$start, $end] = self::set("DTSTART;VALUE=DATE:20260105\nDURATION:P3D\nRRULE:FREQ=DAILY;UNTIL=20260110", 'Pacific/Honolulu')->getRange();
		$this->assertSame(self::at('2026-01-05 10:00'), $start);
		$this->assertGreaterThanOrEqual(self::at('2026-01-13 10:00'), $end);
		$this->assertLessThan(self::at('2026-01-20'), $end);
	}

	public function testLimitsEndTheSearchAndSaySo()
	{
		$limits = new TRecurrenceLimits();
		$limits->setMaxOccurrences('10');
		$set = self::set("DTSTART:20260105T090000Z\nRRULE:FREQ=DAILY", 'UTC', $limits);
		$list = $set->getOccurrences(self::at('2026-02-01'), self::at('2026-03-01'));
		$this->assertCount(10, $list);
		$this->assertSame([['1', self::at('2026-02-11 09:00')]], $list->getTruncations());
		$this->assertFalse($set->getOccurrences(self::at('2026-02-01'), self::at('2026-02-11'))->getIsTruncated());
		$this->assertCount(10, $set->getNextOccurrences(0, 50));

		$limits = new TRecurrenceLimits();
		$limits->setMaxSteps(100);
		$set = self::set("DTSTART:20200105T090000Z\nRRULE:FREQ=DAILY;COUNT=5000", 'UTC', $limits);
		$list = $set->getOccurrences(self::at('2026-02-01'), self::at('2026-03-01'));
		$this->assertCount(0, $list);
		$this->assertSame([['1', self::at('2026-02-01')]], $list->getTruncations());
		$this->assertNull($set->getRange()[1]);
	}

	public function testLimitsOfAWholeQuery()
	{
		$events = '';
		for ($i = 0; $i < 5; $i++) {
			$events .= "BEGIN:VEVENT\nUID:{$i}\nDTSTART:20260105T090000Z\nRRULE:FREQ=DAILY\nEND:VEVENT\n";
		}
		$limits = new TRecurrenceLimits();
		$limits->setMaxTotalOccurrences(25);
		$list = TRecurrenceSet::query(self::sets($events), self::at('2026-02-01'), self::at('2026-02-11'), $limits);
		$this->assertCount(25, $list);
		$this->assertSame(['2', '3', '4'], array_column($list->getTruncations(), 0));
		$limits = new TRecurrenceLimits();
		$limits->setMaxTotalSteps(30);
		$this->assertTrue(TRecurrenceSet::query(self::sets($events), self::at('2026-02-01'), self::at('2026-02-11'), $limits)->getIsTruncated());
		$this->assertCount(50, TRecurrenceSet::query(self::sets($events), self::at('2026-02-01'), self::at('2026-02-11')));
	}

	public function testTooManyDatesOrChangesAreRefused()
	{
		$limits = new TRecurrenceLimits();
		$limits->setMaxDates(2);
		$limits->setMaxOverrides(1);
		$dates = "BEGIN:VEVENT\nUID:1\nDTSTART:20260105T090000Z\nRDATE:20260106T090000Z,20260107T090000Z\nEXDATE:20260107T090000Z\nEND:VEVENT";
		$changes = self::SERIES . self::change('20260309T080000Z', 'DTSTART:20260309T080000Z') . self::change('20260316T080000Z', 'DTSTART:20260316T080000Z');
		foreach (['calendar_recurrence_dates_limit' => $dates, 'calendar_recurrence_overrides_limit' => $changes] as $code => $events) {
			try {
				self::sets($events, 'UTC', $limits);
				$this->fail("expected {$code}");
			} catch (TInvalidDataValueException $e) {
				$this->assertSame($code, $e->getErrorCode());
			}
		}
	}

	/** @dataProvider badLimits */
	public function testBadLimits(string $name, int $value)
	{
		$this->expectException(TInvalidDataValueException::class);
		$this->expectExceptionMessage($name);
		$limits = new TRecurrenceLimits();
		$limits->{$name} = $value;
	}

	public static function badLimits(): array
	{
		return [['MaxSteps', 0], ['LastYear', 9999], ['MaxWindowDays', 5000000]];
	}

	public function testRows()
	{
		$sets = self::sets("BEGIN:VEVENT\nUID:a\nDTSTART:20260105T230000Z\nDURATION:PT2H\nSUMMARY:Late\\, <b>show</b>\nCOLOR:Navy\nURL:https://example.com/?a=1\nSTATUS:tentative\nRRULE:FREQ=DAILY;COUNT=1\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:b\nDTSTART;VALUE=DATE:20260106\nDTEND;VALUE=DATE:20260108\nCOLOR:red;x:y\nURL:javascript:alert(1)\nEND:VEVENT");
		$rows = TRecurrenceSet::query($sets, self::at('2026-01-01'), self::at('2026-02-01'))->toRows('Europe/Berlin');
		$berlin = new DateTimeZone('Europe/Berlin');
		$this->assertEquals([
			['id' => 'a/20260105T230000Z', 'uid' => 'a', 'calendar_id' => null, 'title' => 'Late, <b>show</b>', 'location' => null, 'start' => new DateTimeImmutable('2026-01-06 00:00', $berlin), 'end' => new DateTimeImmutable('2026-01-06 02:00', $berlin), 'all_day' => false, 'status' => 'TENTATIVE', 'color' => 'navy', 'url' => 'https://example.com/?a=1'],
			['id' => 'b', 'uid' => 'b', 'calendar_id' => null, 'title' => null, 'location' => null, 'start' => new DateTimeImmutable('2026-01-06 00:00', $berlin), 'end' => new DateTimeImmutable('2026-01-08 00:00', $berlin), 'all_day' => true, 'status' => null, 'color' => null, 'url' => null],
		], $rows);
	}

	public function testAnEventMadeInCode()
	{
		$event = new TCalendarEvent();
		$event->setDays('2026-01-05');
		$event->setRecurrenceRule('FREQ=YEARLY');
		$set = new TRecurrenceSet($event);
		$this->assertSame($event, $set->getEvent());
		$this->assertSame(['20260105/20260106', '20270105/20270106'], self::times($set->getNextOccurrences(0, 2)));
		$this->assertCount(1, iterator_to_array($set->getNextOccurrences(0)));
	}
}
