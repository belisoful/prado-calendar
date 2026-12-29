<?php

/**
 * TLocalTimeTrait class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\TimeZone;

/**
 * TLocalTimeTrait trait.
 *
 * Finds the instant of a local time from the offsets of a zone, as {@see ICalendarTimeZone}
 * describes: before a gap in the local time, and the first of two equal local times.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
trait TLocalTimeTrait
{
	/**
	 * @param int $timestamp seconds since 1970-01-01 UTC.
	 * @return int the seconds the zone is ahead of UTC at that instant.
	 */
	abstract public function getOffset(int $timestamp): int;

	/**
	 * @param int $day the days from 1970-01-01 to the local date.
	 * @param int $second the seconds from local midnight, as the clock shows them.
	 * @return int seconds since 1970-01-01 UTC.
	 */
	public function toTimestamp(int $day, int $second): int
	{
		$local = $day * 86400 + $second;
		// A day is longer than any offset, so these are the offsets on either side of a change.
		$before = $this->getOffset($local - 86400);
		if ($this->getOffset($local - $before) === $before) {
			return $local - $before;
		}
		$after = $this->getOffset($local + 86400);
		return $this->getOffset($local - $after) === $after ? $local - $after : $local - $before;
	}
}
