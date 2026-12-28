<?php

/**
 * TICalWriter class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

/**
 * TICalWriter class.
 *
 * Writes a {@see TICalComponent} as iCalendar text: CRLF line endings, and lines folded at 75
 * bytes without splitting a character. A property that was read and not changed is written as
 * it was received.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalWriter
{
	/** The longest line in bytes, without its ending. */
	public const LINE_LENGTH = 75;

	/**
	 * @param TICalComponent ...$components the components, usually one VCALENDAR.
	 * @return string the text.
	 */
	public function write(TICalComponent ...$components): string
	{
		$text = '';
		foreach ($components as $component) {
			$text .= 'BEGIN:' . $component->getName() . "\r\n";
			foreach ($component->getProperties() as $property) {
				$text .= $this->fold((string) $property);
			}
			$text .= $this->write(...$component->getComponents()) . 'END:' . $component->getName() . "\r\n";
		}
		return $text;
	}

	/**
	 * @param string $line a content line without its ending.
	 * @return string the folded line with its ending.
	 */
	public function fold(string $line): string
	{
		$text = '';
		$length = strlen($line);
		$position = 0;
		$room = self::LINE_LENGTH;
		while ($length - $position > $room) {
			$cut = $position + $room;
			// Back to the start of a character; bytes that are no character are cut anywhere.
			for ($back = 0; $back < 3 && (ord($line[$cut - $back]) & 0xC0) === 0x80; $back++);
			if ((ord($line[$cut - $back]) & 0xC0) !== 0x80) {
				$cut -= $back;
			}
			$text .= substr($line, $position, $cut - $position) . "\r\n ";
			$position = $cut;
			$room = self::LINE_LENGTH - 1;
		}
		return $text . substr($line, $position) . "\r\n";
	}
}
