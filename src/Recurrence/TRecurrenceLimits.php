<?php

/**
 * TRecurrenceLimits class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;
use Prado\TPropertyValue;

/**
 * TRecurrenceLimits class.
 *
 * The amount of work {@see TRecurrenceSet} does. A few bytes of a rule can ask for millions of
 * occurrences, so every amount has a ceiling:
 *
 * - Reaching {@see setMaxOccurrences MaxOccurrences}, {@see setMaxTotalOccurrences MaxTotalOccurrences},
 *   {@see setMaxSteps MaxSteps} or {@see setMaxTotalSteps MaxTotalSteps} ends the search, and
 *   {@see TOccurrenceList::getIsTruncated} is true.
 * - A longer query than {@see setMaxWindowDays MaxWindowDays} is refused.
 * - An event with more than {@see setMaxDates MaxDates} or {@see setMaxOverrides MaxOverrides} is refused.
 * - After {@see setLastYear LastYear} there are no occurrences.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TRecurrenceLimits extends TComponent
{
	private int $_maxOccurrences = 5000;
	private int $_maxTotalOccurrences = 20000;
	private int $_maxSteps = 200000;
	private int $_maxTotalSteps = 2000000;
	private int $_maxWindowDays = 1830;
	private int $_lastYear = 2200;
	private int $_maxDates = 10000;
	private int $_maxOverrides = 2000;

	/**
	 * @param string $name the property being set.
	 * @param mixed $value the value.
	 * @param int $maximum the highest value.
	 * @throws TInvalidDataValueException when the value is out of range.
	 * @return int the value.
	 */
	private function ensureLimit(string $name, mixed $value, int $maximum = PHP_INT_MAX): int
	{
		$value = TPropertyValue::ensureInteger($value);
		if ($value < 1 || $value > $maximum) {
			throw new TInvalidDataValueException('calendar_recurrence_limit_invalid', $name, $value);
		}
		return $value;
	}

	/**
	 * @return int the occurrences one event may give to a query. Default 5,000.
	 */
	public function getMaxOccurrences(): int
	{
		return $this->_maxOccurrences;
	}

	/**
	 * @param int|string $value the occurrences one event may give to a query.
	 */
	public function setMaxOccurrences($value): void
	{
		$this->_maxOccurrences = $this->ensureLimit('MaxOccurrences', $value);
	}

	/**
	 * @return int the occurrences all events together may give to a query. Default 20,000.
	 */
	public function getMaxTotalOccurrences(): int
	{
		return $this->_maxTotalOccurrences;
	}

	/**
	 * @param int|string $value the occurrences all events together may give to a query.
	 */
	public function setMaxTotalOccurrences($value): void
	{
		$this->_maxTotalOccurrences = $this->ensureLimit('MaxTotalOccurrences', $value);
	}

	/**
	 * @return int the days, intervals and occurrences to look at for one event in a query. Default 200,000.
	 */
	public function getMaxSteps(): int
	{
		return $this->_maxSteps;
	}

	/**
	 * @param int|string $value the days, intervals and occurrences to look at for one event in a query.
	 */
	public function setMaxSteps($value): void
	{
		$this->_maxSteps = $this->ensureLimit('MaxSteps', $value);
	}

	/**
	 * @return int the days, intervals and occurrences to look at for all events in a query. Default 2,000,000.
	 */
	public function getMaxTotalSteps(): int
	{
		return $this->_maxTotalSteps;
	}

	/**
	 * @param int|string $value the days, intervals and occurrences to look at for all events in a query.
	 */
	public function setMaxTotalSteps($value): void
	{
		$this->_maxTotalSteps = $this->ensureLimit('MaxTotalSteps', $value);
	}

	/**
	 * @return int the days between the two ends of a query. Default 1,830, five years.
	 */
	public function getMaxWindowDays(): int
	{
		return $this->_maxWindowDays;
	}

	/**
	 * @param int|string $value the days between the two ends of a query.
	 */
	public function setMaxWindowDays($value): void
	{
		$this->_maxWindowDays = $this->ensureLimit('MaxWindowDays', $value, 4000000);
	}

	/**
	 * @return int the last year with occurrences, up to 9998. Default 2200.
	 */
	public function getLastYear(): int
	{
		return $this->_lastYear;
	}

	/**
	 * @param int|string $value the last year with occurrences, up to 9998.
	 */
	public function setLastYear($value): void
	{
		$this->_lastYear = $this->ensureLimit('LastYear', $value, 9998);
	}

	/**
	 * @return int the RDATE and EXDATE values of one event. Default 10,000.
	 */
	public function getMaxDates(): int
	{
		return $this->_maxDates;
	}

	/**
	 * @param int|string $value the RDATE and EXDATE values of one event.
	 */
	public function setMaxDates($value): void
	{
		$this->_maxDates = $this->ensureLimit('MaxDates', $value);
	}

	/**
	 * @return int the changed occurrences of one event. Default 2,000.
	 */
	public function getMaxOverrides(): int
	{
		return $this->_maxOverrides;
	}

	/**
	 * @param int|string $value the changed occurrences of one event.
	 */
	public function setMaxOverrides($value): void
	{
		$this->_maxOverrides = $this->ensureLimit('MaxOverrides', $value);
	}
}
