<?php

/**
 * TItipMessage class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;

/**
 * TItipMessage class.
 *
 * A message about an event to one attendee, by iTIP (RFC 5546).
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TItipMessage
{
	/** The recipient is invited, or an event changed. */
	public const METHOD_REQUEST = 'REQUEST';

	/** The event does not take place, or the recipient is no longer invited. */
	public const METHOD_CANCEL = 'CANCEL';

	/**
	 * @param string $method {@see METHOD_REQUEST} or {@see METHOD_CANCEL}.
	 * @param string $recipient the address of the attendee.
	 * @param TICalComponent $calendar the VCALENDAR, with its METHOD.
	 * @param TInvitationDetails $details what a person wants to know.
	 * @param bool $isUpdate whether the recipient was invited before.
	 * @param string $replyUrl the address of the page to answer on, or empty.
	 * @param string $organizer the address of the organizer, for people to write to. The calendar may have a reply address instead.
	 */
	public function __construct(
		private readonly string $method,
		private readonly string $recipient,
		private readonly TICalComponent $calendar,
		private readonly TInvitationDetails $details,
		private readonly bool $isUpdate = false,
		#[\SensitiveParameter]
		private readonly string $replyUrl = '',
		private readonly string $organizer = ''
	) {
	}

	/**
	 * @return string {@see METHOD_REQUEST} or {@see METHOD_CANCEL}.
	 */
	public function getMethod(): string
	{
		return $this->method;
	}

	/**
	 * @return string the address of the attendee.
	 */
	public function getRecipient(): string
	{
		return $this->recipient;
	}

	/**
	 * @return TICalComponent the VCALENDAR, with its METHOD.
	 */
	public function getCalendar(): TICalComponent
	{
		return $this->calendar;
	}

	/**
	 * @return TInvitationDetails what a person wants to know.
	 */
	public function getDetails(): TInvitationDetails
	{
		return $this->details;
	}

	/**
	 * @return bool whether the recipient was invited before.
	 */
	public function getIsUpdate(): bool
	{
		return $this->isUpdate;
	}

	/**
	 * @return string the address of the page to answer on, or empty. Whoever has it can answer for the recipient.
	 */
	public function getReplyUrl(): string
	{
		return $this->replyUrl;
	}

	/**
	 * @return string the address of the organizer. The ORGANIZER of the calendar can be another one, which takes the answers of mail programs.
	 * @since 0.5.0
	 */
	public function getOrganizer(): string
	{
		return $this->organizer;
	}
}
