<?php

/**
 * TReplyOutcome enum file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Invite;

/**
 * TReplyOutcome enum.
 *
 * What became of an answer that came by mail.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.5.0
 */
enum TReplyOutcome: string
{
	/** The answer is new and was saved. */
	case Applied = 'applied';

	/** The attendee gave this answer before. */
	case Unchanged = 'unchanged';

	/** The event changed since, a later answer is known, or the attendee is no longer invited. */
	case Outdated = 'outdated';

	/** The answer was not saved. The organizer has to decide. */
	case Held = 'held';

	/** The message has no answer. */
	case Ignored = 'ignored';
}
