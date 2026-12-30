<?php

/**
 * TReminderEventParameter class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Reminder;

use Belisoful\Prado\Util\Calendar\Recurrence\TOccurrence;
use Belisoful\Prado\Util\Calendar\Store\TCalendarInfo;
use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Prado\TEventParameter;
use Prado\TPropertyValue;

/**
 * TReminderEventParameter class.
 *
 * The parameter of {@see \Belisoful\Prado\Util\Calendar\TCalendarModule::onReminderDue}. A
 * handler can change who is reminded and the address of the event.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TReminderEventParameter extends TEventParameter
{
	/** @var string[] */
	private array $_recipients;

	private string $_url = '';

	/**
	 * @param TReminder $reminder the reminder.
	 * @param TCalendarInfo $calendar the calendar of the event.
	 * @param TCalendarObject $object the event as it is stored.
	 * @param TOccurrence $occurrence the occurrence it is about.
	 */
	public function __construct(
		private readonly TReminder $reminder,
		private readonly TCalendarInfo $calendar,
		private readonly TCalendarObject $object,
		private readonly TOccurrence $occurrence
	) {
		parent::__construct();
		$this->_recipients = $calendar->getOwner() === '' ? [] : [$calendar->getOwner()];
	}

	/**
	 * @return TCalendarInfo the calendar of the event.
	 */
	public function getCalendar(): TCalendarInfo
	{
		return $this->calendar;
	}

	/**
	 * @return TCalendarObject the event as it is stored.
	 */
	public function getObject(): TCalendarObject
	{
		return $this->object;
	}

	/**
	 * @return TOccurrence the occurrence it is about.
	 */
	public function getOccurrence(): TOccurrence
	{
		return $this->occurrence;
	}

	/**
	 * @return int the instant the reminder is for.
	 */
	public function getDue(): int
	{
		return $this->reminder->getDue();
	}

	/**
	 * @return string what the alarm says, or empty. Many programs write a text of their own here, so the title of the event is usually better.
	 */
	public function getMessage(): string
	{
		return $this->reminder->getMessage();
	}

	/**
	 * When a handler fails, the reminder comes again. One that must not act twice keeps this.
	 * @return string a text that is the same each time this reminder comes, and differs for all others.
	 */
	public function getDedupeKey(): string
	{
		return 'calendar/' . $this->reminder->getKey();
	}

	/**
	 * @return string[] the names of the users to remind. At first that is the owner of the calendar, if it has one.
	 */
	public function getRecipients(): array
	{
		return $this->_recipients;
	}

	/**
	 * @param string[] $value the names of the users to remind; empty for nobody.
	 */
	public function setRecipients(array $value): void
	{
		$this->_recipients = array_values(array_unique(array_map(TPropertyValue::ensureString(...), $value)));
	}

	/**
	 * @return string the address of a page about the event, or empty.
	 */
	public function getUrl(): string
	{
		return $this->_url;
	}

	/**
	 * @param string $value the address of a page about the event.
	 */
	public function setUrl($value): void
	{
		$this->_url = TPropertyValue::ensureString($value);
	}
}
