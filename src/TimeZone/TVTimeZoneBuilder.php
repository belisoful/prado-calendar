<?php

/**
 * TVTimeZoneBuilder class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\TimeZone;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceRule;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TVTimeZoneBuilder class.
 *
 * Writes a VTIMEZONE for a zone of the time zone database. A calendar must carry one for
 * every TZID it uses.
 *
 * Changes that follow a yearly pattern become a rule, which must hold for each of the next
 * {@see PATTERN_YEARS} years. Changes that follow none, such as those of Egypt, which
 * fall in October or in November, are listed one by one until {@see HORIZON_YEARS} years from now.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TVTimeZoneBuilder
{
	/** The years a pattern must hold for. In 28 years every date falls on every weekday. */
	public const PATTERN_YEARS = 28;

	/** The years ahead of now for which irregular changes are listed. */
	public const HORIZON_YEARS = 10;

	private const FIRST_YEAR = 1900;

	private const LAST_YEAR = 2200;

	/** @var int the year that counts as now. */
	private int $_year;

	/**
	 * @param ?int $now the instant that counts as now, or null for the clock.
	 */
	public function __construct(?int $now = null)
	{
		$this->_year = (int) gmdate('Y', $now ?? time());
	}

	/**
	 * Adds the VTIMEZONE of every TZID a calendar uses and does not define, before its other
	 * components.
	 * @param TICalComponent $calendar the VCALENDAR to change.
	 * @return string[] the TZIDs that are unknown, for which nothing was added.
	 */
	public function addTo(TICalComponent $calendar): array
	{
		$used = [];
		foreach ($calendar->getComponents() as $component) {
			if ($component->getName() !== 'VTIMEZONE') {
				$this->collect($component, $used);
			}
		}
		foreach ($calendar->getComponents('VTIMEZONE') as $zone) {
			unset($used[$zone->getText('TZID') ?? '']);
		}
		$zones = $unknown = [];
		foreach ($used as $id => [$first, $last]) {
			$id = (string) $id;
			$name = TCalendarTimeZoneResolver::findName($id) ?? TCalendarTimeZoneResolver::findWindowsName($id);
			if ($name === null) {
				$unknown[] = $id;
			} else {
				$zones[] = $this->build($name, $first, $last, $id);
			}
		}
		if ($zones !== []) {
			$calendar->setComponents(array_merge($zones, $calendar->getComponents()));
		}
		return $unknown;
	}

	/**
	 * @param string $zone the name of the zone.
	 * @param int $firstYear the year of the first time to cover.
	 * @param ?int $lastYear the year of the last time to cover, or null for the first.
	 * @param ?string $id the TZID to write, or null for the name of the zone.
	 * @throws TInvalidDataValueException when the database has no such zone.
	 * @return TICalComponent the VTIMEZONE.
	 */
	public function build(string $zone, int $firstYear, ?int $lastYear = null, ?string $id = null): TICalComponent
	{
		$zone = (new TSystemTimeZone($zone))->getDateTimeZone();
		$firstYear = min(max($firstYear, self::FIRST_YEAR + 1), self::LAST_YEAR);
		$lastYear = min(max($lastYear ?? $firstYear, $firstYear), self::LAST_YEAR);
		$begin = (int) gmmktime(0, 0, 0, 1, 1, $firstYear - 1);
		$patternYear = max($this->_year, $firstYear);
		$listYear = max($this->_year + self::HORIZON_YEARS, $lastYear);
		$end = (int) gmmktime(0, 0, 0, 1, 1, max($patternYear + self::PATTERN_YEARS, $listYear + 1));

		[$initial, $changes] = $this->getChanges($zone, $begin, $end);
		$observances = [];
		foreach ($this->findPatterns($changes, $patternYear) as [$rule, $matches]) {
			$observances[] = [$changes[$matches[0]], [], $rule];
			$changes = array_diff_key($changes, array_flip($matches));
		}
		$lists = [];
		foreach ($changes as $change) {
			if ($change['year'] <= $listYear) {
				$lists[$change['key'] . $change['name']][] = $change;
			}
		}
		foreach ($lists as $list) {
			$observances[] = [$list[0], array_slice($list, 1), null];
		}
		// Some observance has to be in force at the first time covered.
		$start = (int) gmmktime(0, 0, 0, 1, 1, $firstYear) - 86400;
		if (!array_filter($observances, fn (array $observance) => $observance[0]['time'] <= $start)) {
			$observances[] = [$initial, [], null];
		}
		usort($observances, fn (array $a, array $b) => $a[0]['time'] <=> $b[0]['time']);

		$component = new TICalComponent('VTIMEZONE');
		$component->addProperty(TICalProperty::text('TZID', $id ?? $zone->getName()));
		foreach ($observances as [$first, $others, $rule]) {
			$component->addComponent($this->createObservance($first, $others, $rule));
		}
		return $component;
	}

	/**
	 * @param TICalComponent $component the component to search, with those inside it.
	 * @param array<array{0: int, 1: int}> $used the first and last year of each TZID, added to.
	 */
	private function collect(TICalComponent $component, array &$used): void
	{
		foreach ($component->getProperties() as $property) {
			$id = $property->getParameter('TZID') ?? '';
			if ($id === '') {
				continue;
			}
			preg_match_all('/(?<!\d)(\d{4})\d{4}(?!\d)/', $property->getRawValue(), $matches);
			$used[$id] ??= $matches[1] === [] ? [$this->_year, $this->_year] : [(int) $matches[1][0], (int) $matches[1][0]];
			foreach ($matches[1] as $year) {
				$used[$id] = [min($used[$id][0], (int) $year), max($used[$id][1], (int) $year)];
			}
		}
		foreach ($component->getComponents() as $child) {
			$this->collect($child, $used);
		}
	}

	/**
	 * Lists the changes of offset of a zone, with the local date and time clocks show just before.
	 * @param \DateTimeZone $zone the zone.
	 * @param int $begin the instant to start from.
	 * @param int $end the instant to stop at.
	 * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>} the state at the start, and the changes.
	 */
	private function getChanges(\DateTimeZone $zone, int $begin, int $end): array
	{
		$transitions = $zone->getTransitions($begin, $end) ?: [['ts' => $begin, 'offset' => $zone->getOffset(new \DateTimeImmutable('@' . $begin)), 'isdst' => false, 'abbr' => $zone->getName()]];
		$from = $transitions[0]['offset'];
		$initial = null;
		$changes = [];
		foreach ($transitions as $transition) {
			if ($initial !== null && $transition['offset'] === $from) {
				continue;
			}
			$local = $transition['ts'] + $from;
			$change = [
				'time' => $transition['ts'],
				'local' => $local,
				'from' => $from,
				'to' => $transition['offset'],
				'daylight' => $transition['isdst'],
				'name' => $transition['abbr'],
				'year' => (int) gmdate('Y', $local),
				'month' => (int) gmdate('n', $local),
				'day' => (int) gmdate('j', $local),
				'days' => (int) gmdate('t', $local),
				'weekday' => (int) gmdate('N', $local),
				'clock' => gmdate('His', $local),
			];
			$change['key'] = implode('/', [$from, $change['to'], (int) $change['daylight'], '']);
			$from = $transition['offset'];
			if ($initial === null) {
				$initial = $change;
			} else {
				$changes[] = $change;
			}
		}
		return [$initial, $changes];
	}

	/**
	 * Finds the yearly rules that together make every change of the pattern years.
	 * @param array<int, array<string, mixed>> $changes the changes in order.
	 * @param int $year the first pattern year.
	 * @return array<array{0: string, 1: non-empty-list<int>}> each rule with the indexes of the changes it makes, from the first; empty when there is no pattern.
	 */
	private function findPatterns(array $changes, int $year): array
	{
		$groups = [];
		foreach ($changes as $index => $change) {
			if ($change['year'] >= $year && $change['year'] < $year + self::PATTERN_YEARS) {
				$groups[$change['key'] . $change['month'] . '/' . $change['clock']][] = $index;
			}
		}
		$patterns = [];
		foreach ($groups as $indexes) {
			$group = array_map(fn (int $index) => $changes[$index], $indexes);
			$matcher = $this->findRule($group);
			if ($matcher === null || array_column($group, 'year') !== range($year, $year + self::PATTERN_YEARS - 1)) {
				return [];
			}
			[$rule, $matches] = $matcher;
			// The same rule may have begun earlier. Follow it back until a year breaks it.
			$first = $group[0];
			for ($index = $indexes[0] - 1, $expected = $year - 1; $index >= 0; $index--) {
				$change = $changes[$index];
				if ($change['year'] < $expected) {
					break;
				}
				if ($change['year'] === $expected && $change['key'] === $first['key'] && $change['month'] === $first['month']
					&& $change['clock'] === $first['clock'] && $change['name'] === $first['name'] && $matches($change)) {
					array_unshift($indexes, $index);
					$expected--;
				}
			}
			for ($index = $indexes[count($indexes) - 1] + 1; $index < count($changes); $index++) {
				if ($changes[$index]['key'] === $first['key'] && $changes[$index]['month'] === $first['month'] && $matches($changes[$index])) {
					$indexes[] = $index;
				}
			}
			$patterns[] = [$rule, $indexes];
		}
		return $patterns;
	}

	/**
	 * Finds the rule for the day of a change that comes once a year in the same month.
	 * @param non-empty-list<array<string, mixed>> $group the changes.
	 * @return ?array{0: string, 1: callable(array<string, mixed>): bool} the rule and a test of whether a change is on its day, or null.
	 */
	private function findRule(array $group): ?array
	{
		$days = array_column($group, 'day');
		$prefix = 'FREQ=YEARLY;BYMONTH=' . $group[0]['month'];
		$low = min($group[0]['day'], ...$days);
		$high = max($group[0]['day'], ...$days);
		if ($low === $high) {
			return [$prefix . ';BYMONTHDAY=' . $low, fn (array $change) => $change['day'] === $low];
		}
		$weekday = $group[0]['weekday'];
		if (array_unique(array_column($group, 'weekday')) !== [$weekday]) {
			return null;
		}
		$name = TRecurrenceRule::WEEKDAYS[$weekday - 1];
		$isLast = fn (array $change) => $change['weekday'] === $weekday && $change['day'] > $change['days'] - 7;
		if (count(array_filter($group, $isLast)) === count($group)) {
			return [$prefix . ';BYDAY=-1' . $name, $isLast];
		}
		$nth = intdiv($low - 1, 7) + 1;
		if ($high <= $nth * 7) {
			return [$prefix . ';BYDAY=' . $nth . $name, fn (array $change) => $change['weekday'] === $weekday && intdiv($change['day'] - 1, 7) + 1 === $nth];
		}
		if ($high - $low > 6) {
			return null;
		}
		// Seven days in a row hold each weekday once: the first Sunday from the 9th on, say.
		return [
			$prefix . ';BYMONTHDAY=' . implode(',', range($low, $low + 6)) . ';BYDAY=' . $name,
			fn (array $change) => $change['weekday'] === $weekday && $change['day'] >= $low && $change['day'] <= $low + 6,
		];
	}

	/**
	 * @param array<string, mixed> $first the first change of the observance.
	 * @param array<array<string, mixed>> $others the later ones, when there is no rule.
	 * @param ?string $rule the rule, or null.
	 * @return TICalComponent the STANDARD or DAYLIGHT component.
	 */
	private function createObservance(array $first, array $others, ?string $rule): TICalComponent
	{
		$component = new TICalComponent($first['daylight'] ? 'DAYLIGHT' : 'STANDARD');
		$component->addProperty(new TICalProperty('DTSTART', gmdate('Ymd\THis', $first['local'])));
		$component->addProperty(new TICalProperty('TZOFFSETFROM', $this->formatOffset($first['from'])));
		$component->addProperty(new TICalProperty('TZOFFSETTO', $this->formatOffset($first['to'])));
		if ($rule !== null) {
			$component->addProperty(new TICalProperty('RRULE', $rule));
		}
		foreach ($others as $change) {
			$component->addProperty(TICalProperty::dateTimes('RDATE', TICalDateTime::fromString(gmdate('Ymd\THis', $change['local']))));
		}
		$component->addProperty(TICalProperty::text('TZNAME', $first['name']));
		return $component;
	}

	/**
	 * @param int $offset the seconds ahead of UTC.
	 * @return string the UTC-OFFSET value.
	 */
	private function formatOffset(int $offset): string
	{
		$size = abs($offset);
		return ($offset < 0 ? '-' : '+') . gmdate($size % 60 ? 'His' : 'Hi', $size);
	}
}
