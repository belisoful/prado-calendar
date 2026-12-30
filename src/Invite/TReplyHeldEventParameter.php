<?php

/**
 * TReplyHeldEventParameter class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

use Prado\TEventParameter;

/**
 * TReplyHeldEventParameter class.
 *
 * The parameter of {@see \Belisoful\Prado\Util\Calendar\TCalendarModule::onReplyHeld}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
class TReplyHeldEventParameter extends TEventParameter
{
	/** The answer did not come to the address of an invitation, so anybody could have written it. */
	public const REASON_UNVERIFIED = 'unverified';

	/** It came to the address of an invitation, but names another person or event. Perhaps the invitation was passed on. */
	public const REASON_MISMATCH = 'mismatch';

	/** It is for a single occurrence that the event has no change for, or for all after one. */
	public const REASON_OCCURRENCE = 'occurrence';

	/**
	 * @param TItipReply $reply the answer.
	 * @param string $reason one of the REASON constants.
	 * @param ?TInvitation $invitation the invitation whose address it came to, or null.
	 */
	public function __construct(private readonly TItipReply $reply, private readonly string $reason, private readonly ?TInvitation $invitation = null)
	{
		parent::__construct();
	}

	/**
	 * @return TItipReply the answer. For the reason {@see REASON_UNVERIFIED} nothing in it can be trusted.
	 */
	public function getReply(): TItipReply
	{
		return $this->reply;
	}

	/**
	 * @return string one of the REASON constants.
	 */
	public function getReason(): string
	{
		return $this->reason;
	}

	/**
	 * @return ?TInvitation the invitation whose address it came to, or null.
	 */
	public function getInvitation(): ?TInvitation
	{
		return $this->invitation;
	}
}
