<?php

/**
 * TReminder class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Reminder;

/**
 * TReminder class.
 *
 * A reminder of one occurrence of a stored event that is due and waits to be handled. It cannot
 * be changed.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TReminder
{
	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param int $start the instant the occurrence starts.
	 * @param int $due the instant of the reminder.
	 * @param string $message what the alarm says, or empty.
	 * @param ?int $id the ID, or null when it is not stored.
	 * @param int $claimed until when a process works on it.
	 */
	public function __construct(
		private readonly int $calendarId,
		private readonly string $uid,
		private readonly int $start,
		private readonly int $due,
		private readonly string $message = '',
		private readonly ?int $id = null,
		private readonly int $claimed = 0
	) {
	}

	/**
	 * @return ?int the ID, or null when it is not stored.
	 */
	public function getID(): ?int
	{
		return $this->id;
	}

	/**
	 * @return int the ID of the calendar.
	 */
	public function getCalendarID(): int
	{
		return $this->calendarId;
	}

	/**
	 * @return string the UID of the event.
	 */
	public function getUid(): string
	{
		return $this->uid;
	}

	/**
	 * @return int the instant the occurrence starts.
	 */
	public function getStart(): int
	{
		return $this->start;
	}

	/**
	 * @return int the instant of the reminder.
	 */
	public function getDue(): int
	{
		return $this->due;
	}

	/**
	 * @return string what the alarm says, or empty.
	 */
	public function getMessage(): string
	{
		return $this->message;
	}

	/**
	 * @return int until when a process works on it.
	 */
	public function getClaimed(): int
	{
		return $this->claimed;
	}

	/**
	 * Tells this reminder from all others. Two alarms of an occurrence at the same instant are one.
	 * @return string 64 hexadecimal digits.
	 */
	public function getKey(): string
	{
		return hash('sha256', "{$this->calendarId}/{$this->start}/{$this->due}/{$this->uid}");
	}

	/**
	 * @param int $id the ID.
	 * @param int $claimed until when a process works on it.
	 * @return self this reminder as it is stored.
	 */
	public function withStorage(int $id, int $claimed): self
	{
		return new self($this->calendarId, $this->uid, $this->start, $this->due, $this->message, $id, $claimed);
	}
}
