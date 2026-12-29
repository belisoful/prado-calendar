<?php

/**
 * TRecurrenceSet class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalPeriod;
use Belisoful\Prado\Util\Calendar\ICal\TICalProblem;
use Belisoful\Prado\Util\Calendar\ICal\TICalProperty;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TRecurrenceSet class.
 *
 * Finds when an event takes place: its start, its rule, its RDATE and EXDATE, and its changed
 * occurrences.
 * ```php
 * $sets = TRecurrenceSet::fromCalendar($calendar, new TCalendarTimeZoneResolver('Europe/Berlin'));
 * foreach (TRecurrenceSet::query($sets, $from, $to) as $occurrence) {
 *     echo $occurrence->getStart(), ' ', $occurrence->getComponent()->getText('SUMMARY');
 * }
 * ```
 *
 * The default zone of the resolver decides when whole days and times without a zone are. Give
 * it the zone of the person who looks.
 *
 * ## Where the RFC leaves a choice
 * - The start is always the first occurrence, even when the rule does not make it.
 * - A time that clocks skip moves on by the length of the gap. One that comes twice is the first.
 * - Two occurrences at the same instant are one, also for COUNT.
 * - A changed occurrence is there even when the rule does not make the start it replaces.
 * - A change with `RANGE=THISANDFUTURE` moves the later occurrences by the same local time.
 * - An occurrence with the status CANCELLED is listed. What to do with it is up to the caller.
 *
 * What cannot be used is left out and listed by {@see getProblems}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TRecurrenceSet
{
	/** The first and last instants of the years 1 to 9998. */
	private const EARLIEST = -62135596800;
	private const LATEST = 253370764799;

	private readonly TCalendarTimeZoneResolver $_zones;

	private readonly TRecurrenceLimits $_limits;

	/** @var ?TEventTiming the event itself, or null when it has no usable start. */
	private ?TEventTiming $_master = null;

	private ?TRecurrenceRule $_rule = null;

	/** @var int the key of the last occurrence that UNTIL allows. */
	private int $_until = PHP_INT_MAX;

	/** @var array<int, ?TICalPeriod> the RDATE values by key, in order. */
	private array $_dates = [];

	/** @var array<int, true> the EXDATE values by key. */
	private array $_exceptions = [];

	/** @var array<int, TEventTiming> the changed occurrences by the key they replace. */
	private array $_overrides = [];

	/** @var array<int, TEventTiming> those that also change every later occurrence, in order. */
	private array $_ranges = [];

	/** @var int[] their keys. */
	private array $_rangeKeys = [];

	/** @var array<int, int> the seconds of local time by which each of those moves occurrences. */
	private array $_shifts = [];

	private bool $_recurring = false;

	/** @var TICalProblem[] */
	private array $_problems = [];

	/** @var int the work done by the last search. */
	private int $_steps = 0;

	private ?int $_calendarId = null;

	/**
	 * @param TCalendarEvent $event the event with its changed occurrences.
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @param ?TRecurrenceLimits $limits the limits, or null for the defaults.
	 * @throws TInvalidDataValueException when the event has more dates or changed occurrences than the limits allow.
	 */
	public function __construct(private readonly TCalendarEvent $event, ?TCalendarTimeZoneResolver $zones = null, ?TRecurrenceLimits $limits = null)
	{
		$this->_zones = $zones ?? new TCalendarTimeZoneResolver();
		$this->_limits = $limits ?? new TRecurrenceLimits();
		$this->_master = $this->createTiming($event->getComponent());
		if ($this->_master !== null) {
			$this->readRule($this->_master);
			$this->readDates($this->_master);
			$this->readOverrides($this->_master);
		}
	}

	/**
	 * Makes the sets of all events in a calendar. The VTIMEZONE components of the calendar are
	 * used for the zones the system does not know.
	 * @param TICalComponent $calendar the VCALENDAR.
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @param ?TRecurrenceLimits $limits the limits, or null for the defaults.
	 * @throws TInvalidDataValueException when an event has more dates or changed occurrences than the limits allow.
	 * @return self[] one set for each event.
	 */
	public static function fromCalendar(TICalComponent $calendar, ?TCalendarTimeZoneResolver $zones = null, ?TRecurrenceLimits $limits = null): array
	{
		$zones = ($zones ?? new TCalendarTimeZoneResolver())->withCalendar($calendar);
		$limits ??= new TRecurrenceLimits();
		return array_map(fn (TCalendarEvent $event) => new self($event, $zones, $limits), TCalendarEvent::fromCalendar($calendar));
	}

	/**
	 * Finds the occurrences of several events in a window of time.
	 * @param iterable<self> $sets the events.
	 * @param int $from the first instant of the window.
	 * @param int $to the instant after the window.
	 * @param ?TRecurrenceLimits $limits the limits of the whole query, or null for the defaults.
	 * @throws TInvalidDataValueException when the window is empty or too long.
	 * @return TOccurrenceList the occurrences that are at least partly in the window.
	 */
	public static function query(iterable $sets, int $from, int $to, ?TRecurrenceLimits $limits = null): TOccurrenceList
	{
		$limits ??= new TRecurrenceLimits();
		self::checkWindow($from, $to, $limits);
		$occurrences = $truncations = [];
		$steps = $limits->getMaxTotalSteps();
		foreach ($sets as $set) {
			$left = $limits->getMaxTotalOccurrences() - count($occurrences);
			$list = $set->search($from, $to, max(0, min($left, $set->_limits->getMaxOccurrences())), max(0, min($steps, $set->_limits->getMaxSteps())));
			$steps -= $set->_steps;
			foreach ($list as $occurrence) {
				$occurrence->setCalendarID($set->_calendarId);
			}
			array_push($occurrences, ...$list->toArray());
			array_push($truncations, ...$list->getTruncations());
		}
		return new TOccurrenceList($occurrences, $truncations);
	}

	/**
	 * @return TCalendarEvent the event.
	 */
	public function getEvent(): TCalendarEvent
	{
		return $this->event;
	}

	/**
	 * @param ?int $value the ID of the stored calendar the event is in, which {@see query} gives
	 *   to its occurrences.
	 * @since 0.3.0
	 */
	public function setCalendarID(?int $value): void
	{
		$this->_calendarId = $value;
	}

	/**
	 * @return int the work the last search or {@see getRange} did.
	 * @since 0.3.0
	 */
	public function getSteps(): int
	{
		return $this->_steps;
	}

	/**
	 * Lists what was wrong with the event, such as a rule that cannot be read. Everything else
	 * about the event is still used.
	 * @return TICalProblem[] the problems, without line numbers.
	 */
	public function getProblems(): array
	{
		$problems = $this->_problems;
		$master = $this->_master;
		if ($master === null) {
			return $problems;
		}
		$start = $master->getLocalStart();
		if ($this->_rule !== null) {
			$expander = new TRecurrenceRuleExpander($this->_rule, $start, $master->getAllDay(), 400);
			if ($expander->expand()->current() !== $start) {
				$problems[] = self::createProblem(new TInvalidDataValueException('calendar_recurrence_start_unmatched'), TICalProblem::WARNING);
			}
		}
		$id = $master->getStart()->getTimeZoneId();
		if ($id !== null) {
			$zone = $this->_zones->resolve($id);
			$embedded = $this->_zones->getEmbeddedZone($id);
			$timestamp = $master->toTimestamp($start);
			$name = mb_strimwidth(mb_scrub($id, 'UTF-8'), 0, 80, '…', 'UTF-8');
			if (in_array($id, $this->_zones->getUnresolved(), true)) {
				$problems[] = self::createProblem(new TInvalidDataValueException('calendar_timezone_unresolved', $name, $zone->getId()), TICalProblem::WARNING);
			} elseif ($embedded !== null && $embedded->getOffset($timestamp) !== $zone->getOffset($timestamp)) {
				$problems[] = self::createProblem(new TInvalidDataValueException('calendar_timezone_differs', $name), TICalProblem::WARNING);
			}
		}
		return $problems;
	}

	/**
	 * Finds the occurrences in a window of time.
	 * @param int $from the first instant of the window.
	 * @param int $to the instant after the window.
	 * @throws TInvalidDataValueException when the window is empty or too long.
	 * @return TOccurrenceList the occurrences that are at least partly in the window.
	 */
	public function getOccurrences(int $from, int $to): TOccurrenceList
	{
		self::checkWindow($from, $to, $this->_limits);
		return $this->search($from, $to, $this->_limits->getMaxOccurrences(), $this->_limits->getMaxSteps());
	}

	/**
	 * Finds the next occurrences, however far away they are.
	 * @param int $after the instant after which they start.
	 * @param int $count how many to find, up to {@see TRecurrenceLimits::getMaxOccurrences MaxOccurrences}.
	 * @return TOccurrenceList the occurrences. There are fewer when the event ends, or when the list is truncated.
	 */
	public function getNextOccurrences(int $after, int $count = 1): TOccurrenceList
	{
		$count = max(1, min($count, $this->_limits->getMaxOccurrences()));
		return $this->search($after, null, $count, $this->_limits->getMaxSteps());
	}

	/**
	 * Finds the time the event covers, from its first start to its last end. The last end of a
	 * rule with UNTIL can be too late, but never too early.
	 * @return ?array{0: int, 1: ?int} the first start, and the last end or null when there is none or it is too far to find; null when the event has no occurrences.
	 */
	public function getRange(): ?array
	{
		$master = $this->_master;
		$first = $this->getNextOccurrences(self::EARLIEST - 1)->toArray();
		if ($master === null || $first === []) {
			return null;
		}
		$start = $first[0]->getStartTimestamp();
		if ($this->_rule !== null && !$this->_rule->getIsBounded()) {
			return [$start, null];
		}
		$end = $first[0]->getEndTimestamp();
		if ($this->_rule?->getUntil() !== null) {
			// Two days more cover every zone.
			$end = max($end, $this->_until + 172800 + $this->getMaxLength() + $this->getMaxShift());
		}
		$this->_steps = 0;
		$keys = $this->getKeys(self::EARLIEST, null, $this->_limits->getMaxSteps(), $this->_steps, $this->_rule?->getUntil() === null);
		foreach ($keys as $key => $local) {
			if (++$this->_steps > $this->_limits->getMaxSteps()) {
				return [$start, null];
			}
			if (!isset($this->_exceptions[$key]) && !isset($this->_overrides[$key])) {
				$end = max($end, $this->createOccurrence($master, $key, $local)->getEndTimestamp());
			}
		}
		if ($keys->getReturn()) {
			return [$start, null];
		}
		foreach ($this->_overrides as $key => $override) {
			$end = max($end, $override->createOccurrence($override->getLocalStart(), null, $master, $key)->getEndTimestamp());
		}
		return [$start, $end];
	}

	/**
	 * Finds occurrences: those in a window, or a number of them after an instant.
	 * @param int $from the first instant of the window, or the instant to search after.
	 * @param ?int $to the instant after the window, or null to find a number of occurrences.
	 * @param int $count the most occurrences to find.
	 * @param int $maxSteps the most work to do.
	 * @return TOccurrenceList the occurrences.
	 */
	private function search(int $from, ?int $to, int $count, int $maxSteps): TOccurrenceList
	{
		$this->_steps = 0;
		$from = min(max($from, self::EARLIEST), self::LATEST);
		$master = $this->_master;
		if ($master === null) {
			return new TOccurrenceList();
		}
		$uid = $this->event->getComponent()->getText('UID') ?? '';
		$matches = fn (TOccurrence $occurrence): bool => $to === null
			? $occurrence->getStartTimestamp() > $from
			: $occurrence->getStartTimestamp() < $to && ($occurrence->getEndTimestamp() > $from || $occurrence->getStartTimestamp() >= $from);

		$found = [];
		// The earliest starts found when only a number of them is wanted, the latest on top.
		$starts = new \SplMaxHeap();
		$add = function (TOccurrence $occurrence) use (&$found, $starts, $to, $count): void {
			$found[] = $occurrence;
			if ($to === null) {
				$starts->insert($occurrence->getStartTimestamp());
				if (count($starts) > $count) {
					$starts->extract();
				}
			}
		};
		foreach ($this->_overrides as $key => $override) {
			$occurrence = $override->createOccurrence($override->getLocalStart(), null, $master, $key);
			$this->_steps++;
			if ($matches($occurrence)) {
				if ($to !== null && count($found) >= $count) {
					return new TOccurrenceList($found, [[$uid, $from]]);
				}
				$add($occurrence);
			}
		}

		// How far a start can be from its key: by a change to later occurrences, and by the zone
		// for a whole day, whose key is not an instant.
		$slack = $master->getAllDay() || $this->_shifts !== [] ? 172800 : 0;
		$earlier = min([0, ...$this->_shifts]) - $slack;
		$later = $this->getMaxShift() + $slack;
		$begin = $from - ($to === null ? 0 : $this->getMaxLength()) - $later;
		// Just after a gap, a skipped local time still counts with the offset from before it.
		$begin = min($master->toLocal($begin), $master->toLocal($begin - 86400) + 86400);
		$end = $to === null ? null : $to - $earlier + 172800;
		$keys = $this->getKeys($begin, $end, $maxSteps, $this->_steps);
		$reached = $from;
		$truncated = false;
		foreach ($keys as $key => $local) {
			if ($to !== null ? $key + $earlier >= $to : count($starts) >= $count && $key + $earlier > $starts->top()) {
				break;
			}
			$reached = max($from, $key + $earlier);
			if (++$this->_steps > $maxSteps) {
				$truncated = true;
				break;
			}
			if (isset($this->_exceptions[$key]) || isset($this->_overrides[$key])) {
				continue;
			}
			$occurrence = $this->createOccurrence($master, $key, $local);
			if ($matches($occurrence)) {
				if ($to !== null && count($found) >= $count) {
					$truncated = true;
					break;
				}
				$add($occurrence);
			}
		}
		$truncated = $truncated || (!$keys->valid() && $keys->getReturn());
		$list = new TOccurrenceList($found, $truncated ? [[$uid, $reached]] : []);
		return $to === null && count($list) > $count ? new TOccurrenceList(array_slice($list->toArray(), 0, $count), $list->getTruncations()) : $list;
	}

	/**
	 * Lists the original starts of the event: those of the start, the rule and the RDATE values,
	 * each once and in order. EXDATE is not applied.
	 * @param int $from the local time before which starts of the rule may be left out.
	 * @param ?int $to the local time from which on they may be left out, or null.
	 * @param int $maxSteps the most work to do.
	 * @param int $steps the work done so far, added to.
	 * @param bool $withRule whether to list the starts the rule makes.
	 * @return \Generator<int, int, mixed, bool> the local time of each start by its key. It returns whether the limit of work ended the list.
	 */
	private function getKeys(int $from, ?int $to, int $maxSteps, int &$steps, bool $withRule = true): \Generator
	{
		$dates = [];
		$zone = $this->_master?->getAllDay() ? null : $this->_master;
		foreach ($this->_dates as $key => $_) {
			$dates[] = [$key, $zone?->toLocal($key) ?? $key];
		}
		$next = 0;
		$ruleKeys = $this->getRuleKeys($from, $to, $maxSteps, $steps, $withRule);
		foreach ($ruleKeys as $key => $local) {
			while (isset($dates[$next]) && $dates[$next][0] <= $key) {
				if ($dates[$next][0] < $key) {
					yield $dates[$next][0] => $dates[$next][1];
				}
				$next++;
			}
			yield $key => $local;
		}
		if ($ruleKeys->getReturn()) {
			return true;
		}
		while (isset($dates[$next])) {
			yield $dates[$next][0] => $dates[$next][1];
			$next++;
		}
		return false;
	}

	/**
	 * Lists the starts the event has from its DTSTART and its rule, up to COUNT or UNTIL.
	 * @param int $from the local time before which starts may be left out.
	 * @param ?int $to the local time from which on they may be left out, or null.
	 * @param int $maxSteps the most work to do.
	 * @param int $steps the work done so far, added to.
	 * @param bool $withRule whether to list the starts the rule makes.
	 * @return \Generator<int, int, mixed, bool> the local time of each start by its key. It returns whether the limit of work ended the list.
	 */
	private function getRuleKeys(int $from, ?int $to, int $maxSteps, int &$steps, bool $withRule): \Generator
	{
		$master = $this->_master;
		if ($master === null) {
			return false;
		}
		$start = $master->getLocalStart();
		$last = $master->getKey($start);
		$remaining = $this->_rule?->getCount() ?? PHP_INT_MAX;
		if ($remaining !== PHP_INT_MAX || $from <= $start) {
			// COUNT counts from the start, so the rule has to be followed from there.
			$from = $start;
			yield $last => $start;
			$remaining--;
		}
		if ($this->_rule === null || !$withRule || $remaining < 1) {
			return false;
		}
		$before = $steps;
		$expander = new TRecurrenceRuleExpander($this->_rule, $start, $master->getAllDay(), max(0, $maxSteps - $before), $this->_limits->getLastYear());
		// Local times that clocks skip become later instants than the times after the gap, so
		// they wait here until the others have caught up.
		$skipped = new \SplQueue();
		foreach ($expander->expand($from, $to) as $local) {
			$steps = $before + $expander->getSteps();
			$key = $master->getKey($local);
			if (!$master->getAllDay() && $master->toLocal($key) !== $local) {
				$skipped->enqueue([$key, $local]);
				continue;
			}
			$ready = [];
			while (!$skipped->isEmpty() && $skipped->bottom()[0] < $key) {
				$ready[] = $skipped->dequeue();
			}
			$ready[] = [$key, $local];
			foreach ($ready as [$time, $value]) {
				if ($time <= $last) {
					continue;
				}
				if ($time > $this->_until) {
					return false;
				}
				yield $time => $value;
				$last = $time;
				if (--$remaining < 1) {
					return false;
				}
			}
		}
		$steps = $before + $expander->getSteps();
		foreach ($skipped as [$time, $value]) {
			if ($time > $last && $time <= $this->_until && $remaining-- > 0) {
				yield $time => $value;
				$last = $time;
			}
		}
		return $expander->getIsTruncated();
	}

	/**
	 * Makes an occurrence that has no change of its own.
	 * @param TEventTiming $master the event.
	 * @param int $key its key.
	 * @param int $local its original local start.
	 * @return TOccurrence the occurrence.
	 */
	private function createOccurrence(TEventTiming $master, int $key, int $local): TOccurrence
	{
		$series = $this->_recurring ? $master : null;
		$range = $this->findRange($key);
		if ($range !== null) {
			return $this->_ranges[$range]->createOccurrence($local + $this->_shifts[$range], null, $series, $key);
		}
		$period = $this->_dates[$key] ?? null;
		$length = $period === null ? null : max(0, $period->getEnd($this->_zones)->getTimestamp($this->_zones) - $period->getStart()->getTimestamp($this->_zones));
		return $master->createOccurrence($local, $length, $series, $key);
	}

	/**
	 * @param int $key the key of an occurrence.
	 * @return ?int the key of the last change to later occurrences that is not after it, or null.
	 */
	private function findRange(int $key): ?int
	{
		$low = 0;
		$high = count($this->_rangeKeys);
		while ($low < $high) {
			$middle = intdiv($low + $high, 2);
			if ($this->_rangeKeys[$middle] <= $key) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		return $low === 0 ? null : $this->_rangeKeys[$low - 1];
	}

	/**
	 * @return int the most seconds an occurrence can last, apart from those with a change of their own.
	 */
	private function getMaxLength(): int
	{
		$length = $this->_master?->getMaxLength() ?? 0;
		foreach ($this->_ranges as $range) {
			$length = max($length, $range->getMaxLength());
		}
		return $length;
	}

	/**
	 * @return int the most seconds by which a change moves later occurrences to a later time.
	 */
	private function getMaxShift(): int
	{
		return max([0, ...$this->_shifts]);
	}

	/**
	 * @param TEventTiming $master the event.
	 */
	private function readRule(TEventTiming $master): void
	{
		$component = $master->getComponent();
		$rules = $component->getProperties('RRULE');
		$this->_recurring = $rules !== [] || $component->getProperty('RDATE') !== null;
		if (count($rules) > 1) {
			$this->report(new TInvalidDataValueException('calendar_recurrence_rules_several', count($rules)));
		}
		if ($component->getProperty('EXRULE') !== null) {
			$this->report(new TInvalidDataValueException('calendar_recurrence_exrule'));
		}
		if ($rules === []) {
			return;
		}
		try {
			$rule = $rules[0]->getRecurrenceRule();
			$until = $rule->withUntilFor($master->getStart(), $this->_zones)->getUntil();
		} catch (TInvalidDataValueException $e) {
			$this->report($e);
			return;
		}
		$this->_rule = $rule;
		if ($until !== null) {
			$this->_until = $until->getIsDate() ? $until->getDay() * 86400 : $until->getTimestamp($this->_zones);
			if ((string) $until !== (string) $rule->getUntil()) {
				$this->report(new TInvalidDataValueException('calendar_recurrence_until_form', (string) $rule->getUntil()), TICalProblem::WARNING);
			}
		}
	}

	/**
	 * Reads RDATE and EXDATE.
	 * @param TEventTiming $master the event.
	 */
	private function readDates(TEventTiming $master): void
	{
		$count = 0;
		$maximum = $this->_limits->getMaxDates();
		foreach (['RDATE', 'EXDATE'] as $name) {
			foreach ($master->getComponent()->getProperties($name) as $property) {
				$count += substr_count($property->getRawValue(), ',') + 1;
				if ($count > $maximum) {
					throw new TInvalidDataValueException('calendar_recurrence_dates_limit', $maximum);
				}
				$zone = $property->getParameter('TZID');
				foreach (explode(',', $property->getRawValue()) as $value) {
					try {
						$period = str_contains($value, '/') && $name === 'RDATE' ? TICalPeriod::fromString($value, $zone) : null;
						$key = $master->getKeyOf($period?->getStart() ?? TICalDateTime::fromString($value, $zone));
					} catch (TInvalidDataValueException $e) {
						$this->report($e);
						continue;
					}
					if ($name === 'EXDATE') {
						$this->_exceptions[$key] = true;
					} else {
						$this->_dates[$key] = $period ?? $this->_dates[$key] ?? null;
					}
				}
			}
		}
		ksort($this->_dates);
	}

	/**
	 * Reads the changed occurrences.
	 * @param TEventTiming $master the event.
	 */
	private function readOverrides(TEventTiming $master): void
	{
		$overrides = $this->event->getOverrides();
		if (count($overrides) > $this->_limits->getMaxOverrides()) {
			throw new TInvalidDataValueException('calendar_recurrence_overrides_limit', $this->_limits->getMaxOverrides());
		}
		$this->_recurring = $this->_recurring || $overrides !== [];
		foreach ($overrides as $override) {
			$component = $override->getComponent();
			$property = $component->getProperty('RECURRENCE-ID');
			$timing = $this->createTiming($component);
			if ($timing === null || $property === null) {
				continue;
			}
			try {
				$key = $master->getKeyOf($property->getDateTime());
			} catch (TInvalidDataValueException $e) {
				$this->report($e);
				continue;
			}
			$other = $this->_overrides[$key] ?? null;
			if ($other !== null && (int) $other->getComponent()->getText('SEQUENCE') > $override->getSequence()) {
				continue;
			}
			$this->_overrides[$key] = $timing;
			unset($this->_ranges[$key], $this->_shifts[$key]);
			if (strtoupper($property->getParameter('RANGE') ?? '') === 'THISANDFUTURE') {
				$this->_ranges[$key] = $this->createRangeTiming($timing, $master);
				$this->_shifts[$key] = $this->_ranges[$key]->getLocalStart() - ($master->getAllDay() ? $key : $master->toLocal($key));
			}
		}
		ksort($this->_ranges);
		$this->_rangeKeys = array_keys($this->_ranges);
	}

	/**
	 * Gives a change that is written in UTC the zone of the event, so that the occurrences it
	 * moves keep their local time all year.
	 * @param TEventTiming $timing the change.
	 * @param TEventTiming $master the event.
	 * @return TEventTiming the change to apply to later occurrences.
	 */
	private function createRangeTiming(TEventTiming $timing, TEventTiming $master): TEventTiming
	{
		if (!$timing->getStart()->getIsUtc() || $master->getStart()->getTimeZoneId() === null) {
			return $timing;
		}
		$component = clone $timing->getComponent();
		$component->setProperty(TICalProperty::dateTimes('DTSTART', $timing->getStart()->withFormOf($master->getStart(), $this->_zones)));
		return $this->createTiming($component, false) ?? $timing;
	}

	/**
	 * @param TICalComponent $component a VEVENT.
	 * @param bool $report whether to list its problems.
	 * @return ?TEventTiming its timing, or null when it has no usable start.
	 */
	private function createTiming(TICalComponent $component, bool $report = true): ?TEventTiming
	{
		$add = function (TException $e) use ($report): void {
			if ($report) {
				$this->report($e);
			}
		};
		try {
			return new TEventTiming($component, $this->_zones, $add);
		} catch (TInvalidDataValueException $e) {
			$add($e);
			return null;
		}
	}

	/**
	 * @param TException $exception what is wrong.
	 * @param string $severity a {@see TICalProblem} severity.
	 */
	private function report(TException $exception, string $severity = TICalProblem::ERROR): void
	{
		if (count($this->_problems) < 100) {
			$this->_problems[] = self::createProblem($exception, $severity);
		}
	}

	/**
	 * @param TException $exception what is wrong.
	 * @param string $severity a {@see TICalProblem} severity.
	 * @return TICalProblem the problem.
	 */
	private static function createProblem(TException $exception, string $severity): TICalProblem
	{
		return new TICalProblem(0, (string) $exception->getErrorCode(), $exception->getMessage(), $severity);
	}

	/**
	 * @param int $from the first instant of a window.
	 * @param int $to the instant after it.
	 * @param TRecurrenceLimits $limits the limits.
	 * @throws TInvalidDataValueException when the window is empty or too long.
	 */
	private static function checkWindow(int $from, int $to, TRecurrenceLimits $limits): void
	{
		$days = $limits->getMaxWindowDays();
		if ($to <= $from) {
			throw new TInvalidDataValueException('calendar_recurrence_window_empty');
		}
		if ($to > self::LATEST || $from < self::EARLIEST || $to - $from > $days * 86400) {
			throw new TInvalidDataValueException('calendar_recurrence_window_long', $days);
		}
	}
}
