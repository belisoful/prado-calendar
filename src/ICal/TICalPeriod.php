<?php

/**
 * TICalPeriod class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TICalPeriod class.
 *
 * An immutable RFC 5545 PERIOD: a start, and an end or a duration.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalPeriod implements \Stringable
{
	/**
	 * @param TICalDateTime $start the start, a time.
	 * @param TICalDateTime|TICalDuration $end the end, or the length.
	 * @throws TInvalidDataValueException when either end is a whole day or the length is negative.
	 */
	public function __construct(private readonly TICalDateTime $start, private readonly TICalDateTime|TICalDuration $end)
	{
		if ($start->getIsDate() || ($end instanceof TICalDateTime ? $end->getIsDate() : $end->getIsNegative())) {
			throw new TInvalidDataValueException('calendar_period_invalid', $start . '/' . $end);
		}
	}

	/**
	 * @param string $value the period, such as `20270111T090000Z/PT1H`.
	 * @param ?string $timeZoneId the TZID parameter.
	 * @throws TInvalidDataValueException when the value is not a period.
	 * @return self the period.
	 */
	public static function fromString(string $value, ?string $timeZoneId = null): self
	{
		$parts = explode('/', $value, 3);
		if (count($parts) !== 2) {
			throw new TInvalidDataValueException('calendar_period_invalid', mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		return new self(
			TICalDateTime::fromString($parts[0], $timeZoneId),
			preg_match('/^[+-]?P/i', $parts[1]) ? TICalDuration::fromString($parts[1]) : TICalDateTime::fromString($parts[1], $timeZoneId)
		);
	}

	/**
	 * @return TICalDateTime the start.
	 */
	public function getStart(): TICalDateTime
	{
		return $this->start;
	}

	/**
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @return TICalDateTime the end, worked out from the duration when the period has one.
	 */
	public function getEnd(?TCalendarTimeZoneResolver $zones = null): TICalDateTime
	{
		return $this->end instanceof TICalDateTime ? $this->end : self::addDuration($this->start, $this->end, $zones);
	}

	/**
	 * @return ?TICalDuration the duration, or null when the period has an end instead.
	 */
	public function getDuration(): ?TICalDuration
	{
		return $this->end instanceof TICalDuration ? $this->end : null;
	}

	/**
	 * Adds a duration the way RFC 5545 section 3.3.6 defines: the days on the calendar, then
	 * the seconds on the clock.
	 * @param TICalDateTime $start the start.
	 * @param TICalDuration $duration the duration.
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @return TICalDateTime the end, in the form of the start.
	 */
	public static function addDuration(TICalDateTime $start, TICalDuration $duration, ?TCalendarTimeZoneResolver $zones = null): TICalDateTime
	{
		$sign = $duration->getIsNegative() ? -1 : 1;
		$end = $start->shift($sign * $duration->getDays());
		if ($duration->getSeconds() === 0) {
			return $end;
		}
		if ($start->getTimeZoneId() === null) {
			return $end->shift(0, $sign * $duration->getSeconds());
		}
		return TICalDateTime::fromTimestamp($end->getTimestamp($zones) + $sign * $duration->getSeconds())->withFormOf($start, $zones);
	}

	/**
	 * @return string the RFC 5545 form.
	 */
	public function __toString(): string
	{
		return $this->start . '/' . $this->end;
	}
}
