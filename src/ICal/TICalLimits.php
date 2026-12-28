<?php

/**
 * TICalLimits class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;
use Prado\TPropertyValue;

/**
 * TICalLimits class.
 *
 * The amounts of input {@see TICalReader} and {@see TICalSplitter} accept. A calendar file
 * usually comes from somebody else, so every amount it controls has a ceiling. Reaching
 * {@see setMaxInputSize MaxInputSize}, {@see setMaxLineLength MaxLineLength},
 * {@see setMaxDepth MaxDepth}, {@see setMaxComponents MaxComponents},
 * {@see setMaxProperties MaxProperties} or {@see setMaxTotalProperties MaxTotalProperties}
 * refuses the input, whether or not the reader is strict.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalLimits extends TComponent
{
	private int $_maxInputSize = 5242880;
	private int $_maxLineLength = 1048576;
	private int $_maxDepth = 8;
	private int $_maxComponents = 50000;
	private int $_maxProperties = 500;
	private int $_maxTotalProperties = 200000;
	private int $_maxParameters = 50;
	private int $_maxProblems = 1000;

	/**
	 * @param string $name the property being set.
	 * @param mixed $value the value.
	 * @throws TInvalidDataValueException when the value is less than 1.
	 * @return int the value as a positive integer.
	 */
	private function ensurePositive(string $name, mixed $value): int
	{
		$value = TPropertyValue::ensureInteger($value);
		if ($value < 1) {
			throw new TInvalidDataValueException('calendar_limit_invalid', $name, $value);
		}
		return $value;
	}

	/**
	 * @return int the bytes of input, counted as they are read. Default 5 MB.
	 */
	public function getMaxInputSize(): int
	{
		return $this->_maxInputSize;
	}

	/**
	 * @param int|string $value the bytes of input.
	 */
	public function setMaxInputSize($value): void
	{
		$this->_maxInputSize = $this->ensurePositive('MaxInputSize', $value);
	}

	/**
	 * @return int the bytes of one content line after unfolding. Default 1 MB.
	 */
	public function getMaxLineLength(): int
	{
		return $this->_maxLineLength;
	}

	/**
	 * @param int|string $value the bytes of one content line after unfolding.
	 */
	public function setMaxLineLength($value): void
	{
		$this->_maxLineLength = $this->ensurePositive('MaxLineLength', $value);
	}

	/**
	 * @return int how deep components may nest, the calendar being level 1. Default 8.
	 */
	public function getMaxDepth(): int
	{
		return $this->_maxDepth;
	}

	/**
	 * @param int|string $value how deep components may nest.
	 */
	public function setMaxDepth($value): void
	{
		$this->_maxDepth = $this->ensurePositive('MaxDepth', $value);
	}

	/**
	 * @return int the components of one input. Default 50,000.
	 */
	public function getMaxComponents(): int
	{
		return $this->_maxComponents;
	}

	/**
	 * @param int|string $value the components of one input.
	 */
	public function setMaxComponents($value): void
	{
		$this->_maxComponents = $this->ensurePositive('MaxComponents', $value);
	}

	/**
	 * @return int the properties of one component. Default 500.
	 */
	public function getMaxProperties(): int
	{
		return $this->_maxProperties;
	}

	/**
	 * @param int|string $value the properties of one component.
	 */
	public function setMaxProperties($value): void
	{
		$this->_maxProperties = $this->ensurePositive('MaxProperties', $value);
	}

	/**
	 * @return int the properties {@see TICalReader} holds in memory at once. Default 200,000.
	 */
	public function getMaxTotalProperties(): int
	{
		return $this->_maxTotalProperties;
	}

	/**
	 * @param int|string $value the properties held in memory at once.
	 */
	public function setMaxTotalProperties($value): void
	{
		$this->_maxTotalProperties = $this->ensurePositive('MaxTotalProperties', $value);
	}

	/**
	 * @return int the parameters of one property. A line with more is malformed. Default 50.
	 */
	public function getMaxParameters(): int
	{
		return $this->_maxParameters;
	}

	/**
	 * @param int|string $value the parameters of one property.
	 */
	public function setMaxParameters($value): void
	{
		$this->_maxParameters = $this->ensurePositive('MaxParameters', $value);
	}

	/**
	 * @return int the problems kept for reporting; later ones are only counted. Default 1,000.
	 */
	public function getMaxProblems(): int
	{
		return $this->_maxProblems;
	}

	/**
	 * @param int|string $value the problems kept for reporting.
	 */
	public function setMaxProblems($value): void
	{
		$this->_maxProblems = $this->ensurePositive('MaxProblems', $value);
	}
}
