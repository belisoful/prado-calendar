<?php

/**
 * TCalendarImportResult class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar;

use Belisoful\Prado\Util\Calendar\ICal\TICalProblem;

/**
 * TCalendarImportResult class.
 *
 * What {@see TCalendarImporter} did with a file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.3.0
 */
class TCalendarImportResult
{
	/**
	 * @param int $added how many objects are new.
	 * @param int $changed how many objects were replaced.
	 * @param int $unchanged how many objects were already there.
	 * @param int $refused how many objects were not stored.
	 * @param array<array{0: string, 1: string}> $refusals the UID and the reason of the first of those.
	 * @param TICalProblem[] $problems the first problems of the file.
	 * @param int $problemCount how many problems it had.
	 */
	public function __construct(
		private readonly int $added,
		private readonly int $changed,
		private readonly int $unchanged,
		private readonly int $refused,
		private readonly array $refusals,
		private readonly array $problems,
		private readonly int $problemCount
	) {
	}

	/**
	 * @return int how many objects are new.
	 */
	public function getAdded(): int
	{
		return $this->added;
	}

	/**
	 * @return int how many objects were replaced.
	 */
	public function getChanged(): int
	{
		return $this->changed;
	}

	/**
	 * @return int how many objects were already there.
	 */
	public function getUnchanged(): int
	{
		return $this->unchanged;
	}

	/**
	 * @return int how many objects were not stored.
	 */
	public function getRefused(): int
	{
		return $this->refused;
	}

	/**
	 * @return array<array{0: string, 1: string}> the UID and the reason of each refused object, at
	 *   most as many as the limits keep problems. The UID comes from the file, so encode it for display.
	 */
	public function getRefusals(): array
	{
		return $this->refusals;
	}

	/**
	 * @return TICalProblem[] what was wrong with the file, at most as many as the limits keep.
	 */
	public function getProblems(): array
	{
		return $this->problems;
	}

	/**
	 * @return int how many problems the file had, with those not kept.
	 */
	public function getProblemCount(): int
	{
		return $this->problemCount;
	}
}
