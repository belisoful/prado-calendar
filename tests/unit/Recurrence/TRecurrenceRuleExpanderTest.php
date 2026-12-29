<?php

use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceRule;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceRuleExpander;
use Prado\Exceptions\TInvalidDataValueException;

class TRecurrenceRuleExpanderTest extends PHPUnit\Framework\TestCase
{
	private static function local(string $time): int
	{
		return (new DateTimeImmutable($time . 'Z'))->getTimestamp();
	}

	/** @return string[] */
	private static function take(TRecurrenceRuleExpander $expander, int $count, ?int $from = null): array
	{
		$times = [];
		foreach ($expander->expand($from) as $time) {
			$times[] = gmdate('Y-m-d H:i:s', $time);
			if (count($times) >= $count) {
				break;
			}
		}
		return $times;
	}

	/**
	 * Compares random rules with php-rrule. Left out are weeks, where php-rrule is wrong around
	 * New Year (they are compared with PHP below), and rules that make nothing for years.
	 */
	public function testAgreesWithPhpRrule()
	{
		mt_srand(5545);
		$pick = fn (array $values) => $values[mt_rand(0, count($values) - 1)];
		$parts = [
			'INTERVAL' => ['2', '3', '5'], 'BYMONTH' => ['1', '2,12', '1,6', '3,7,11'],
			'BYMONTHDAY' => ['1', '-1', '31', '13,14', '-31', '29,30,-2'], 'BYDAY' => ['MO', '1MO', '-1FR', 'MO,WE', '-2TU,3TH', 'SA,SU,1MO', '20MO'],
			'BYYEARDAY' => ['1', '-366', '366', '100,-100', '60'], 'BYHOUR' => ['0', '23', '9,17'], 'BYMINUTE' => ['0', '30,45'], 'BYSECOND' => ['0', '59'],
			'BYSETPOS' => ['1', '-1', '2,-2', '-3'], 'WKST' => ['SU', 'WE'],
		];
		$starts = ['2023-01-31 09:15:20', '2024-02-29 00:00:00', '2023-11-05 23:59:59', '1969-12-29 06:00:00', '2026-12-31 08:30:00'];
		$compared = 0;
		for ($i = 0; $i < 6000; $i++) {
			$value = 'FREQ=' . $pick(['YEARLY', 'YEARLY', 'MONTHLY', 'MONTHLY', 'WEEKLY', 'DAILY', 'HOURLY', 'MINUTELY']);
			foreach ((array) array_rand($parts, mt_rand(1, 4)) as $name) {
				$value .= ";{$name}=" . $pick($parts[$name]);
			}
			$start = $pick($starts);
			try {
				$rule = TRecurrenceRule::fromString($value);
			} catch (TInvalidDataValueException) {
				continue;
			}
			$times = self::take(new TRecurrenceRuleExpander($rule, self::local($start), false, 1500), 12);
			if (count($times) < 12) {
				continue;
			}
			$expected = [];
			foreach (new RRule\RRule($value, $start) as $time) {
				$expected[] = $time->format('Y-m-d H:i:s');
				if (count($expected) >= 12) {
					break;
				}
			}
			$this->assertSame($expected, $times, "{$value} from {$start}");
			$from = self::local($times[6]) - mt_rand(0, 1);
			$this->assertSame(array_slice($times, 6), self::take(new TRecurrenceRuleExpander($rule, self::local($start)), 6, $from), "{$value} from {$start}, begun later");
			$compared++;
		}
		$this->assertGreaterThan(1000, $compared);
	}

	/** @dataProvider weeks */
	public function testWeekNumbersAreThoseOfPhp(int $week)
	{
		$expected = [];
		for ($time = gmmktime(0, 0, 0, 1, 1, 2000); $time < gmmktime(0, 0, 0, 1, 1, 2030); $time += 86400) {
			$number = (int) gmdate('W', $time);
			$weeks = (int) gmdate('W', gmmktime(0, 0, 0, 12, 28, (int) gmdate('o', $time)));
			if ($number === $week || $number - $weeks - 1 === $week) {
				$expected[] = $time;
			}
		}
		$rule = TRecurrenceRule::fromString("FREQ=YEARLY;BYWEEKNO={$week};BYDAY=MO,TU,WE,TH,FR,SA,SU");
		$this->assertSame($expected, iterator_to_array((new TRecurrenceRuleExpander($rule, gmmktime(0, 0, 0, 1, 1, 2000), true, 200000, 2029))->expand(), false));
	}

