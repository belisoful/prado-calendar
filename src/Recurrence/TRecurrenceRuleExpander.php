<?php

/**
 * TRecurrenceRuleExpander class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

/**
 * TRecurrenceRuleExpander class.
 *
 * Turns a recurrence rule into local times, in order and without a time zone. A local time is
 * the number of seconds the clock on the wall is past 1970-01-01 00:00.
 *
 * It applies every part of the rule except COUNT and UNTIL. Both are about instants: two local
 * times can be the same instant when clocks change, and UNTIL is written in UTC. Their place
 * is {@see TRecurrenceSet}, which is also what an application should use.
 *
 * The work is limited. After {@see getSteps so many} days or intervals were looked at, the
 * expansion stops and {@see getIsTruncated} is true.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TRecurrenceRuleExpander
{
	private const DAY = 86400;

	/** The seconds in the unit of each frequency below a day. */
	private const UNITS = ['HOURLY' => 3600, 'MINUTELY' => 60, 'SECONDLY' => 1];

	private int $_startDay;

	/** @var array{0: int, 1: int, 2: int} the year, month and day of the start. */
	private array $_startDate;

	/** @var int the first local time not to look at. */
	private int $_end = PHP_INT_MAX;

	/** @var int the first local time past the last year. */
	private readonly int $_lastEnd;

	private int $_steps = 0;

	private bool $_truncated = false;

	/** @var array<int, true> */
	private array $_months;

	/** @var int[] */
	private array $_monthDays;

	/** @var array<int, true> */
	private array $_yearDays;

	/** @var array<int, true> */
	private array $_weeks;

	/** @var array<int, array<int, true>> the ordinals of each weekday, Monday being 0; ordinal 0 is every one. */
	private array $_weekdays = [];

	private int $_weekStart;

	/** @var int[] */
	private array $_positions;

	/** @var array<string, int[]> BYHOUR, BYMINUTE and BYSECOND in order, as the rule has them. */
	private array $_clock = [];

	/** @var non-empty-list<int> the hours of each day or period. */
	private array $_hours;

	/** @var non-empty-list<int> */
	private array $_minutes;

	/** @var non-empty-list<int> */
	private array $_seconds;

	/** @var int how many times of day there are. */
	private int $_timeCount;

	/**
	 * @param TRecurrenceRule $rule the rule.
	 * @param int $start the local time of the DTSTART.
	 * @param bool $allDay whether the DTSTART is a whole day; BYHOUR, BYMINUTE and BYSECOND then have no effect.
	 * @param int $maxSteps the days and intervals to look at.
	 * @param int $lastYear the last year to look at.
	 */
	public function __construct(
		private readonly TRecurrenceRule $rule,
		private readonly int $start,
		bool $allDay = false,
		private readonly int $maxSteps = 200000,
		int $lastYear = 2200
	) {
		$this->_startDay = self::floorDiv($start, self::DAY);
		$this->_startDate = self::toDate($this->_startDay);
		$this->_lastEnd = self::toDay($lastYear + 1, 1, 1) * self::DAY;
		$this->_weekStart = (int) array_search($rule->getWeekStart(), TRecurrenceRule::WEEKDAYS, true);
		$this->_positions = $rule->getList('BYSETPOS');
		$this->readDays();
		$this->readTimes($allDay);
	}

	/**
	 * @return int the days and intervals looked at so far.
	 */
	public function getSteps(): int
	{
		return $this->_steps;
	}

	/**
	 * @return bool whether the expansion stopped because of its limit of steps.
	 */
	public function getIsTruncated(): bool
	{
		return $this->_truncated;
	}

	/**
	 * Lists the local times the rule makes, each once and in order. Times before the start are
	 * left out. The start itself is listed only when the rule makes it.
	 *
	 * The cost does not depend on how long ago the rule began: the expansion begins at the
	 * interval that holds `$from`.
	 * @param ?int $from the first local time of interest, or null for the start.
	 * @param ?int $to a local time after which none is of interest, or null for the last year. A few later ones can still be listed.
	 * @return \Generator<int, int> the local times. The keys have no meaning.
	 */
	public function expand(?int $from = null, ?int $to = null): \Generator
	{
		$this->_end = min($this->_lastEnd, $to ?? PHP_INT_MAX);
		$from = max($from ?? $this->start, $this->start);
		return match ($this->rule->getFrequency()) {
			TRecurrenceFrequency::Yearly => $this->expandYears($from),
			TRecurrenceFrequency::Monthly => $this->expandMonths($from),
			TRecurrenceFrequency::Weekly => $this->expandWeeks($from),
			TRecurrenceFrequency::Daily => $this->expandDays($from),
			default => $this->expandTimes($from, self::UNITS[$this->rule->getFrequency()->value]),
		};
	}

	/**
	 * Reads the parts that choose days. What the rule leaves open comes from the start, as RFC
	 * 5545 section 3.3.10 says.
	 */
	private function readDays(): void
	{
		$frequency = $this->rule->getFrequency();
		$months = $this->rule->getList('BYMONTH');
		$monthDays = $this->rule->getList('BYMONTHDAY');
		$yearDays = $this->rule->getList('BYYEARDAY');
		$weeks = $this->rule->getList('BYWEEKNO');
		foreach ($this->rule->getByDay() as $day) {
			$this->_weekdays[(int) array_search(substr($day, -2), TRecurrenceRule::WEEKDAYS, true)][(int) $day] = true;
		}
		if ($monthDays === [] && $yearDays === [] && $this->_weekdays === []) {
			if ($frequency === TRecurrenceFrequency::Weekly || $weeks !== []) {
				$this->_weekdays[self::getWeekday($this->_startDay)][0] = true;
			} elseif ($frequency === TRecurrenceFrequency::Monthly || $frequency === TRecurrenceFrequency::Yearly) {
				$monthDays = [$this->_startDate[2]];
				if ($frequency === TRecurrenceFrequency::Yearly && $months === []) {
					$months = [$this->_startDate[1]];
				}
			}
		}
		sort($months);
		$this->_months = array_fill_keys($months, true);
		$this->_monthDays = $monthDays;
		$this->_yearDays = array_fill_keys($yearDays, true);
		$this->_weeks = array_fill_keys($weeks, true);
	}

	/**
	 * Reads the parts that choose times of day.
	 * @param bool $allDay whether the start is a whole day.
	 */
	private function readTimes(bool $allDay): void
	{
		foreach (['BYHOUR', 'BYMINUTE', 'BYSECOND'] as $name) {
			// A clock without leap seconds reads second 60 as 59.
			$values = $allDay ? [] : array_unique(array_map(fn (int $value) => $name === 'BYSECOND' ? min($value, 59) : $value, $this->rule->getList($name)));
			sort($values);
			$this->_clock[$name] = $values;
		}
		$time = $this->start - $this->_startDay * self::DAY;
		$unit = self::UNITS[$this->rule->getFrequency()->value] ?? self::DAY;
		// Within an hourly rule the hour is the interval, so only minutes and seconds are open.
		$this->_hours = $unit < self::DAY ? [0] : ($this->_clock['BYHOUR'] ?: [intdiv($time, 3600)]);
		$this->_minutes = $unit < 3600 ? [0] : ($this->_clock['BYMINUTE'] ?: [intdiv($time, 60) % 60]);
		$this->_seconds = $unit < 60 ? [0] : ($this->_clock['BYSECOND'] ?: [$time % 60]);
		$this->_timeCount = count($this->_hours) * count($this->_minutes) * count($this->_seconds);
	}

	/**
	 * @param int $from the first local time of interest.
	 * @return \Generator<int, int> the local times of a yearly rule.
	 */
	private function expandYears(int $from): \Generator
	{
		$interval = $this->rule->getInterval();
		$year = $this->_startDate[0];
		$year += intdiv(self::toDate(self::floorDiv($from, self::DAY))[0] - $year, $interval) * $interval;
		$months = $this->_months ?: array_fill_keys(range(1, 12), true);
		for (; ($first = self::toDay($year, 1, 1)) * self::DAY < $this->_end; $year += $interval) {
			$days = [];
			$length = self::toDay($year + 1, 1, 1) - $first;
			foreach ($months as $month => $_) {
				$this->addMonthDays($days, $year, $month, $first, $length);
			}
			if (!$this->work(1)) {
				return;
			}
			yield from $this->expandPeriod($days, $from);
		}
	}

	/**
	 * @param int $from the first local time of interest.
	 * @return \Generator<int, int> the local times of a monthly rule.
	 */
	private function expandMonths(int $from): \Generator
	{
		$interval = $this->rule->getInterval();
		$index = $this->_startDate[0] * 12 + $this->_startDate[1] - 1;
		[$year, $month] = self::toDate(self::floorDiv($from, self::DAY));
		$index += intdiv($year * 12 + $month - 1 - $index, $interval) * $interval;
		for (; self::toDay(intdiv($index, 12), $index % 12 + 1, 1) * self::DAY < $this->_end; $index += $interval) {
			$days = [];
			$month = $index % 12 + 1;
			if ($this->_months === [] || isset($this->_months[$month])) {
				$this->addMonthDays($days, intdiv($index, 12), $month);
			}
			if (!$this->work(1)) {
				return;
			}
			yield from $this->expandPeriod($days, $from);
		}
	}

	/**
	 * @param int $from the first local time of interest.
	 * @return \Generator<int, int> the local times of a weekly rule.
	 */
	private function expandWeeks(int $from): \Generator
	{
		$step = $this->rule->getInterval() * 7;
		$week = $this->_startDay - self::mod(self::getWeekday($this->_startDay) - $this->_weekStart, 7);
		$week += intdiv(self::floorDiv($from, self::DAY) - $week, $step) * $step;
		for (; $week * self::DAY < $this->_end; $week += $step) {
			$days = [];
			for ($day = $week; $day < $week + 7; $day++) {
				if (isset($this->_weekdays[self::getWeekday($day)]) && ($this->_months === [] || isset($this->_months[self::toDate($day)[1]]))) {
					$days[] = $day * self::DAY;
				}
			}
			if (!$this->work(1)) {
				return;
			}
			yield from $this->expandPeriod($days, $from);
		}
	}

	/**
	 * @param int $from the first local time of interest.
	 * @return \Generator<int, int> the local times of a daily rule.
	 */
	private function expandDays(int $from): \Generator
	{
		$interval = $this->rule->getInterval();
		$day = $this->_startDay + intdiv(self::floorDiv($from, self::DAY) - $this->_startDay, $interval) * $interval;
		for (; $day * self::DAY < $this->_end; $day += $interval) {
			if (!$this->work(1)) {
				return;
			}
			if ($this->matchesDay($day)) {
				yield from $this->expandPeriod([$day * self::DAY], $from);
			}
		}
	}

	/**
	 * Expands a rule that repeats within the day. Hours, minutes and days the rule leaves out
	 * are passed over in one step each.
	 * @param int $from the first local time of interest.
	 * @param int $unit the seconds in an hour, a minute or a second.
	 * @return \Generator<int, int> the local times.
	 */
	private function expandTimes(int $from, int $unit): \Generator
	{
		$base = $this->start - self::mod($this->start, $unit);
		$step = $this->rule->getInterval() * $unit;
		$time = $base + intdiv($from - $base, $step) * $step;
		$checkedDay = null;
		$matches = false;
		while ($time < $this->_end) {
			if (!$this->work(1)) {
				return;
			}
			$day = self::floorDiv($time, self::DAY);
			if ($day !== $checkedDay) {
				$checkedDay = $day;
				$matches = $this->matchesDay($day);
			}
			$next = $matches ? $this->findClock($time, $unit) : ($day + 1) * self::DAY;
			if ($next === $time) {
				yield from $this->expandPeriod([$time], $from);
				$time += $step;
			} else {
				$time = $base + intdiv($next - $base + $step - 1, $step) * $step;
			}
		}
	}

	/**
	 * Finds the first hour, minute or second from a local time on that BYHOUR, BYMINUTE and
	 * BYSECOND allow.
	 * @param int $time a local time.
	 * @param int $unit the seconds in the unit of the rule.
	 * @return int the time itself when it is allowed; otherwise a later one, before which none is.
	 */
	private function findClock(int $time, int $unit): int
	{
		foreach (['BYHOUR' => 3600, 'BYMINUTE' => 60, 'BYSECOND' => 1] as $name => $size) {
			if ($size < $unit) {
				break;
			}
			if ($this->_clock[$name] === []) {
				continue;
			}
			$range = $size === 3600 ? 24 : 60;
			$value = self::mod(self::floorDiv($time, $size), $range);
			$begin = $time - self::mod($time, $size);
			$found = $range;
			foreach ($this->_clock[$name] as $allowed) {
				if ($allowed >= $value) {
					$found = $allowed;
					break;
				}
			}
			if ($found !== $value) {
				return $begin + ($found - $value) * $size;
			}
		}
		return $time;
	}

	/**
	 * Lists the times of one interval, and applies BYSETPOS to them.
	 * @param int[] $bases the local midnights of its days, in order; or the interval itself, when it is shorter than a day.
	 * @param int $from the first local time of interest.
	 * @return \Generator<int, int> the local times.
	 */
	private function expandPeriod(array $bases, int $from): \Generator
	{
		if ($this->_positions === []) {
			foreach ($bases as $base) {
				for ($index = $this->findTime($from - $base); $index < $this->_timeCount; $index++) {
					yield $base + $this->getTime($index);
				}
			}
			return;
		}
		$total = count($bases) * $this->_timeCount;
		$indexes = [];
		foreach ($this->_positions as $position) {
			$index = $position > 0 ? $position - 1 : $total + $position;
			if ($index >= 0 && $index < $total) {
				$indexes[$index] = $index;
			}
		}
		sort($indexes);
		foreach ($indexes as $index) {
			$time = $bases[intdiv($index, $this->_timeCount)] + $this->getTime($index % $this->_timeCount);
			if ($time >= $from) {
				yield $time;
			}
		}
	}

	/**
	 * Works out one time of day, so that up to 86,400 of them need no list.
	 * @param int $index the position among the times of day.
	 * @return int the seconds from the start of the interval.
	 */
	private function getTime(int $index): int
	{
		$seconds = count($this->_seconds);
		$minutes = count($this->_minutes);
		return $this->_hours[intdiv($index, $seconds * $minutes)] * 3600
			+ $this->_minutes[intdiv($index, $seconds) % $minutes] * 60
			+ $this->_seconds[$index % $seconds];
	}

	/**
	 * @param int $time seconds from the start of an interval.
	 * @return int the position of the first time of day that is not before it.
	 */
	private function findTime(int $time): int
	{
		$low = 0;
		$high = $this->_timeCount;
		while ($time > 0 && $low < $high) {
			$middle = intdiv($low + $high, 2);
			if ($this->getTime($middle) < $time) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		return $low;
	}

	/**
	 * Adds the days of a month that a monthly or yearly rule chooses.
	 * @param int[] $days the local midnights, added to in order.
	 * @param int $year the year.
	 * @param int $month the month.
	 * @param ?int $yearStart the day number of 1 January for a yearly rule, or null for a monthly one.
	 * @param int $yearLength the days in the year.
	 */
	private function addMonthDays(array &$days, int $year, int $month, ?int $yearStart = null, int $yearLength = 0): void
	{
		$first = self::toDay($year, $month, 1);
		$length = ($month === 12 ? self::toDay($year + 1, 1, 1) : self::toDay($year, $month + 1, 1)) - $first;
		$monthDays = $this->_monthDays === [] ? range(1, $length) : $this->resolveMonthDays($length);
		$this->_steps += count($monthDays);
		// The ordinal of a yearly BYDAY counts within the year, unless BYMONTH is there too.
		$inYear = $yearStart !== null && $this->_months === [];
		foreach ($monthDays as $monthDay) {
			$day = $first + $monthDay - 1;
			if ($this->_weekdays !== []) {
				$ordinals = $this->_weekdays[self::getWeekday($day)] ?? null;
				if ($ordinals === null) {
					continue;
				}
				if (!isset($ordinals[0])) {
					$index = $inYear ? $day - $yearStart : $monthDay - 1;
					$last = ($inYear ? $yearLength : $length) - 1;
					if (!isset($ordinals[intdiv($index, 7) + 1]) && !isset($ordinals[-intdiv($last - $index, 7) - 1])) {
						continue;
					}
				}
			}
			if (($this->_yearDays === [] || $this->matchesYearDay($day, $year)) && ($this->_weeks === [] || $this->matchesWeek($day))) {
				$days[] = $day * self::DAY;
			}
		}
	}

	/**
	 * @param int $length the days in a month.
	 * @return int[] the days BYMONTHDAY means in that month, in order.
	 */
	private function resolveMonthDays(int $length): array
	{
		$days = [];
		foreach ($this->_monthDays as $day) {
			$day = $day < 0 ? $length + 1 + $day : $day;
			if ($day >= 1 && $day <= $length) {
				$days[$day] = $day;
			}
		}
		sort($days);
		return $days;
	}

	/**
	 * Tests a day against the parts that limit a daily rule or one that repeats within the day.
	 * @param int $day the day number.
	 * @return bool whether the rule allows the day.
	 */
	private function matchesDay(int $day): bool
	{
		if ($this->_weekdays !== [] && !isset($this->_weekdays[self::getWeekday($day)])) {
			return false;
		}
		if ($this->_months === [] && $this->_monthDays === [] && $this->_yearDays === []) {
			return true;
		}
		[$year, $month, $monthDay] = self::toDate($day);
		if ($this->_months !== [] && !isset($this->_months[$month])) {
			return false;
		}
		if ($this->_monthDays !== []) {
			$length = ($month === 12 ? self::toDay($year + 1, 1, 1) : self::toDay($year, $month + 1, 1)) - self::toDay($year, $month, 1);
			if (!in_array($monthDay, $this->_monthDays, true) && !in_array($monthDay - $length - 1, $this->_monthDays, true)) {
				return false;
			}
		}
		return $this->_yearDays === [] || $this->matchesYearDay($day, $year);
	}

	/**
	 * @param int $day the day number.
	 * @param int $year its year.
	 * @return bool whether BYYEARDAY has the day.
	 */
	private function matchesYearDay(int $day, int $year): bool
	{
		return isset($this->_yearDays[$day - self::toDay($year, 1, 1) + 1]) || isset($this->_yearDays[$day - self::toDay($year + 1, 1, 1)]);
	}

	/**
	 * Tests a day against BYWEEKNO. A week belongs to the year that has at least four of its
	 * days, so 30 December can be in week 1.
	 * @param int $day the day number.
	 * @return bool whether BYWEEKNO has the week of the day.
	 */
	private function matchesWeek(int $day): bool
	{
		$fourth = $day - self::mod(self::getWeekday($day) - $this->_weekStart, 7) + 3;
		$year = self::toDate($fourth)[0];
		$week = intdiv($fourth - self::toDay($year, 1, 1), 7) + 1;
		// The fourth days of the weeks left in the year count how many follow.
		$after = intdiv(self::toDay($year + 1, 1, 1) - 1 - $fourth, 7);
		return isset($this->_weeks[$week]) || isset($this->_weeks[-$after - 1]);
	}

	/**
	 * Counts work done.
	 * @param int $steps the days or intervals looked at.
	 * @return bool whether to go on.
	 */
	private function work(int $steps): bool
	{
		$this->_steps += $steps;
		if ($this->_steps > $this->maxSteps) {
			$this->_truncated = true;
		}
		return !$this->_truncated;
	}

	/**
	 * @param int $day a day number.
	 * @return int its day of the week, Monday being 0.
	 */
	private static function getWeekday(int $day): int
	{
		return self::mod($day + 3, 7);
	}

	/**
	 * Finds the day number of a date. Years are counted from March, so that the leap day is the
	 * last of its year, in cycles of 400 years or 146,097 days.
	 * @param int $year the year, not negative.
	 * @param int $month the month.
	 * @param int $day the day of the month.
	 * @return int the days from 1970-01-01 in the Gregorian calendar.
	 */
	private static function toDay(int $year, int $month, int $day): int
	{
		if ($month <= 2) {
			$year--;
			$month += 12;
		}
		// 400 years are added so that nothing is negative.
		$year += 400;
		return 365 * $year + intdiv($year, 4) - intdiv($year, 100) + intdiv($year, 400) + intdiv(153 * ($month - 3) + 2, 5) + $day - 1 - 719468 - 146097;
	}

	/**
	 * Finds the date of a day number; the reverse of {@see toDay}.
	 * @param int $day the days from 1970-01-01.
	 * @return array{0: int, 1: int, 2: int} the year, month and day.
	 */
	private static function toDate(int $day): array
	{
		$day += 719468 + 146097;
		$cycle = intdiv($day, 146097);
		$day -= $cycle * 146097;
		$year = intdiv($day - intdiv($day, 1460) + intdiv($day, 36524) - intdiv($day, 146096), 365);
		$day -= 365 * $year + intdiv($year, 4) - intdiv($year, 100);
		$month = intdiv(5 * $day + 2, 153);
		$date = $day - intdiv(153 * $month + 2, 5) + 1;
		$month += $month < 10 ? 3 : -9;
		return [($cycle - 1) * 400 + $year + ($month <= 2 ? 1 : 0), $month, $date];
	}

	/**
	 * @param int $value the dividend.
	 * @param int $divisor the divisor, positive.
	 * @return int the quotient, rounded down also below zero.
	 */
	private static function floorDiv(int $value, int $divisor): int
	{
		return intdiv($value - self::mod($value, $divisor), $divisor);
	}

	/**
	 * @param int $value the dividend.
	 * @param int $divisor the divisor, positive.
	 * @return int the remainder, never negative.
	 */
	private static function mod(int $value, int $divisor): int
	{
		return ($value % $divisor + $divisor) % $divisor;
	}
}
