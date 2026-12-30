<?php

/**
 * TInvitation class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

/**
 * TInvitation class.
 *
 * What a store remembers of the messages to one attendee of one event. The answer of the
 * attendee is not here: it is in the event, as the PARTSTAT of the ATTENDEE.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TInvitation
{
	/**
	 * This is for a store. Everything else uses {@see create}.
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param string $email the address of the attendee in lower case.
	 * @param string $salt random text, which makes the reply link differ from that of any other invitation.
	 * @param int $sequence the SEQUENCE of the last message.
	 * @param string $digest a hash of what the last message said, or empty when the attendee is not invited.
	 * @param string[] $parts what the attendee was invited to: an empty text for the whole event, or the RECURRENCE-ID lines of single occurrences.
	 * @param ?int $sent when the last message was sent, or null.
	 * @param ?int $replied when the attendee answered that message, or null.
	 * @param int $claimed until when a process is sending a message, or 0.
	 * @param ?int $id the ID, or null when it is not stored.
	 * @param int $replySequence the SEQUENCE the last answer was for.
	 * @param int $replyStamp when the last answer was written, or 0.
	 */
	public function __construct(
		private readonly int $calendarId,
		private readonly string $uid,
		private readonly string $email,
		private readonly string $salt,
		private readonly int $sequence = 0,
		private readonly string $digest = '',
		private readonly array $parts = [],
		private readonly ?int $sent = null,
		private readonly ?int $replied = null,
		private readonly int $claimed = 0,
		private readonly ?int $id = null,
		private readonly int $replySequence = 0,
		private readonly int $replyStamp = 0
	) {
	}

	/**
	 * @param int $calendarId the ID of the calendar.
	 * @param string $uid the UID of the event.
	 * @param string $email the address of the attendee.
	 * @return self an invitation that was not sent yet.
	 */
	public static function create(int $calendarId, string $uid, string $email): self
	{
		return new self($calendarId, $uid, mb_strtolower($email, 'UTF-8'), bin2hex(random_bytes(16)));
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
	 * @return string the address of the attendee in lower case.
	 */
	public function getEmail(): string
	{
		return $this->email;
	}

	/**
	 * @return string the random text of the reply link.
	 */
	public function getSalt(): string
	{
		return $this->salt;
	}

	/**
	 * @return int the SEQUENCE of the last message.
	 */
	public function getSequence(): int
	{
		return $this->sequence;
	}

	/**
	 * @return string a hash of what the last message said, or empty when the attendee is not invited.
	 */
	public function getDigest(): string
	{
		return $this->digest;
	}

	/**
	 * @return string[] what the attendee is invited to: an empty text for the whole event, or the RECURRENCE-ID lines of single occurrences.
	 */
	public function getParts(): array
	{
		return $this->parts;
	}

	/**
	 * @return ?int when the last message was sent, or null.
	 */
	public function getSent(): ?int
	{
		return $this->sent;
	}

	/**
	 * @return ?int when the attendee answered the last message, or null.
	 */
	public function getReplied(): ?int
	{
		return $this->replied;
	}

	/**
	 * @return int until when a process is sending a message, or 0.
	 */
	public function getClaimed(): int
	{
		return $this->claimed;
	}

	/**
	 * @param int $id the ID.
	 * @return self this invitation as it is stored.
	 */
	public function withID(int $id): self
	{
		return $this->copy(['id' => $id]);
	}

	/**
	 * @param int $until until when no other process may send a message, or 0.
	 * @return self the changed copy.
	 */
	public function withClaim(int $until): self
	{
		return $this->copy(['claimed' => $until]);
	}

	/**
	 * @param int $sequence the SEQUENCE of the message.
	 * @param string $digest a hash of what it said, or empty for a cancellation.
	 * @param string[] $parts what the attendee is invited to now.
	 * @param int $time when it was sent.
	 * @param ?int $replied when the attendee answered, if the answer still counts.
	 * @return self the changed copy, without a claim.
	 */
	public function withMessage(int $sequence, string $digest, array $parts, int $time, ?int $replied): self
	{
		return $this->copy(['sequence' => $sequence, 'digest' => $digest, 'parts' => $parts, 'sent' => $time, 'replied' => $replied, 'claimed' => 0]);
	}

	/**
	 * @return int the SEQUENCE the last answer was for.
	 * @since 0.5.0
	 */
	public function getReplySequence(): int
	{
		return $this->replySequence;
	}

	/**
	 * @return int when the last answer was written, or 0. An older one that arrives later does not count.
	 * @since 0.5.0
	 */
	public function getReplyStamp(): int
	{
		return $this->replyStamp;
	}

	/**
	 * @param int $time when the attendee answered.
	 * @param ?int $sequence the SEQUENCE the answer is for, or null for that of the last message.
	 * @param ?int $stamp when it was written, or null for `$time`.
	 * @param bool $isWhole whether it is for all the attendee is invited to, not for a single occurrence.
	 * @return self the changed copy.
	 */
	public function withReply(int $time, ?int $sequence = null, ?int $stamp = null, bool $isWhole = true): self
	{
		return $this->copy(['replied' => $isWhole ? $time : $this->replied, 'replySequence' => $sequence ?? $this->sequence, 'replyStamp' => $stamp ?? $time]);
	}

	/**
	 * @param array<string, mixed> $values the values that differ, by the name of the constructor parameter.
	 * @return self a copy with them.
	 */
	private function copy(array $values): self
	{
		return new self(...$values + get_object_vars($this));
	}
}
