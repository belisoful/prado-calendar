<?php

/**
 * TInvitationResult class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

/**
 * TInvitationResult class.
 *
 * Who got a message about an event, and who did not.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.4.0
 */
class TInvitationResult
{
	/**
	 * @param string[] $invited the addresses that got an invitation or an update.
	 * @param string[] $cancelled the addresses that got a cancellation.
	 * @param string[] $failed the addresses whose message could not be sent. The next call tries again.
	 */
	public function __construct(
		private readonly array $invited = [],
		private readonly array $cancelled = [],
		private readonly array $failed = []
	) {
	}

	/**
	 * @return string[] the addresses that got an invitation or an update.
	 */
	public function getInvited(): array
	{
		return $this->invited;
	}

	/**
	 * @return string[] the addresses that got a cancellation.
	 */
	public function getCancelled(): array
	{
		return $this->cancelled;
	}

	/**
	 * @return string[] the addresses whose message could not be sent. The next call tries again.
	 */
	public function getFailed(): array
	{
		return $this->failed;
	}
}
