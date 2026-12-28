<?php

/**
 * TICalProblemTrait class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Prado\Exceptions\TException;
use Prado\TPropertyValue;

/**
 * TICalProblemTrait trait.
 *
 * Collects the problems of an input, or raises the first one when strict.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
trait TICalProblemTrait
{
	private bool $_strict = false;

	private ?TICalLimits $_limits = null;

	/** @var TICalProblem[] */
	private array $_problems = [];

	private int $_problemCount = 0;

	/**
	 * @return bool whether the first problem refuses the input. Default false: the problem is
	 *   kept for {@see getProblems} and reading goes on.
	 */
	public function getStrict(): bool
	{
		return $this->_strict;
	}

	/**
	 * @param bool|string $value whether the first problem refuses the input.
	 */
	public function setStrict($value): void
	{
		$this->_strict = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * @return TICalLimits the limits of the input.
	 */
	public function getLimits(): TICalLimits
	{
		return $this->_limits ??= new TICalLimits();
	}

	/**
	 * @param TICalLimits $value the limits of the input.
	 */
	public function setLimits(TICalLimits $value): void
	{
		$this->_limits = $value;
	}

	/**
	 * @return TICalProblem[] the problems of the last input, at most {@see TICalLimits::getMaxProblems MaxProblems}.
	 */
	public function getProblems(): array
	{
		return $this->_problems;
	}

	/**
	 * @return int how many problems the last input had, with those not kept.
	 */
	public function getProblemCount(): int
	{
		return $this->_problemCount;
	}

	/**
	 * Forgets the problems of the previous input.
	 */
	private function resetProblems(): void
	{
		$this->_problems = [];
		$this->_problemCount = 0;
	}

	/**
	 * @param int $line the line number.
	 * @param callable(): TException $problem makes the exception that describes the problem; it is
	 *   not called for a problem that is only counted.
	 * @param string $severity a {@see TICalProblem} severity.
	 * @throws TException the problem, when strict.
	 */
	private function addProblem(int $line, callable $problem, string $severity = TICalProblem::ERROR): void
	{
		$this->_problemCount++;
		if ($this->_strict) {
			throw $problem();
		}
		if (count($this->_problems) < $this->getLimits()->getMaxProblems()) {
			$exception = $problem();
			$this->_problems[] = new TICalProblem($line, (string) $exception->getErrorCode(), $exception->getMessage(), $severity);
		}
	}
}