	public static function weeks(): array
	{
		return [[1], [2], [52], [53], [-1], [-2], [-53]];
	}

	/** @dataProvider cases */
	public function testCases(string $rule, string $start, array $expected)
	{
		$this->assertSame($expected, self::take(new TRecurrenceRuleExpander(TRecurrenceRule::fromString($rule), self::local($start)), count($expected)));
	}

	public static function cases(): array
	{
		return [
			'a week without a day takes that of the start' => ['FREQ=YEARLY;BYWEEKNO=20', '2026-05-13 09:00', ['2026-05-13 09:00:00', '2027-05-19 09:00:00']],
			'a leap day' => ['FREQ=YEARLY', '2024-02-29 09:00', ['2024-02-29 09:00:00', '2028-02-29 09:00:00']],
			'no leap day in 2100' => ['FREQ=YEARLY', '2096-02-29 09:00', ['2096-02-29 09:00:00', '2104-02-29 09:00:00']],
			'the 366th day' => ['FREQ=YEARLY;BYYEARDAY=366', '2023-01-01 09:00', ['2024-12-31 09:00:00', '2028-12-31 09:00:00']],
			'one position in the year' => ['FREQ=YEARLY;BYMONTH=1,6;BYDAY=MO;BYSETPOS=1', '2026-01-01 09:00', ['2026-01-05 09:00:00', '2027-01-04 09:00:00']],
			'hours of a weekly rule' => ['FREQ=WEEKLY;BYHOUR=9,10', '2026-01-05 09:00', ['2026-01-05 09:00:00', '2026-01-05 10:00:00', '2026-01-12 09:00:00']],
			'positions among times of day' => ['FREQ=DAILY;BYHOUR=9,17;BYMINUTE=0,30;BYSETPOS=-1,2', '2026-01-05 09:00', ['2026-01-05 09:30:00', '2026-01-05 17:30:00', '2026-01-06 09:30:00']],
			'a leap second' => ['FREQ=MINUTELY;BYSECOND=59,60', '2026-01-05 09:00', ['2026-01-05 09:00:59', '2026-01-05 09:01:59']],
			'one second a day' => ['FREQ=SECONDLY;BYHOUR=3;BYMINUTE=4;BYSECOND=5', '2026-01-05 09:00', ['2026-01-06 03:04:05', '2026-01-07 03:04:05']],
			'a long interval' => ['FREQ=SECONDLY;INTERVAL=100000', '2026-01-05 09:00', ['2026-01-05 09:00:00', '2026-01-06 12:46:40']],
		];
	}

	public function testAWholeDayHasNoTimes()
	{
		$expander = new TRecurrenceRuleExpander(TRecurrenceRule::fromString('FREQ=DAILY;BYHOUR=9,10;BYMINUTE=30'), self::local('2026-01-05'), true);
		$this->assertSame(['2026-01-05 00:00:00', '2026-01-06 00:00:00'], self::take($expander, 2));
	}

	public function testEndsWithTheLastYear()
	{
		$expander = new TRecurrenceRuleExpander(TRecurrenceRule::fromString('FREQ=YEARLY'), self::local('2026-01-05'), true, 200000, 2028);
		$this->assertCount(3, iterator_to_array($expander->expand(), false));
		$this->assertFalse($expander->getIsTruncated());
	}

	public function testNothingIsLookedForAfterTheEnd()
	{
		$expander = new TRecurrenceRuleExpander(TRecurrenceRule::fromString('FREQ=MONTHLY;BYMONTH=2;BYMONTHDAY=30'), self::local('2026-01-05'));
		$this->assertSame([], iterator_to_array($expander->expand(null, self::local('2027-01-01')), false));
		$this->assertLessThan(20, $expander->getSteps());
	}

	/** @dataProvider endless */
	public function testWorkIsLimited(string $rule)
	{
		$expander = new TRecurrenceRuleExpander(TRecurrenceRule::fromString($rule), self::local('2026-01-05 09:00'), false, 1000);
		$this->assertSame([], self::take($expander, 1));
		$this->assertTrue($expander->getIsTruncated());
		$this->assertLessThan(2000, $expander->getSteps());
	}

	public static function endless(): array
	{
		return [['FREQ=DAILY;BYMONTHDAY=30;BYMONTH=2'], ['FREQ=SECONDLY;INTERVAL=2;BYSECOND=59'], ['FREQ=HOURLY;INTERVAL=24;BYHOUR=3']];
	}
}
