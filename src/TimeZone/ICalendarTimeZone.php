<?php

/**
 * ICalendarTimeZone class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\TimeZone;

/**
 * ICalendarTimeZone interface.
 *
 * Converts between the clock of a place and instants. Local times are a day number and a
 * second of the day, so an implementation needs no PHP time zone behind it.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
interface ICalendarTimeZone
{
	/**
	 * @return string the name of the zone.
	 */
	public function getId(): string;

	/**
	 * Finds the instant of a local time. A time that clocks skip uses the offset from before
	 * the change, so 02:30 becomes 03:30. A time that comes twice means the first.
	 * @param int $day the days from 1970-01-01 to the local date.
	 * @param int $second the seconds from local midnight, as the clock shows them.
	 * @return int seconds since 1970-01-01 UTC.
	 */
	public function toTimestamp(int $day, int $second): int;

	/**
	 * @param int $timestamp seconds since 1970-01-01 UTC.
	 * @return int the seconds the zone is ahead of UTC at that instant.
	 */
	public function getOffset(int $timestamp): int;
}
