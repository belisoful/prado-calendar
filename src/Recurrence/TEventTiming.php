<?php

/**
 * TEventTiming class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\ICal\TICalDuration;
use Belisoful\Prado\Util\Calendar\TimeZone\ICalendarTimeZone;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Belisoful\Prado\Util\Calendar\TimeZone\TSystemTimeZone;
use Prado\Exceptions\TException;
use Prado\Exceptions\TInvalidDataValueException;

/**
 * TEventTiming class.
 *
 * The start and length of one VEVENT, worked out once and then applied to each of its
 * occurrences. It is a part of {@see TRecurrenceSet}.
 *
 * A DTEND gives an exact length in seconds. A DURATION gives days on the calendar, then seconds.
 * A length that makes no sense is reported, and the event then has the length of one without
 * an end.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TEventTiming
{
	private readonly TICalDateTime $_start;

	private readonly TICalDateTime $_endForm;

	private readonly ICalendarTimeZone $_zone;

	private readonly int $_local;

	private int $_days = 0;

	private int $_seconds = 0;

	/**
	 * @param TICalComponent $component the VEVENT.
	 * @param TCalendarTimeZoneResolver $zones the zones.
	 * @param callable(TException): void $report takes each problem.
	 * @throws TInvalidDataValueException when the event has no usable start.
	 */
	public function __construct(private readonly TICalComponent $component, private readonly TCalendarTimeZoneResolver $zones, callable $report)
	{
		$start = $component->getProperty('DTSTART')?->getDateTime();
		if ($start === null) {
			throw new TInvalidDataValueException('calendar_event_start_required', $component->getText('SUMMARY') ?? '');
		}
		$this->_start = $start;
		$this->_zone = self::findZone($start, $zones);
		$this->_local = $start->getDay() * 86400 + $start->getSecondOfDay();
		$endForm = $start;
		try {
			$endForm = $this->readLength();
		} catch (TInvalidDataValueException $e) {
			$this->_days = $start->getIsDate() ? 1 : 0;
			$report($e);
		}
		$this->_endForm = $endForm;
	}

	/**
	 * @return TICalComponent the VEVENT.
	 */
	public function getComponent(): TICalComponent
	{
		return $this->component;
	}

	/**
	 * @return TICalDateTime the DTSTART.
	 */
	public function getStart(): TICalDateTime
	{
		return $this->_start;
	}

	/**
	 * @return bool whether the event lasts whole days.
	 */
	public function getAllDay(): bool
	{
		return $this->_start->getIsDate();
	}

	/**
	 * @return int the local time of the DTSTART.
	 */
	public function getLocalStart(): int
	{
		return $this->_local;
	}

	/**
	 * @return int the most seconds an occurrence can last.
	 */
	public function getMaxLength(): int
	{
		return $this->_seconds + ($this->_days > 0 ? ($this->_days + 1) * 86400 : 0);
	}

	/**
	 * @param int $local a local time of this event.
	 * @return int its instant.
	 */
	public function toTimestamp(int $local): int
	{
		$second = ($local % 86400 + 86400) % 86400;
		return $this->_zone->toTimestamp(intdiv($local - $second, 86400), $second);
	}

	/**
	 * @param int $timestamp an instant.
	 * @return int the local time of this event at that instant.
	 */
	public function toLocal(int $timestamp): int
	{
		return $timestamp + $this->_zone->getOffset($timestamp);
	}

	/**
	 * Makes the number that tells the occurrences of the event apart: the instant of a time, and
	 * the local midnight of a whole day, which is the same day in every zone.
	 * @param int $local a local time of this event.
	 * @return int the key.
	 */
	public function getKey(int $local): int
	{
		return $this->getAllDay() ? $local - ($local % 86400 + 86400) % 86400 : $this->toTimestamp($local);
	}

	/**
	 * @param TICalDateTime $value a value of any form, such as an EXDATE.
	 * @return int the key of the occurrence it means.
	 */
	public function getKeyOf(TICalDateTime $value): int
	{
		$value = $value->withFormOf($this->_start, $this->zones);
		return $value->getIsDate() ? $value->getDay() * 86400 : $value->getTimestamp($this->zones);
	}

	/**
	 * @param int $key the key of an occurrence of this event.
	 * @return TICalDateTime its original start, in the form of the DTSTART.
	 */
	public function getRecurrenceId(int $key): TICalDateTime
	{
		return $this->getAllDay() ? TICalDateTime::fromString(gmdate('Ymd', $key)) : $this->describe($key, $this->_start);
	}

	/**
	 * @param int $local the local start.
	 * @param ?int $length the seconds it lasts, or null for the length of the event.
	 * @param ?TEventTiming $series the event that repeats, or null when none does.
	 * @param int $key the key of the occurrence in that event.
	 * @return TOccurrence the occurrence.
	 */
	public function createOccurrence(int $local, ?int $length = null, ?self $series = null, int $key = 0): TOccurrence
	{
		if ($this->getAllDay()) {
			$local -= ($local % 86400 + 86400) % 86400;
			$end = $local + $this->_days * 86400;
			return new TOccurrence($this, $this->toTimestamp($local), $this->toTimestamp($end), $local, $end, $series, $key);
		}
		$start = $this->toTimestamp($local);
		if ($length !== null) {
			$end = $start + $length;
		} else {
			$end = ($this->_days === 0 ? $start : $this->toTimestamp($local + $this->_days * 86400)) + $this->_seconds;
		}
		return new TOccurrence($this, $start, $end, null, null, $series, $key);
	}

	/**
	 * @param int $timestamp an instant.
	 * @param bool $end whether it is an end, which can be in another zone than the start.
	 * @return TICalDateTime the instant as the event would write it.
	 */
	public function toDateTime(int $timestamp, bool $end = false): TICalDateTime
	{
		return $this->describe($timestamp, $end ? $this->_endForm : $this->_start);
	}

	/**
	 * Reads DTEND or DURATION.
	 * @throws TInvalidDataValueException when the length makes no sense.
	 * @return TICalDateTime the value whose form the ends have.
	 */
	private function readLength(): TICalDateTime
	{
		$allDay = $this->getAllDay();
		$name = $this->component->getText('SUMMARY') ?? '';
		$end = $this->component->getProperty('DTEND')?->getDateTime();
		if ($end !== null) {
			if ($end->getIsDate() !== $allDay) {
				throw new TInvalidDataValueException('calendar_event_end_form', $name);
			}
			$length = $allDay ? $end->getDay() - $this->_start->getDay() : $end->getTimestamp($this->zones) - $this->toTimestamp($this->_local);
			if ($length < ($allDay ? 1 : 0)) {
				throw new TInvalidDataValueException('calendar_event_end_early', $name);
			}
			if ($allDay) {
				$this->_days = $length;
			} else {
				$this->_seconds = $length;
			}
			return $end;
		}
		$duration = $this->component->getProperty('DURATION')?->getDuration() ?? new TICalDuration($allDay ? 1 : 0);
		if ($allDay && $duration->getSeconds() !== 0) {
			throw new TInvalidDataValueException('calendar_event_end_form', $name);
		}
		if (($duration->getIsNegative() && !$duration->getIsZero()) || ($allDay && $duration->getDays() === 0)) {
			throw new TInvalidDataValueException('calendar_event_end_early', $name);
		}
		$this->_days = $duration->getDays();
		$this->_seconds = $duration->getSeconds();
		return $this->_start;
	}

	/**
	 * @param int $timestamp an instant.
	 * @param TICalDateTime $form a time whose form to use.
	 * @return TICalDateTime the instant in that form.
	 */
	private function describe(int $timestamp, TICalDateTime $form): TICalDateTime
	{
		if ($form->getIsFloating()) {
			return TICalDateTime::fromString(gmdate('Ymd\THis', $timestamp + $this->zones->getDefaultZone()->getOffset($timestamp)));
		}
		return TICalDateTime::fromTimestamp($timestamp)->withFormOf($form, $this->zones);
	}

	/**
	 * @param TICalDateTime $value a value.
	 * @param TCalendarTimeZoneResolver $zones the zones.
	 * @return ICalendarTimeZone the zone the value is in.
	 */
	private static function findZone(TICalDateTime $value, TCalendarTimeZoneResolver $zones): ICalendarTimeZone
	{
		static $utc = null;
		if ($value->getIsUtc()) {
			return $utc ??= new TSystemTimeZone('UTC');
		}
		$id = $value->getTimeZoneId();
		return $id === null ? $zones->getDefaultZone() : $zones->resolve($id);
	}
}
