<?php

/**
 * TInvitationReplyEventParameter class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Belisoful\Prado\Util\Calendar\Store\TCalendarObject;
use Prado\TEventParameter;

/**
 * TInvitationReplyEventParameter class.
 *
 * The parameter of OnInvitationReplied of {@see \Belisoful\Prado\Util\Calendar\TCalendarModule}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TInvitationReplyEventParameter extends TEventParameter
{
	/**
	 * @param TCalendarObject $object the event with the answer.
	 * @param string $email the address of the attendee.
	 * @param string $status the answer: ACCEPTED, TENTATIVE or DECLINED.
	 * @param ?TItipReply $reply the mailed answer, or null when it was given on the page of the link.
	 */
	public function __construct(private readonly TCalendarObject $object, private readonly string $email, private readonly string $status, private readonly ?TItipReply $reply = null)
	{
		parent::__construct();
	}

	/**
	 * @return TCalendarObject the event with the answer.
	 */
	public function getObject(): TCalendarObject
	{
		return $this->object;
	}

	/**
	 * @return string the address of the attendee.
	 */
	public function getEmail(): string
	{
		return $this->email;
	}

	/**
	 * @return string the answer: ACCEPTED, TENTATIVE or DECLINED.
	 */
	public function getStatus(): string
	{
		return $this->status;
	}

	/**
	 * @return ?TItipReply the answer as it came by mail, with a comment perhaps, or null when it was given on the page of a reply link.
	 * @since 0.5.0
	 */
	public function getReply(): ?TItipReply
	{
		return $this->reply;
	}
}
