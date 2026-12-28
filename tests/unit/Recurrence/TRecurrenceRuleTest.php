<?php

use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceFrequency;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceRule;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;

class TRecurrenceRuleTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Every rule of the examples in RFC 5545 section 3.8.5.3, written in the order of this package.
	 * @dataProvider rfcExamples
	 */
	public function testRfcExamples(string $value, ?string $written = null)
	{
		$rule = TRecurrenceRule::fromString($value);
		$this->assertSame($written ?? $value, (string) $rule);
		$this->assertSame((string) $rule, (string) TRecurrenceRule::fromString((string) $rule));
	}

	public static function rfcExamples(): array
	{
		return [
			['FREQ=DAILY;COUNT=10'],
			['FREQ=DAILY;UNTIL=19971224T000000Z'],
			['FREQ=DAILY;INTERVAL=2'],
			['FREQ=DAILY;INTERVAL=10;COUNT=5', 'FREQ=DAILY;COUNT=5;INTERVAL=10'],
			['FREQ=YEARLY;UNTIL=20000131T140000Z;BYMONTH=1;BYDAY=SU,MO,TU,WE,TH,FR,SA', 'FREQ=YEARLY;UNTIL=20000131T140000Z;BYDAY=SU,MO,TU,WE,TH,FR,SA;BYMONTH=1'],
			['FREQ=DAILY;UNTIL=20000131T140000Z;BYMONTH=1'],
			['FREQ=WEEKLY;COUNT=10'],
			['FREQ=WEEKLY;INTERVAL=2;WKST=SU'],
			['FREQ=WEEKLY;UNTIL=19971007T000000Z;WKST=SU;BYDAY=TU,TH', 'FREQ=WEEKLY;UNTIL=19971007T000000Z;BYDAY=TU,TH;WKST=SU'],
			['FREQ=WEEKLY;INTERVAL=2;UNTIL=19971224T000000Z;WKST=SU;BYDAY=MO,WE,FR', 'FREQ=WEEKLY;UNTIL=19971224T000000Z;INTERVAL=2;BYDAY=MO,WE,FR;WKST=SU'],
			['FREQ=MONTHLY;COUNT=10;BYDAY=1FR'],
			['FREQ=MONTHLY;INTERVAL=2;COUNT=10;BYDAY=1SU,-1SU', 'FREQ=MONTHLY;COUNT=10;INTERVAL=2;BYDAY=1SU,-1SU'],
			['FREQ=MONTHLY;BYMONTHDAY=-3'],
			['FREQ=MONTHLY;COUNT=10;BYMONTHDAY=1,-1'],
			['FREQ=YEARLY;INTERVAL=3;COUNT=10;BYYEARDAY=1,100,200', 'FREQ=YEARLY;COUNT=10;INTERVAL=3;BYYEARDAY=1,100,200'],
			['FREQ=YEARLY;BYDAY=20MO'],
			['FREQ=YEARLY;BYWEEKNO=20;BYDAY=MO', 'FREQ=YEARLY;BYDAY=MO;BYWEEKNO=20'],
			['FREQ=YEARLY;BYMONTH=3;BYDAY=TH', 'FREQ=YEARLY;BYDAY=TH;BYMONTH=3'],
			['FREQ=MONTHLY;BYDAY=FR;BYMONTHDAY=13'],
			['FREQ=YEARLY;INTERVAL=4;BYMONTH=11;BYDAY=TU;BYMONTHDAY=2,3,4,5,6,7,8', 'FREQ=YEARLY;INTERVAL=4;BYDAY=TU;BYMONTHDAY=2,3,4,5,6,7,8;BYMONTH=11'],
			['FREQ=MONTHLY;COUNT=3;BYDAY=TU,WE,TH;BYSETPOS=3'],
			['FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-2'],
			['FREQ=HOURLY;INTERVAL=3;UNTIL=19970902T170000Z', 'FREQ=HOURLY;UNTIL=19970902T170000Z;INTERVAL=3'],
			['FREQ=DAILY;BYHOUR=9,10,11,12,13,14,15,16;BYMINUTE=0,20,40', 'FREQ=DAILY;BYMINUTE=0,20,40;BYHOUR=9,10,11,12,13,14,15,16'],
			['FREQ=MINUTELY;INTERVAL=20;BYHOUR=9,10,11,12,13,14,15,16'],
			['FREQ=WEEKLY;INTERVAL=2;COUNT=4;BYDAY=TU,SU;WKST=MO', 'FREQ=WEEKLY;COUNT=4;INTERVAL=2;BYDAY=TU,SU'],
			['FREQ=MONTHLY;BYMONTHDAY=15,30;COUNT=5', 'FREQ=MONTHLY;COUNT=5;BYMONTHDAY=15,30'],
		];
	}

	/** @dataProvider lenient */
	public function testSmallMistakesAreRead(string $value, string $written)
	{
		$this->assertSame($written, (string) TRecurrenceRule::fromString($value));
	}

	public static function lenient(): array
	{
		return [
			['freq=weekly;byday=mo', 'FREQ=WEEKLY;BYDAY=MO'],
			['INTERVAL=1;FREQ=DAILY;', 'FREQ=DAILY'],
			['FREQ=MONTHLY;BYDAY=+1MO,1MO,01MO', 'FREQ=MONTHLY;BYDAY=1MO'],
			['FREQ=DAILY;COUNT=0010', 'FREQ=DAILY;COUNT=10'],
			['FREQ=MONTHLY;BYMONTHDAY=+5,5', 'FREQ=MONTHLY;BYMONTHDAY=5'],
		];
	}

	/** @dataProvider refused */
	public function testRefused(string $value, string $code)
	{
		try {
			$rule = TRecurrenceRule::fromString($value);
		} catch (TException $e) {
			$this->assertSame($code, $e->getErrorCode());
			return;
		}
		$this->fail("{$value} was read as {$rule}");
	}

	public static function refused(): array
	{
		$invalid = 'calendar_rrule_part_invalid';
		$combination = 'calendar_rrule_combination';
		return array_map(fn ($case) => (array) $case + [1 => $invalid], [
			'', 'COUNT=1', 'FREQ=FORTNIGHTLY', 'FREQ=', 'FREQ=DAILY;COUNT', 'FREQ=DAILY;;COUNT=1',
			'FREQ=DAILY;COUNT=0', 'FREQ=DAILY;COUNT=-1', 'FREQ=DAILY;COUNT=100001', 'FREQ=DAILY;COUNT=1.5', 'FREQ=DAILY;COUNT=99999999999999999999',
			'FREQ=DAILY;INTERVAL=0', 'FREQ=DAILY;INTERVAL=100001',
			'FREQ=DAILY;BYHOUR=24', 'FREQ=DAILY;BYHOUR=-1', 'FREQ=DAILY;BYMINUTE=60', 'FREQ=DAILY;BYSECOND=61', 'FREQ=DAILY;BYHOUR=1,,2',
			'FREQ=MONTHLY;BYMONTHDAY=0', 'FREQ=MONTHLY;BYMONTHDAY=32', 'FREQ=MONTHLY;BYMONTHDAY=-32', 'FREQ=YEARLY;BYMONTH=13', 'FREQ=YEARLY;BYMONTH=-1', 'FREQ=YEARLY;BYWEEKNO=54', 'FREQ=YEARLY;BYYEARDAY=367',
			'FREQ=MONTHLY;BYDAY=0MO', 'FREQ=MONTHLY;BYDAY=54MO', 'FREQ=MONTHLY;BYDAY=XX', 'FREQ=DAILY;WKST=1MO',
			['FREQ=DAILY;FREQ=WEEKLY', 'calendar_rrule_part_repeated'],
			['FREQ=DAILY;UNTIL=tomorrow', 'calendar_datetime_invalid'],
			['RSCALE=CHINESE;FREQ=YEARLY', 'calendar_rrule_part_unknown'],
			['FREQ=DAILY;COUNT=2;UNTIL=20270101', $combination],
			['FREQ=WEEKLY;BYDAY=1MO', $combination],
			['FREQ=DAILY;BYDAY=-1MO', $combination],
			['FREQ=YEARLY;BYWEEKNO=1;BYDAY=1MO', $combination],
			['FREQ=WEEKLY;BYMONTHDAY=1', $combination],
			['FREQ=MONTHLY;BYYEARDAY=1', $combination],
			['FREQ=MONTHLY;BYWEEKNO=1', $combination],
			['FREQ=MONTHLY;BYSETPOS=1', 'calendar_rrule_setpos_alone'],
		]);
	}

	public function testBuildingARule()
	{
		$rule = TRecurrenceRule::create(TRecurrenceFrequency::Monthly)->withByDay('mo', '-1fr')->withList('BYSETPOS', 1)->withInterval(2)->withWeekStart('su')->withCount(5);
		$this->assertSame('FREQ=MONTHLY;COUNT=5;INTERVAL=2;BYDAY=MO,-1FR;BYSETPOS=1;WKST=SU', (string) $rule);
		$this->assertSame([TRecurrenceFrequency::Monthly, 2, 5, null, ['MO', '-1FR'], [1], [], 'SU', true], [
			$rule->getFrequency(), $rule->getInterval(), $rule->getCount(), $rule->getUntil(), $rule->getByDay(), $rule->getList('bysetpos'), $rule->getList('BYMONTH'), $rule->getWeekStart(), $rule->getIsBounded(),
		]);
		$other = $rule->withUntil('2027-12-31')->withList('BYSETPOS')->withByDay();
		$this->assertSame('FREQ=MONTHLY;UNTIL=20271231;INTERVAL=2;WKST=SU', (string) $other);
		$this->assertSame(5, $rule->getCount());
		$this->assertFalse($other->withUntil(null)->getIsBounded());
		$this->assertSame($rule, TRecurrenceRule::ensure($rule));
	}

	public function testBuildingARuleTheRfcForbids()
	{
		$this->expectException(TInvalidDataValueException::class);
		TRecurrenceRule::create(TRecurrenceFrequency::Weekly)->withByDay('1MO');
	}

	public function testAnUnknownList()
	{
		$this->expectException(TInvalidDataValueException::class);
		TRecurrenceRule::create(TRecurrenceFrequency::Weekly)->withList('BYDAY', 1);
	}

	/** @dataProvider untils */
	public function testUntilTakesTheFormTheStartNeeds(string $until, string $start, ?string $zone, string $expected)
	{
		$rule = TRecurrenceRule::fromString('FREQ=DAILY;UNTIL=' . $until)->withUntilFor(TICalDateTime::fromString($start, $zone));
		$this->assertSame('FREQ=DAILY;UNTIL=' . $expected, (string) $rule);
	}

	public static function untils(): array
	{
		return [
			'the whole last day, in summer time' => ['20270701', '20270111T090000', 'Europe/Berlin', '20270701T215959Z'],
			'the whole last day, west' => ['20270701', '20270111T090000', 'America/New_York', '20270702T035959Z'],
			'local time' => ['20270701T090000', '20270111T090000', 'Europe/Berlin', '20270701T070000Z'],
			'already right' => ['20270701T070000Z', '20270111T090000', 'Europe/Berlin', '20270701T070000Z'],
			'all day' => ['20270701T070000Z', '20270111', null, '20270701'],
			'floating' => ['20270701', '20270111T090000', null, '20270701T235959'],
			'utc' => ['20270701', '20270111T090000Z', null, '20270701T235959Z'],
		];
	}
}
