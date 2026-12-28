<?php

/**
 * TICalProblem class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

/**
 * TICalProblem class.
 *
 * Something wrong in calendar input that did not stop it from being read.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalProblem
{
	/** The input was read as it was meant; nothing is missing. */
	public const WARNING = 'warning';

	/** Part of the input was left out. */
	public const ERROR = 'error';

	/**
	 * @param int $line the line number in the input, from 1; 0 when no line applies.
	 * @param string $code the error message code.
	 * @param string $message the message text. It may quote the input.
	 * @param string $severity {@see WARNING} or {@see ERROR}.
	 */
	public function __construct(
		private readonly int $line,
		private readonly string $code,
		private readonly string $message,
		private readonly string $severity = self::ERROR
	) {
	}

	/**
	 * @return int the line number in the input, from 1; 0 when no line applies.
	 */
	public function getLine(): int
	{
		return $this->line;
	}

	/**
	 * @return string the error message code.
	 */
	public function getCode(): string
	{
		return $this->code;
	}

	/**
	 * @return string the message text. It may quote the input, so encode it for display.
	 */
	public function getMessage(): string
	{
		return $this->message;
	}

	/**
	 * @return string {@see WARNING} or {@see ERROR}.
	 */
	public function getSeverity(): string
	{
		return $this->severity;
	}
}
