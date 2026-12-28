<?php

/**
 * TSystemTimeZone class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\TimeZone;

use Prado\Exceptions\TInvalidDataValueException;

/**
 * TSystemTimeZone class.
 *
 * A zone of the time zone database PHP uses.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TSystemTimeZone implements ICalendarTimeZone
{
	private \DateTimeZone $_zone;

	/**
	 * @param string $id the name of the zone, such as `Europe/Berlin`, in any case.
	 * @throws TInvalidDataValueException when the database has no such zone.
	 */
	public function __construct(string $id)
	{
		$name = TCalendarTimeZoneResolver::findSystemName($id);
		if ($name === null) {
			throw new TInvalidDataValueException('calendar_timezone_unknown', mb_strimwidth(mb_scrub($id, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		$this->_zone = new \DateTimeZone($name);
	}

	/**
	 * @return string the name of the zone.
	 */
	public function getId(): string
	{
		return $this->_zone->getName();
	}

	/**
	 * @return \DateTimeZone the PHP zone.
	 */
	public function getDateTimeZone(): \DateTimeZone
	{
		return $this->_zone;
	}

	/**
	 * @param int $timestamp seconds since 1970-01-01 UTC.
	 * @return int the seconds the zone is ahead of UTC at that instant.
	 */
	public function getOffset(int $timestamp): int
	{
		return $this->_zone->getOffset(new \DateTimeImmutable('@' . $timestamp));
	}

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
