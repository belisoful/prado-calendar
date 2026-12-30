<?php

/**
 * TItipReply class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\ICal\TICalComponent;
use Belisoful\Prado\Util\Calendar\ICal\TICalDateTime;
use Belisoful\Prado\Util\Calendar\TCalendarEvent;
use Belisoful\Prado\Util\Calendar\TimeZone\TCalendarTimeZoneResolver;
use Prado\Exceptions\TException;

/**
 * TItipReply class.
 *
 * The answer of an attendee, read from a calendar with the method REPLY (RFC 5546 section 3.2.3).
 * It says what the sender wrote, which need not be true. It cannot be changed.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TItipReply
{
	/** The most answers read from one calendar. */
	public const MAX_REPLIES = 50;

	/**
	 * @param string $uid the UID of the event.
	 * @param string $email the address of the attendee in lower case.
	 * @param string $status ACCEPTED, TENTATIVE or DECLINED.
	 * @param ?int $sequence the SEQUENCE of the invitation it answers, or null when it has none.
	 * @param ?int $stamp when it was written, or null.
	 * @param ?TICalDateTime $recurrenceId the original start of the only occurrence it is for, or null for the whole event.
	 * @param bool $isRange whether it is for all occurrences after that one too.
	 * @param string $comment what the attendee wrote with it.
	 */
	public function __construct(
		private readonly string $uid,
		private readonly string $email,
		private readonly string $status,
		private readonly ?int $sequence = null,
		private readonly ?int $stamp = null,
		private readonly ?TICalDateTime $recurrenceId = null,
		private readonly bool $isRange = false,
		private readonly string $comment = ''
	) {
	}

	/**
	 * @param TICalComponent $calendar a VCALENDAR.
	 * @return self[] the answers in it. There are none when it has another method. An attendee who passed the invitation on, or did not decide, gave none.
	 */
	public static function fromCalendar(TICalComponent $calendar): array
	{
		if (strtoupper(trim($calendar->getText('METHOD') ?? '')) !== 'REPLY') {
			return [];
		}
		$zones = (new TCalendarTimeZoneResolver())->withCalendar($calendar);
		$replies = [];
		foreach (array_slice($calendar->getComponents('VEVENT'), 0, self::MAX_REPLIES) as $event) {
			$attendees = $event->getProperties('ATTENDEE');
			$status = count($attendees) === 1 ? strtoupper($attendees[0]->getParameter('PARTSTAT') ?? '') : '';
			$uid = $event->getText('UID') ?? '';
			if ($uid === '' || !in_array($status, TInvitationManager::ANSWERS, true)) {
				continue;
			}
			$id = $event->getProperty('RECURRENCE-ID');
			$start = null;
			try {
				$start = $id?->getDateTime();
				if ($start?->getTimeZoneId() !== null) {
					// The zone may be known only by this calendar.
					$start = TICalDateTime::fromTimestamp($start->getTimestamp($zones));
				}
				$stamp = $event->getProperty('DTSTAMP')?->getDateTime()->getTimestamp($zones);
			} catch (TException) {
				if ($id !== null && $start === null) {
					continue; // It is for an occurrence nobody can tell.
				}
				$stamp = null;
			}
			$sequence = trim($event->getText('SEQUENCE') ?? '');
			$replies[] = new self(
				$uid,
				mb_strtolower(TCalendarEvent::readAddress($attendees[0]), 'UTF-8'),
				$status,
				preg_match('/^\d{1,9}$/D', $sequence) ? (int) $sequence : null,
				$stamp,
				$start,
				strtoupper($id?->getParameter('RANGE') ?? '') === 'THISANDFUTURE',
				mb_substr(trim($event->getText('COMMENT') ?? ''), 0, 1000, 'UTF-8')
			);
		}
		return $replies;
	}

	/**
	 * @return string the UID of the event.
	 */
	public function getUid(): string
	{
		return $this->uid;
	}

	/**
	 * @return string the address of the attendee in lower case.
	 */
	public function getEmail(): string
	{
		return $this->email;
	}

	/**
	 * @return string ACCEPTED, TENTATIVE or DECLINED.
	 */
	public function getStatus(): string
	{
		return $this->status;
	}

	/**
	 * @return ?int the SEQUENCE of the invitation it answers, or null when it has none.
	 */
	public function getSequence(): ?int
	{
		return $this->sequence;
	}

	/**
	 * @return ?int when it was written, or null.
	 */
	public function getStamp(): ?int
	{
		return $this->stamp;
	}

	/**
	 * @return ?TICalDateTime the original start of the only occurrence it is for, or null for the whole event.
	 */
	public function getRecurrenceId(): ?TICalDateTime
	{
		return $this->recurrenceId;
	}

	/**
	 * @return bool whether it is for all occurrences after {@see getRecurrenceId} too.
	 */
	public function getIsRange(): bool
	{
		return $this->isRange;
	}

	/**
	 * @return string what the attendee wrote with it, of at most 1,000 characters. It is plain text of a stranger.
	 */
	public function getComment(): string
	{
		return $this->comment;
	}
}
