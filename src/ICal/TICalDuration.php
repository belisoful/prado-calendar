<?php

/**
 * TICalDuration class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Prado\Exceptions\TInvalidDataValueException;

/**
 * TICalDuration class.
 *
 * An immutable RFC 5545 DURATION. Days are kept apart from seconds, because a day is not
 * always 24 hours: `P1D` is the same time tomorrow, and `PT24H` is 24 hours from now.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalDuration implements \Stringable
{
	/** The largest number of days a duration holds, about 2,700 years. */
	public const MAX_DAYS = 999999;

	/** The largest number of seconds a duration holds beside its days. */
	public const MAX_SECONDS = 9999999999;

	/**
	 * @param int $days the calendar days, not negative.
	 * @param int $seconds the seconds beside the days, not negative.
	 * @param bool $negative whether the duration goes backwards.
	 * @throws TInvalidDataValueException when a part is negative or too large.
	 */
	public function __construct(
		private readonly int $days,
		private readonly int $seconds = 0,
		private readonly bool $negative = false
	) {
		if ($days < 0 || $seconds < 0 || $days > self::MAX_DAYS || $seconds > self::MAX_SECONDS) {
			throw new TInvalidDataValueException('calendar_duration_range', $days, $seconds);
		}
	}

	/**
	 * Reads a duration such as `P1D`, `PT1H30M` or `-P2W`. Weeks beside other units, which the
	 * RFC does not allow but some programs write, are accepted.
	 * @param string $value the duration.
	 * @throws TInvalidDataValueException when the value is not a duration.
	 * @return self the duration.
	 */
	public static function fromString(string $value): self
	{
		$pattern = '/^([+-]?)P(?=[\dT])(?:(\d{1,9})W)?(?:(\d{1,9})D)?(?:T(?=\d)(?:(\d{1,9})H)?(?:(\d{1,9})M)?(?:(\d{1,9})S)?)?$/Di';
		if (!preg_match($pattern, trim($value), $match)) {
			throw new TInvalidDataValueException('calendar_duration_invalid', mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		$part = fn (int $i): int => (int) ($match[$i] ?? 0);
		return new self(
			$part(2) * 7 + $part(3),
			$part(4) * 3600 + $part(5) * 60 + $part(6),
			$match[1] === '-'
		);
	}

	/**
	 * @param self|string $value a duration, or its text.
	 * @return self the duration.
	 */
	public static function ensure(self|string $value): self
	{
		return is_string($value) ? self::fromString($value) : $value;
	}

	/**
	 * @return int the calendar days, not negative.
	 */
	public function getDays(): int
	{
		return $this->days;
	}

	/**
	 * @return int the seconds beside the days, not negative.
	 */
	public function getSeconds(): int
	{
		return $this->seconds;
	}

	/**
	 * @return bool whether the duration goes backwards.
	 */
	public function getIsNegative(): bool
	{
		return $this->negative;
	}

	/**
	 * @return bool whether the duration is no time at all.
	 */
	public function getIsZero(): bool
	{
		return $this->days === 0 && $this->seconds === 0;
	}

	/**
	 * @return self the same length in the other direction.
	 */
	public function negate(): self
	{
		return new self($this->days, $this->seconds, !$this->negative);
	}

	/**
	 * @return string the RFC 5545 form.
	 */
	public function __toString(): string
	{
		$sign = $this->negative && !$this->getIsZero() ? '-' : '';
		if ($this->seconds === 0) {
			return $sign . ($this->days > 0 && $this->days % 7 === 0 ? 'P' . intdiv($this->days, 7) . 'W' : ($this->days > 0 ? "P{$this->days}D" : 'PT0S'));
		}
		$hours = intdiv($this->seconds, 3600);
		$minutes = intdiv($this->seconds, 60) % 60;
		$seconds = $this->seconds % 60;
		// The grammar puts no gap between units: hours and seconds need the minutes between them.
		$time = ($hours ? "{$hours}H" : '') . ($minutes || ($hours && $seconds) ? "{$minutes}M" : '') . ($seconds ? "{$seconds}S" : '');
		return $sign . 'P' . ($this->days ? "{$this->days}D" : '') . 'T' . $time;
	}
}
