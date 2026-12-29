<?php

/**
 * TEmbeddedTimeZone class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\TimeZone;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceFrequency;
use Belisoful\Prado\Util\Calendar\Recurrence\TRecurrenceRuleExpander;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TEmbeddedTimeZone class.
 *
 * A zone defined by the VTIMEZONE of a calendar. PHP cannot make a `DateTimeZone` of such a
 * definition, so this class finds the offsets itself.
 *
 * Before its first change a zone has the offset that change starts from.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TEmbeddedTimeZone implements ICalendarTimeZone
{
	use TLocalTimeTrait;

	/** The STANDARD and DAYLIGHT components a zone may have. */
	public const MAX_OBSERVANCES = 200;

	/** The changes of offset a zone may have. */
	public const MAX_CHANGES = 20000;

	/** The days and intervals to look at while finding the changes. */
	private const MAX_STEPS = 200000;

	/** Changes before this year are not looked for. Windows zones begin in 1601. */
	private const FIRST_YEAR = 1900;

	/** Changes are looked for up to the first of these years, and up to the second when a later time is asked for. */
	private const LAST_YEARS = [2050, 2200];

	private string $_id;

	/** @var array<array{0: TICalComponent, 1: int, 2: int}> each observance with the offsets before and after it. */
	private array $_observances = [];

	/** @var int[] the instants of change, in order. */
	private array $_times = [];

	/** @var int[] the offset from each change on. */
	private array $_offsets = [];

	private int $_initial = 0;

	private int $_level = 0;

	/** @var int the instant up to which the changes are known. */
	private int $_known = 0;

	/**
	 * @param TICalComponent $component the VTIMEZONE.
	 * @throws TInvalidDataValueException when the definition is unusable or too large.
	 */
	public function __construct(TICalComponent $component)
	{
		$this->_id = $component->getText('TZID') ?? '';
		foreach ($component->getComponents() as $observance) {
			if (in_array($observance->getName(), ['STANDARD', 'DAYLIGHT'], true)) {
				$this->_observances[] = [$observance, $this->readOffset($observance, 'TZOFFSETFROM'), $this->readOffset($observance, 'TZOFFSETTO')];
			}
		}
		if ($this->_observances === [] || count($this->_observances) > self::MAX_OBSERVANCES) {
			throw $this->invalid();
		}
		$this->findChanges();
	}

	/**
	 * @return string the TZID.
	 */
	public function getId(): string
	{
		return $this->_id;
	}

	/**
	 * @param int $timestamp seconds since 1970-01-01 UTC.
	 * @return int the seconds the zone is ahead of UTC at that instant.
	 */
	public function getOffset(int $timestamp): int
	{
		if ($timestamp >= $this->_known && isset(self::LAST_YEARS[$this->_level + 1])) {
			$this->_level++;
			try {
				$this->findChanges();
			} catch (TInvalidDataValueException) {
				// Too many changes in the far future: the last offset found goes on.
			}
		}
		$low = 0;
		$high = count($this->_times);
		while ($low < $high) {
			$middle = intdiv($low + $high, 2);
			if ($this->_times[$middle] <= $timestamp) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		return $low === 0 ? $this->_initial : $this->_offsets[$low - 1];
	}

	/**
	 * Lists the changes of offset of all observances.
	 * @throws TInvalidDataValueException when an observance is unusable or there are too many changes.
	 */
	private function findChanges(): void
	{
		$year = self::LAST_YEARS[$this->_level];
		$changes = [];
		$steps = 0;
		foreach ($this->_observances as [$observance, $from, $to]) {
			foreach ($this->findOnsets($observance, $from, $year, $steps) as $time) {
				$changes[$time] = [$from, $to];
				if (count($changes) > self::MAX_CHANGES) {
					throw $this->invalid();
				}
			}
		}
		ksort($changes);
		$this->_known = (int) gmmktime(0, 0, 0, 1, 1, $year);
		$this->_times = array_keys($changes);
		$this->_offsets = array_column($changes, 1);
		$this->_initial = array_column($changes, 0)[0] ?? 0;
	}

	/**
	 * Lists the instants at which an observance begins.
	 * @param TICalComponent $observance the STANDARD or DAYLIGHT component.
	 * @param int $offset the offset before it.
	 * @param int $lastYear the last year to look at.
	 * @param int $steps the work done so far, added to.
	 * @throws TInvalidDataValueException when the observance is unusable.
	 * @return \Generator<int, int> the instants. They are not in order.
	 */
	private function findOnsets(TICalComponent $observance, int $offset, int $lastYear, int &$steps): \Generator
	{
		$start = $observance->getProperty('DTSTART')?->getDateTime() ?? throw $this->invalid();
		$local = $start->getDay() * 86400 + $start->getSecondOfDay();
		yield $local - $offset;
		foreach ($observance->getProperties('RDATE') as $property) {
			if (substr_count($property->getRawValue(), ',') >= self::MAX_CHANGES) {
				throw $this->invalid();
			}
			foreach ($property->getDateTimes() as $date) {
				yield $date->getDay() * 86400 + $date->getSecondOfDay() - ($date->getIsUtc() ? 0 : $offset);
			}
		}
		$rule = $observance->getProperty('RRULE')?->getRecurrenceRule();
		if ($rule === null) {
			return;
		}
		// Clocks change a few times a year. Anything more frequent is not a time zone.
		if ($rule->getFrequency() !== TRecurrenceFrequency::Yearly && $rule->getFrequency() !== TRecurrenceFrequency::Monthly) {
			throw $this->invalid();
		}
		$until = $this->findUntil($rule->getUntil(), $offset);
		$remaining = $rule->getCount();
		$expander = new TRecurrenceRuleExpander($rule, $local, false, self::MAX_STEPS - $steps, $lastYear);
		// A rule with a COUNT has to be counted from its start.
		foreach ($expander->expand($remaining === null ? (int) gmmktime(0, 0, 0, 1, 1, self::FIRST_YEAR) : null) as $time) {
			if ($time === $local) {
				continue;
			}
			if ($time - $offset > $until || ($remaining !== null && --$remaining < 1)) {
				break;
			}
			yield $time - $offset;
		}
		$steps += $expander->getSteps();
		if ($expander->getIsTruncated()) {
			throw $this->invalid();
		}
	}

	/**
	 * @param ?TICalDateTime $until the UNTIL of a rule. It should be UTC; a local time is in the offset before the change.
	 * @param int $offset that offset.
	 * @return int the last instant.
	 */
	private function findUntil(?TICalDateTime $until, int $offset): int
	{
		if ($until === null) {
			return PHP_INT_MAX;
		}
		return $until->getDay() * 86400 + ($until->getIsDate() ? 86399 : $until->getSecondOfDay()) - ($until->getIsUtc() ? 0 : $offset);
	}

	/**
	 * @param TICalComponent $observance the STANDARD or DAYLIGHT component.
	 * @param string $name TZOFFSETFROM or TZOFFSETTO.
	 * @throws TInvalidDataValueException when it is missing or not an offset.
	 * @return int the seconds ahead of UTC.
	 */
	private function readOffset(TICalComponent $observance, string $name): int
	{
		$value = $observance->getProperty($name)?->getRawValue() ?? '';
		if (!preg_match('/^([+-]?)([01]\d|2[0-3])([0-5]\d)([0-5]\d)?$/D', trim($value), $match)) {
			throw $this->invalid();
		}
		$seconds = (int) $match[2] * 3600 + (int) $match[3] * 60 + (int) ($match[4] ?? 0);
		return $match[1] === '-' ? -$seconds : $seconds;
	}

	/**
	 * @return TInvalidDataValueException the exception to throw.
	 */
	private function invalid(): TInvalidDataValueException
	{
		return new TInvalidDataValueException('calendar_timezone_invalid', mb_strimwidth(mb_scrub($this->_id, 'UTF-8'), 0, 80, '…', 'UTF-8'));
	}
}
