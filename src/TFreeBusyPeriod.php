<?php

/**
 * TFreeBusyPeriod class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

/**
 * TFreeBusyPeriod class.
 *
 * A stretch of busy time. It says nothing about what keeps the person busy.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.2.0
 */
class TFreeBusyPeriod
{
	/**
	 * @param int $start the instant it starts.
	 * @param int $end the instant it ends.
	 * @param TFreeBusyType $type the kind of busy time.
	 */
	public function __construct(
		private readonly int $start,
		private readonly int $end,
		private readonly TFreeBusyType $type = TFreeBusyType::Busy
	) {
	}

	/**
	 * @return int the instant it starts.
	 */
	public function getStart(): int
	{
		return $this->start;
	}

	/**
	 * @return int the instant it ends.
	 */
	public function getEnd(): int
	{
		return $this->end;
	}

	/**
	 * @return TFreeBusyType the kind of busy time.
	 */
	public function getType(): TFreeBusyType
	{
		return $this->type;
	}
}
