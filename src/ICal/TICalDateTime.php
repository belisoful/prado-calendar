<?php

/**
 * TICalDateTime class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TICalDateTime class.
 *
 * An immutable RFC 5545 DATE or DATE-TIME. It has one of four forms:
 *
 * | Form | Example | Meaning |
 * |---|---|---|
 * | date | `20270111` | A whole day, wherever the reader is. |
 * | floating | `20270111T090000` | That time on the reader's own clock. |
 * | UTC | `20270111T080000Z` | One instant. |
 * | zoned | `TZID=Europe/Berlin:20270111T090000` | That time on the clock of a named place. |
 *
 * The value keeps the digits it was written with. A zone is looked up only when an instant is
 * asked for, so a value with an unknown zone can still be read and written.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalDateTime implements \Stringable
{
	/** @var string the digits: `YYYYMMDD` or `YYYYMMDDTHHMMSS`. */
	private readonly string $_digits;

	/**
	 * @param string $digits `YYYYMMDD`, or `YYYYMMDDTHHMMSS` without a `Z`.
	 * @param bool $utc whether the time is UTC.
	 * @param ?string $timeZoneId the zone of the time, or null.
	 * @throws TInvalidDataValueException when the digits are not a date or time that exists.
	 */
	private function __construct(string $digits, private readonly bool $utc = false, private readonly ?string $timeZoneId = null)
	{
		if (!preg_match('/^(\d{4})(\d\d)(\d\d)(?:T([01]\d|2[0-3])([0-5]\d)([0-5]\d|60))?$/D', $digits, $match)
			|| $match[1] === '0000' || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
			throw new TInvalidDataValueException('calendar_datetime_invalid', mb_strimwidth(mb_scrub($digits, 'UTF-8'), 0, 40, '…', 'UTF-8'));
		}
		// RFC 5545 section 3.3.12: a program without leap seconds reads second 60 as 59.
		$this->_digits = ($match[6] ?? '') === '60' ? substr($digits, 0, -2) . '59' : $digits;
	}

	/**
	 * Reads one iCalendar value.
	 * @param string $value the value, such as `20270111T090000Z`.
	 * @param ?string $timeZoneId the TZID parameter; it does not apply to a date or a UTC time.
	 * @throws TInvalidDataValueException when the value is not a date or time.
	 * @return self the value.
	 */
	public static function fromString(string $value, ?string $timeZoneId = null): self
	{
		$value = strtoupper(trim($value));
		$utc = strlen($value) === 16 && $value[15] === 'Z';
		$digits = $utc ? substr($value, 0, 15) : $value;
		return new self($digits, $utc, $utc || strlen($digits) === 8 || $timeZoneId === '' ? null : $timeZoneId);
	}

	/**
	 * Takes the instant and zone of a PHP date. A date in a named zone keeps its zone. One with
	 * only an offset or an abbreviation becomes UTC, because neither names a place; so does the
	 * second of two equal local times when clocks go back, because iCalendar reads such a time
	 * as the first.
	 * @param \DateTimeInterface $value the date.
	 * @return self the value.
	 */
	public static function fromDateTime(\DateTimeInterface $value): self
	{
		$zone = $value->getTimezone();
		// Only a zone of the database has a location; an offset and an abbreviation have none.
		$name = $zone->getLocation() !== false ? TCalendarTimeZoneResolver::findSystemName($zone->getName()) : null;
		if ($name !== null && !in_array($name, ['UTC', 'Etc/UTC', 'Zulu', 'Etc/Zulu', 'UCT', 'Etc/UCT', 'Universal', 'Etc/Universal'], true)) {
			$local = new self($value->format('Ymd\THis'), false, $name);
			if ($local->getTimestamp() === $value->getTimestamp()) {
				return $local;
			}
		}
		return self::fromTimestamp($value->getTimestamp());
	}

	/**
	 * @param int $timestamp seconds since 1970-01-01 UTC.
	 * @return self the instant, in UTC.
	 */
	public static function fromTimestamp(int $timestamp): self
	{
		return new self(gmdate('Ymd\THis', $timestamp), true);
	}

	/**
	 * Makes a whole day. The day of a PHP date is the one its own zone shows.
	 * @param \DateTimeInterface|string $value a date, or text as `2027-01-11` or `20270111`.
	 * @throws TInvalidDataValueException when the text is not a date.
	 * @return self the day.
	 */
	public static function date(\DateTimeInterface|string $value): self
	{
		if ($value instanceof \DateTimeInterface) {
			return new self($value->format('Ymd'));
		}
		if (!preg_match('/^(\d{4})(-?)(\d\d)\2(\d\d)$/D', $value, $match)) {
			throw new TInvalidDataValueException('calendar_date_invalid', mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, 40, '…', 'UTF-8'));
		}
		return new self($match[1] . $match[3] . $match[4]);
	}

	/**
	 * Makes a time that belongs to no zone, from the clock time a PHP date shows.
	 * @param \DateTimeInterface $value the date.
	 * @return self the time.
	 */
	public static function floating(\DateTimeInterface $value): self
	{
		return new self($value->format('Ymd\THis'));
	}

	/**
	 * @param \DateTimeInterface|self|string $value a value, a PHP date, or the text of a whole day.
	 * @return self the value.
	 */
	public static function ensure(\DateTimeInterface|self|string $value): self
	{
		if (is_string($value)) {
			return self::date($value);
		}
		return $value instanceof self ? $value : self::fromDateTime($value);
	}

	/**
	 * @return bool whether this is a whole day.
	 */
	public function getIsDate(): bool
	{
		return strlen($this->_digits) === 8;
	}

	/**
	 * @return bool whether this is a UTC time.
	 */
	public function getIsUtc(): bool
	{
		return $this->utc;
	}

	/**
	 * @return bool whether this is a time without a zone.
	 */
	public function getIsFloating(): bool
	{
		return !$this->getIsDate() && !$this->utc && $this->timeZoneId === null;
	}

	/**
	 * @return ?string the TZID, or null for a date, a floating time and a UTC time.
	 */
	public function getTimeZoneId(): ?string
	{
		return $this->timeZoneId;
	}

	/**
	 * @return int the days from 1970-01-01 to the written date.
	 */
	public function getDay(): int
	{
		return intdiv((int) gmmktime(0, 0, 0, (int) substr($this->_digits, 4, 2), (int) substr($this->_digits, 6, 2), (int) substr($this->_digits, 0, 4)), 86400);
	}

	/**
	 * @return int the seconds from midnight to the written time; 0 for a date.
	 */
	public function getSecondOfDay(): int
	{
		return $this->getIsDate() ? 0 : (int) substr($this->_digits, 9, 2) * 3600 + (int) substr($this->_digits, 11, 2) * 60 + (int) substr($this->_digits, 13, 2);
	}

	/**
	 * Finds the instant. A date and a floating time are read in the default zone of the
	 * resolver, and a date means its midnight.
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @return int seconds since 1970-01-01 UTC.
	 */
	public function getTimestamp(?TCalendarTimeZoneResolver $zones = null): int
	{
		if ($this->utc) {
			return $this->getDay() * 86400 + $this->getSecondOfDay();
		}
		$zones ??= new TCalendarTimeZoneResolver();
		$zone = $this->timeZoneId === null ? $zones->getDefaultZone() : $zones->resolve($this->timeZoneId);
		return $zone->toTimestamp($this->getDay(), $this->getSecondOfDay());
	}

	/**
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @return \DateTimeImmutable the instant, in the value's own zone when the system knows it and otherwise in UTC.
	 */
	public function toDateTime(?TCalendarTimeZoneResolver $zones = null): \DateTimeImmutable
	{
		$zones ??= new TCalendarTimeZoneResolver();
		$timestamp = $this->getTimestamp($zones);
		$name = $this->utc ? 'UTC' : ($this->timeZoneId === null ? $zones->getDefaultZone() : $zones->resolve($this->timeZoneId))->getId();
		$name = TCalendarTimeZoneResolver::findSystemName($name) ?? 'UTC';
		return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone($name));
	}

	/**
	 * Gives this value the form another one has, as the RFC requires of UNTIL, EXDATE, RDATE
	 * and RECURRENCE-ID beside a DTSTART. A date beside a timed event takes the event's time of
	 * day; a time beside a whole day event becomes its day.
	 * @param self $model the value whose form to take.
	 * @param ?TCalendarTimeZoneResolver $zones the zones, or null for the system zones with UTC as the default.
	 * @return self the value in that form.
	 */
	public function withFormOf(self $model, ?TCalendarTimeZoneResolver $zones = null): self
	{
		if ($model->getIsDate()) {
			return $this->getIsDate() ? $this : new self(substr($this->_digits, 0, 8));
		}
		if ($this->getIsDate()) {
			return new self($this->_digits . substr($model->_digits, 8), $model->utc, $model->timeZoneId);
		}
		if ($model->getIsFloating() || $this->getIsFloating()) {
			return new self($this->_digits, $model->utc, $model->timeZoneId);
		}
		if ($this->utc === $model->utc && $this->timeZoneId === $model->timeZoneId) {
			return $this;
		}
		$timestamp = $this->getTimestamp($zones);
		if ($model->timeZoneId !== null) {
			$zone = ($zones ?? new TCalendarTimeZoneResolver())->resolve($model->timeZoneId);
			$local = new self(gmdate('Ymd\THis', $timestamp + $zone->getOffset($timestamp)), false, $model->timeZoneId);
			if ($local->getTimestamp($zones) === $timestamp) {
				return $local;
			}
		}
		return self::fromTimestamp($timestamp);
	}

	/**
	 * Moves the written date and time, without regard to any zone.
	 * @param int $days the days to add.
	 * @param int $seconds the seconds to add; ignored for a date.
	 * @return self the moved value.
	 */
	public function shift(int $days, int $seconds = 0): self
	{
		$time = ($this->getDay() + $days) * 86400 + $this->getSecondOfDay() + ($this->getIsDate() ? 0 : $seconds);
		return new self(gmdate($this->getIsDate() ? 'Ymd' : 'Ymd\THis', $time), $this->utc, $this->timeZoneId);
	}

	/**
	 * @return string the iCalendar value, without its TZID.
	 */
	public function __toString(): string
	{
		return $this->_digits . ($this->utc ? 'Z' : '');
	}
}
