<?php

/**
 * TRecurrenceFrequency class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\Recurrence;

/**
 * TRecurrenceFrequency enum.
 *
 * The FREQ values of a recurrence rule.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
enum TRecurrenceFrequency: string
{
	case Secondly = 'SECONDLY';
	case Minutely = 'MINUTELY';
	case Hourly = 'HOURLY';
	case Daily = 'DAILY';
	case Weekly = 'WEEKLY';
	case Monthly = 'MONTHLY';
	case Yearly = 'YEARLY';
}
