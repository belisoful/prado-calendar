<?php

/**
 * TICalLineReader class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Prado\Exceptions\TInvalidDataValueException;
use Psr\Http\Message\StreamInterface;

/**
 * TICalLineReader class.
 *
 * Reads content lines from text or a stream: it counts the input, removes a byte order mark,
 * and joins folded lines. Folding is undone on bytes, before any character is decoded, because
 * a line may be folded in the middle of a character.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalLineReader
{
	private const CHUNK_SIZE = 65536;

	/**
	 * @param StreamInterface|string $source the input. A stream is read from where it stands.
	 * @param TICalLimits $limits the limits of the input.
	 */
	public function __construct(private readonly StreamInterface|string $source, private readonly TICalLimits $limits)
	{
	}

	/**
	 * @throws TInvalidDataValueException when the input or a line of it is too long.
	 * @return \Generator<int, string> the unfolded lines that are not empty, by the number of their first line.
	 */
	public function getLines(): \Generator
	{
		$line = null;
		$start = $number = 0;
		$limit = $this->limits->getMaxLineLength();
		foreach ($this->getPhysicalLines($limit) as $physical) {
			if (++$number === 1 && str_starts_with($physical, "\xEF\xBB\xBF")) {
				$physical = substr($physical, 3);
			}
			if ($physical === '') {
				continue;
			}
			if ($line !== null && ($physical[0] === ' ' || $physical[0] === "\t")) {
				$line .= substr($physical, 1);
			} else {
				if ($line !== null) {
					yield $start => $line;
				}
				$line = $physical;
				$start = $number;
			}
			if (strlen($line) > $limit) {
				throw new TInvalidDataValueException('calendar_line_too_long', $start, $limit);
			}
		}
		if ($line !== null) {
			yield $start => $line;
		}
	}

	/**
	 * @param int $limit the longest line, in bytes.
	 * @throws TInvalidDataValueException when the input or a line of it is too long.
	 * @return \Generator<string> the lines as they stand, without their endings.
	 */
	private function getPhysicalLines(int $limit): \Generator
	{
		$rest = '';
		$number = 1;
		foreach ($this->getChunks() as $chunk) {
			$rest .= $chunk;
			$position = 0;
			while (($end = strpos($rest, "\n", $position)) !== false) {
				yield rtrim(substr($rest, $position, $end - $position), "\r");
				$number++;
				$position = $end + 1;
			}
			$rest = substr($rest, $position);
			if (strlen($rest) > $limit + 2) {
				throw new TInvalidDataValueException('calendar_line_too_long', $number, $limit);
			}
		}
		yield rtrim($rest, "\r");
	}

	/**
	 * @throws TInvalidDataValueException when the input is too long.
	 * @return \Generator<string> the input in parts.
	 */
	private function getChunks(): \Generator
	{
		$limit = $this->limits->getMaxInputSize();
		if (is_string($this->source)) {
			if (strlen($this->source) > $limit) {
				throw new TInvalidDataValueException('calendar_input_too_large', $limit);
			}
			for ($position = 0; $position < strlen($this->source); $position += self::CHUNK_SIZE) {
				yield substr($this->source, $position, self::CHUNK_SIZE);
			}
			return;
		}
		$size = 0;
		while (!$this->source->eof()) {
			$chunk = $this->source->read(self::CHUNK_SIZE);
			if (($size += strlen($chunk)) > $limit) {
				throw new TInvalidDataValueException('calendar_input_too_large', $limit);
			}
			yield $chunk;
		}
	}
}
