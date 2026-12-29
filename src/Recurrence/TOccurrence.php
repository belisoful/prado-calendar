<?php

/**
 * TOccurrence class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;

/**
 * TOccurrence class.
 *
 * One time an event takes place.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TOccurrence
{
	private ?int $_calendarId = null;

	/**
	 * @param TEventTiming $timing the VEVENT that applies.
	 * @param int $startTimestamp the instant it starts.
	 * @param int $endTimestamp the instant it ends.
	 * @param ?int $startDay the local midnight of the first day, or null when it does not last whole days.
	 * @param ?int $endDay the local midnight after the last day, or null.
	 * @param ?TEventTiming $series the event that repeats, or null when none does.
	 * @param int $key the key of the occurrence in that event.
	 */
	public function __construct(
		private readonly TEventTiming $timing,
		private readonly int $startTimestamp,
		private readonly int $endTimestamp,
		private readonly ?int $startDay,
		private readonly ?int $endDay,
		private readonly ?TEventTiming $series,
		private readonly int $key
	) {
	}

	/**
	 * @return int the instant it starts. A whole day starts at midnight in the default zone.
	 */
	public function getStartTimestamp(): int
	{
		return $this->startTimestamp;
	}

	/**
	 * @return int the instant it ends.
	 */
	public function getEndTimestamp(): int
	{
		return $this->endTimestamp;
	}

	/**
	 * @return TICalDateTime the start, in the zone of the event.
	 */
	public function getStart(): TICalDateTime
	{
		return $this->startDay !== null ? TICalDateTime::fromString(gmdate('Ymd', $this->startDay)) : $this->timing->toDateTime($this->startTimestamp);
	}

	/**
	 * @return TICalDateTime the end, in the zone of the event. The end of whole days is the day after the last.
	 */
	public function getEnd(): TICalDateTime
	{
		return $this->endDay !== null ? TICalDateTime::fromString(gmdate('Ymd', $this->endDay)) : $this->timing->toDateTime($this->endTimestamp, true);
	}

	/**
	 * @return bool whether it lasts whole days.
	 */
	public function getAllDay(): bool
	{
		return $this->startDay !== null;
	}

	/**
	 * @return ?TICalDateTime the start this occurrence had before any change, which tells the
	 *   occurrences of an event apart; null when the event does not repeat.
	 */
	public function getRecurrenceId(): ?TICalDateTime
	{
		return $this->series?->getRecurrenceId($this->key);
	}

	/**
	 * @return string the UID of the event, which all its occurrences share; empty when it has none.
	 */
	public function getUid(): string
	{
		return ($this->series ?? $this->timing)->getComponent()->getText('UID') ?? '';
	}

	/**
	 * @return ?int the ID of the stored calendar the event is in, or null when it is from no store.
	 * @since 0.3.0
	 */
	public function getCalendarID(): ?int
	{
		return $this->_calendarId;
	}

	/**
	 * @param ?int $value the ID of the stored calendar the event is in.
	 * @since 0.3.0
	 */
	public function setCalendarID(?int $value): void
	{
		$this->_calendarId = $value;
	}

	/**
	 * @return TICalComponent the VEVENT that applies: that of the event, or of the change to this
	 *   occurrence. Its DTSTART is not the start of this occurrence. It is shared, so do not change it.
	 */
	public function getComponent(): TICalComponent
	{
		return $this->timing->getComponent();
	}

	/**
	 * @return TCalendarEvent the event over {@see getComponent}, for its other properties.
	 */
	public function getEvent(): TCalendarEvent
	{
		return new TCalendarEvent($this->timing->getComponent());
	}
}
