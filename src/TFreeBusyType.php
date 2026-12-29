<?php

/**
 * TFreeBusyType class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

/**
 * TFreeBusyType enum.
 *
 * The kinds of busy time, as the FBTYPE parameter names them.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
enum TFreeBusyType: string
{
	case Busy = 'BUSY';
	case Unavailable = 'BUSY-UNAVAILABLE';
	case Tentative = 'BUSY-TENTATIVE';
}
