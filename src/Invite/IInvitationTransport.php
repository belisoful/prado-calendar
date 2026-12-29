<?php

/**
 * IInvitationTransport interface file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

/**
 * IInvitationTransport interface.
 *
 * Takes the messages about an event to its attendees.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
interface IInvitationTransport
{
	/**
	 * @param TItipMessage $message a message for one recipient.
	 * @return bool whether it was sent, or accepted for sending. A message that was not is made again by the next call of {@see TInvitationManager::send}; so is one for which this throws.
	 */
	public function send(TItipMessage $message): bool;
}
